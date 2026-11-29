<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashSession;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleDocumentAdjustment;
use App\Models\SunatSetting;
use App\Services\SaleDocumentPdf;
use App\Services\SaleReturnService;
use App\Services\SunatCpeService;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SaleDocumentWorkflowController extends Controller
{
    public function updateBilling(Request $request, Sale $sale): JsonResponse
    {
        $data = $request->validate([
            'requested_document_type' => ['required', 'in:invoice,receipt'],
            'customer_id' => ['present', 'nullable', 'integer', 'exists:customers,id'],
        ]);

        $updated = DB::transaction(function () use ($sale, $data): Sale {
            $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if (in_array($sale->status, ['cancelled', 'returned'], true) || $sale->documents()->where('status', '!=', 'rejected')->exists()) {
                throw new ConflictHttpException('Los datos de facturación no se pueden cambiar después de emitir o anular la venta.');
            }
            $customer = $data['customer_id'] ? Customer::query()->where('is_active', true)->findOrFail($data['customer_id']) : null;
            if ((int) ($sale->customer_id ?? 0) !== (int) ($customer?->id ?? 0) && $sale->paid_cents < $sale->total_cents) {
                throw ValidationException::withMessages(['customer_id' => 'No se puede cambiar el cliente de una venta con saldo a crédito.']);
            }
            if ($data['requested_document_type'] === 'invoice' && ($customer?->tax_id_type !== 'ruc' || ! preg_match('/^\d{11}$/', (string) $customer?->tax_id))) {
                throw ValidationException::withMessages(['customer_id' => 'La factura requiere un cliente registrado con RUC de 11 dígitos.']);
            }
            if ($data['requested_document_type'] === 'receipt' && $sale->total_cents > 70000 && (! $customer?->tax_id || ! $customer?->name)) {
                throw ValidationException::withMessages(['customer_id' => 'La boleta mayor a S/ 700 requiere un cliente identificado.']);
            }

            $sale->forceFill([
                'customer_id' => $customer?->id,
                'customer_name' => $customer?->name ?? ($sale->customer_id ? null : $sale->customer_name),
                'requested_document_type' => $data['requested_document_type'],
            ])->save();

            return $sale->load(['customer', 'documents']);
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function registerAdjustment(Request $request, Sale $sale, SaleDocument $document): JsonResponse
    {
        abort_unless((int) $document->sale_id === (int) $sale->id, 404);
        $settings = SunatSetting::query()->whereKey(1)->first();
        abort_unless($settings?->billing_mode === 'manual' && $document->environment === 'external', 409,
            'Las notas externas se registran solo para comprobantes emitidos fuera de Lions, en modo manual.');
        $data = $request->validate([
            'adjustment_type' => ['required', 'in:credit_note,debit_note'],
            'series' => ['required', 'regex:/^[FB][A-Z0-9]{3}$/'],
            'number' => ['required', 'regex:/^[0-9]{1,8}$/'],
            'issue_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'total_cents' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'issued_via' => ['required', 'in:see_sol,pse'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:5120'],
        ]);
        if ($data['issue_date'] < $document->issue_date->toDateString()) {
            throw ValidationException::withMessages(['issue_date' => 'La nota no puede ser anterior al comprobante original.']);
        }
        if ($data['series'][0] !== ($document->document_type === 'invoice' ? 'F' : 'B')) {
            throw ValidationException::withMessages(['series' => 'La serie de la nota debe corresponder al tipo del comprobante original.']);
        }
        if (SaleDocumentAdjustment::query()->where('series', $data['series'])->where('number', $data['number'])->exists()) {
            throw ValidationException::withMessages(['number' => 'Esta nota ya está registrada.']);
        }
        if ($data['adjustment_type'] === 'credit_note') {
            $credited = (int) $document->adjustments()->where('adjustment_type', 'credit_note')->sum('total_cents');
            if ($credited + $data['total_cents'] > $document->total_cents) {
                throw ValidationException::withMessages(['total_cents' => 'Las notas de crédito no pueden superar el importe del comprobante original.']);
            }
        }

        $pdf = $request->file('pdf');
        $pdfPath = $pdf ? $pdf->store('cpe/adjustments', 'local') : null;
        try {
            $adjustment = $document->adjustments()->create([
                'user_id' => $request->user()->id,
                'adjustment_type' => $data['adjustment_type'],
                'series' => $data['series'], 'number' => $data['number'],
                'issue_date' => $data['issue_date'], 'total_cents' => $data['total_cents'],
                'reason' => trim($data['reason']), 'issued_via' => $data['issued_via'],
                'status' => 'registered_external', 'pdf_path' => $pdfPath,
            ]);
        } catch (\Throwable $exception) {
            if ($pdfPath) {
                Storage::disk('local')->delete($pdfPath);
            }
            throw $exception;
        }

        return response()->json(['data' => $adjustment->load('user')], 201);
    }

    public function attachPdf(Request $request, Sale $sale, SaleDocument $document): JsonResponse
    {
        abort_unless((int) $document->sale_id === (int) $sale->id, 404);
        abort_unless($document->environment === 'external', 409, 'Solo se puede adjuntar una representación externa.');
        $request->validate(['pdf' => ['required', 'file', 'mimes:pdf', 'max:5120']]);
        $path = $request->file('pdf')->store('cpe/external', 'local');
        $oldPath = $document->pdf_path;
        $document->forceFill(['pdf_path' => $path])->save();
        if ($oldPath) {
            Storage::disk('local')->delete($oldPath);
        }

        return response()->json(['data' => $document->fresh()]);
    }

    public function downloadPdf(Request $request, Sale $sale, SaleDocument $document, SaleDocumentPdf $pdf)
    {
        BranchAccess::requireWarehouse($request->user(), $sale->warehouse_id);
        abort_unless((int) $document->sale_id === (int) $sale->id, 404);
        if ($document->issued_via === 'see_contributor') {
            return response($pdf->render($document), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$document->series.'-'.$document->number.'.pdf"',
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        abort_unless($document->pdf_path, 404);

        return Storage::disk('local')->download($document->pdf_path, $document->series.'-'.$document->number.'.pdf', [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function emailPdf(Request $request, Sale $sale, SaleDocument $document, SaleDocumentPdf $pdf): JsonResponse
    {
        BranchAccess::requireWarehouse($request->user(), $sale->warehouse_id);
        abort_unless((int) $document->sale_id === (int) $sale->id, 404);
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        abort_unless(config('mail.default') === 'resend' && config('services.resend.key'), 503, 'Configura Resend antes de enviar comprobantes.');
        abort_unless($document->has_pdf, 409, 'El PDF del comprobante no está disponible.');
        $attachment = $document->issued_via === 'see_contributor'
            ? $pdf->render($document)
            : Storage::disk('local')->get($document->pdf_path);
        Mail::raw('Adjuntamos '.($document->document_type === 'invoice' ? 'la factura' : 'la boleta').' '.$document->series.'-'.$document->number.'.', function ($message) use ($data, $document, $attachment) {
            $message->to($data['email'])->subject('Comprobante '.$document->series.'-'.$document->number.' · U.LIONS')
                ->attachData($attachment, $document->series.'-'.$document->number.'.pdf', ['mime' => 'application/pdf']);
        });

        return response()->json(['message' => 'Comprobante enviado por correo.']);
    }

    public function issueCreditNote(Request $request, Sale $sale, SaleDocument $document, SunatCpeService $sunat, SaleReturnService $returns): JsonResponse
    {
        BranchAccess::requireWarehouse($request->user(), $sale->warehouse_id);
        abort_unless((int) $document->sale_id === (int) $sale->id, 404);
        abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403, 'Solo gerencia o administración pueden anular comprobantes.');
        $data = $request->validate([
            'operation_key' => ['required', 'string', 'max:100'],
            'reason_code' => ['required', 'in:'.implode(',', array_keys(SunatCpeService::CREDIT_NOTE_REASONS))],
            'reason' => ['required', 'string', 'min:5', 'max:250'],
            'refund_method' => ['nullable', 'in:cash,card,transfer,yape,plin,other'],
            'cash_session_id' => ['nullable', 'integer', 'exists:cash_sessions,id'],
        ]);
        $saleStillOpen = ! in_array($sale->status, ['cancelled', 'returned'], true);
        if ($saleStillOpen) {
            $this->assertRefundIsPossible($sale, $data);
        }

        $note = $sunat->issueCreditNote($document, $data['reason_code'], $data['reason'], $request->user());
        if ($note->status !== 'accepted') {
            return response()->json(['data' => $note, 'sale_cancelled' => false, 'message' => 'SUNAT rechazó la nota de crédito: '.($note->sunat_message ?: $note->status).'. La venta no se anuló.'], 201);
        }
        if (! $saleStillOpen) {
            return response()->json(['data' => $note, 'sale_cancelled' => true, 'message' => 'Nota de crédito '.$note->series.'-'.$note->number.' aceptada por SUNAT.'], 201);
        }

        try {
            $saleReturn = $returns->create($sale, [
                'operation_key' => $data['operation_key'],
                'reason' => 'Nota de crédito '.$note->series.'-'.$note->number.': '.trim($data['reason']),
                'refund_method' => $data['refund_method'] ?? null,
                'cash_session_id' => $data['cash_session_id'] ?? null,
            ], (int) $request->user()->id, true);
            $note->forceFill(['sale_return_id' => $saleReturn->id])->save();
        } catch (ValidationException|ConflictHttpException $exception) {
            $detail = $exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode(' ') : $exception->getMessage();

            return response()->json(['data' => $note, 'sale_cancelled' => false, 'message' => 'Nota de crédito '.$note->series.'-'.$note->number.' aceptada, pero la venta no se pudo anular: '.$detail.' Usa «Anular venta» para completar la devolución.'], 201);
        }

        return response()->json(['data' => $note->fresh(), 'sale_cancelled' => true, 'message' => 'Nota de crédito '.$note->series.'-'.$note->number.' aceptada por SUNAT. La venta quedó anulada y el stock fue reingresado.'], 201);
    }

    /**
     * Checks the refund prerequisites before SUNAT is contacted, so an accepted note is not left without its sale cancellation.
     *
     * @param  array{refund_method?: ?string, cash_session_id?: ?int}  $data
     */
    private function assertRefundIsPossible(Sale $sale, array $data): void
    {
        $refund = (int) $sale->paid_cents;
        if ($refund < 1) {
            return;
        }
        if (empty($data['refund_method'])) {
            throw ValidationException::withMessages(['refund_method' => 'Indica cómo se devolverá el importe ya cobrado.']);
        }
        if ($data['refund_method'] !== 'cash') {
            return;
        }
        $session = CashSession::query()->where('status', 'open')->where('warehouse_id', $sale->warehouse_id)->find($data['cash_session_id'] ?? null);
        if (! $session) {
            throw ValidationException::withMessages(['cash_session_id' => 'Abre caja en el almacén de la venta para devolver efectivo.']);
        }
        if ((int) $session->expected_cents < $refund) {
            throw ValidationException::withMessages(['refund_method' => 'El efectivo esperado en caja no cubre la devolución.']);
        }
    }

    public function downloadAdjustmentFile(Request $request, Sale $sale, SaleDocument $document, SaleDocumentAdjustment $adjustment, string $kind, SunatCpeService $sunat)
    {
        BranchAccess::requireWarehouse($request->user(), $sale->warehouse_id);
        abort_unless((int) $document->sale_id === (int) $sale->id && (int) $adjustment->sale_document_id === (int) $document->id, 404);
        $name = $adjustment->series.'-'.$adjustment->number.($kind === 'xml' ? '.xml' : '-CDR.xml');

        return response($sunat->downloadAdjustment($adjustment, $kind), 200, ['Content-Type' => 'application/xml; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }

    public function downloadAdjustmentPdf(Request $request, Sale $sale, SaleDocument $document, SaleDocumentAdjustment $adjustment, SaleDocumentPdf $pdf)
    {
        BranchAccess::requireWarehouse($request->user(), $sale->warehouse_id);
        abort_unless((int) $document->sale_id === (int) $sale->id && (int) $adjustment->sale_document_id === (int) $document->id, 404);
        if ($adjustment->issued_via === 'see_contributor') {
            return response($pdf->renderCreditNote($adjustment), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$adjustment->series.'-'.$adjustment->number.'.pdf"',
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        abort_unless($adjustment->pdf_path, 404);

        return Storage::disk('local')->download($adjustment->pdf_path, $adjustment->series.'-'.$adjustment->number.'.pdf', [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
