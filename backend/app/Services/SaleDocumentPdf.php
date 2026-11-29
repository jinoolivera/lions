<?php

namespace App\Services;

use App\Models\SaleDocument;
use App\Models\SaleDocumentAdjustment;
use DOMDocument;
use Dompdf\Dompdf;
use Dompdf\Options;
use DOMXPath;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

class SaleDocumentPdf
{
    public function render(SaleDocument $document): string
    {
        abort_unless($document->issued_via === 'see_contributor' && $document->status === 'accepted', 409, 'El comprobante aún no ha sido aceptado por SUNAT.');
        $document->loadMissing('sale.lines');
        abort_unless($document->xml_path, 409, 'Falta el XML firmado del comprobante.');

        return $this->renderPdf($document, app(SunatCpeService::class)->download($document, 'xml'), [
            'title' => $document->document_type === 'invoice' ? 'FACTURA ELECTRÓNICA' : 'BOLETA DE VENTA ELECTRÓNICA',
            'typeCode' => $document->document_type === 'invoice' ? '01' : '03',
            'lines' => $document->sale->lines, 'saleNumber' => $document->sale->sale_number, 'reference' => null,
        ]);
    }

    public function renderCreditNote(SaleDocumentAdjustment $note): string
    {
        abort_unless($note->issued_via === 'see_contributor' && $note->status === 'accepted', 409, 'La nota de crédito aún no ha sido aceptada por SUNAT.');
        $note->loadMissing('document.sale.lines');
        abort_unless($note->xml_path, 409, 'Falta el XML firmado de la nota de crédito.');
        $original = $note->document;

        return $this->renderPdf($note, app(SunatCpeService::class)->downloadAdjustment($note, 'xml'), [
            'title' => 'NOTA DE CRÉDITO ELECTRÓNICA', 'typeCode' => '07',
            'lines' => $original->sale->lines, 'saleNumber' => $original->sale->sale_number,
            'reference' => [
                'label' => ($original->document_type === 'invoice' ? 'Factura' : 'Boleta').' '.$original->series.'-'.$original->number.' del '.$original->issue_date->format('d/m/Y'),
                'reason' => $note->reason_code.' · '.(SunatCpeService::CREDIT_NOTE_REASONS[$note->reason_code] ?? '').' · '.$note->reason,
            ],
        ]);
    }

    /**
     * @param  array{title: string, typeCode: string, lines: iterable, saleNumber: string, reference: ?array{label: string, reason: string}}  $view
     */
    private function renderPdf(SaleDocument|SaleDocumentAdjustment $document, string $xml, array $view): string
    {
        $dom = new DOMDocument;
        abort_unless($dom->loadXML($xml, LIBXML_NONET), 409, 'El XML fiscal no es válido.');
        $digest = (new DOMXPath($dom))->query('//*[local-name()="DigestValue"]')->item(0)?->textContent;
        abort_unless($digest, 409, 'El XML firmado no contiene valor resumen para el QR.');
        $issuer = $document->issuer_snapshot ?: [];
        $customer = $document->customer_snapshot ?: [];
        $qrData = implode('|', [
            $issuer['ruc'] ?? '', $view['typeCode'],
            $document->series, $document->number,
            number_format(($document->igv_cents ?? 0) / 100, 2, '.', ''),
            number_format($document->total_cents / 100, 2, '.', ''), $document->issue_date->format('Y-m-d'),
            ($customer['tax_id_type'] ?? null) === 'ruc' ? '6' : (($customer['tax_id_type'] ?? null) === 'dni' ? '1' : '0'),
            $customer['tax_id'] ?? '', $digest,
        ]);
        $qr = base64_encode((new PngWriter)->write(new QrCode($qrData, errorCorrectionLevel: ErrorCorrectionLevel::Quartile, size: 240, margin: 8))->getString());
        $logo = base64_encode(file_get_contents(public_path('images/lions-logo.jpeg')));
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('pdf.sale-document', ['document' => $document, 'logo' => $logo, 'qr' => $qr] + $view)->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }
}
