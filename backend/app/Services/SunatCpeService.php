<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleDocumentAdjustment;
use App\Models\SunatSetting;
use App\Models\User;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use ZipArchive;

class SunatCpeService
{
    private const UBL = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';

    private const CREDIT_NOTE = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';

    private const CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    private const EXT = 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2';

    public function issueSale(Sale $sale, string $documentType, User $user): SaleDocument
    {
        $settings = SunatSetting::query()->whereKey(1)->firstOrFail();
        abort_unless($settings->billing_mode === 'integrated', 409, 'Activa el modo de emisión integrada en Facturación Perú.');
        abort_unless($settings->sending_enabled, 409, 'La emisión está desactivada en la configuración SUNAT.');
        abort_if(in_array($sale->status, ['cancelled', 'returned'], true), 409, 'No se puede emitir por una venta anulada o devuelta.');
        abort_unless($settings->ruc && $settings->legal_name && $settings->fiscal_address && $settings->ubigeo, 422, 'Completa RUC, razón social, domicilio fiscal y ubigeo en Facturación Perú.');
        abort_if($settings->environment === 'production' && (! $settings->sol_user || ! $settings->sol_password || ! $settings->certificate_path), 422, 'Producción requiere usuario SOL secundario y certificado digital.');
        abort_if($settings->environment === 'beta' && ! $settings->ruc, 422, 'Beta requiere el RUC emisor para autenticar y nombrar el XML.');
        abort_unless(in_array($documentType, ['invoice', 'receipt'], true), 422, 'Tipo de comprobante no admitido.');
        if ($sale->requested_document_type && $sale->requested_document_type !== $documentType) {
            throw ValidationException::withMessages(['document_type' => 'El tipo no coincide con el solicitado en la venta.']);
        }

        $sale->loadMissing(['lines', 'customer', 'warehouse.branch']);
        $branchId = $sale->warehouse?->branch_id;
        abort_unless($branchId, 422, 'Asigna la venta a una tienda antes de emitir.');
        if ($documentType === 'invoice' && ($sale->customer?->tax_id_type !== 'ruc' || ! preg_match('/^\d{11}$/', (string) $sale->customer?->tax_id))) {
            throw ValidationException::withMessages(['customer' => 'La factura requiere un cliente registrado con RUC de 11 dígitos.']);
        }
        if ($documentType === 'receipt' && $sale->total_cents > 70000 && (! $sale->customer?->tax_id || ! $sale->customer?->name)) {
            throw ValidationException::withMessages(['customer' => 'La boleta mayor a S/ 700 requiere un cliente identificado.']);
        }
        if (! $sale->lines->count()) {
            throw ValidationException::withMessages(['sale' => 'La venta no contiene líneas para emitir.']);
        }
        abort_unless($sale->total_cents > 0, 422, 'El comprobante requiere un total mayor a cero.');
        if ($documentType === 'invoice' && $sale->paid_cents < $sale->total_cents && ! $sale->due_date) {
            throw ValidationException::withMessages(['sale' => 'La factura a crédito requiere fecha de vencimiento.']);
        }
        if ((int) ($sale->returned_cents ?? 0) > 0) {
            throw ValidationException::withMessages(['sale' => 'Esta venta tiene una devolución; requiere una nota de crédito y no puede emitirse como factura original.']);
        }
        $counterColumn = 'next_'.($documentType === 'invoice' ? 'invoice' : 'receipt').'_'.$settings->environment;
        $rate = (float) ($settings->igv_rate ?: 18);
        $baseCents = $sale->lines->sum(fn ($line) => (int) round((int) $line->line_total_cents * 100 / (100 + $rate)));
        $document = DB::transaction(function () use ($settings, $counterColumn, $sale, $documentType, $user, $branchId, $baseCents): SaleDocument {
            $branch = Branch::query()->whereKey($branchId)->lockForUpdate()->firstOrFail();
            $existing = $sale->documents()->where('environment', $settings->environment)->lockForUpdate()->first();
            if ($existing && ($existing->status !== 'rejected' || $existing->document_type !== $documentType)) {
                throw ValidationException::withMessages(['sale' => 'Esta venta ya tiene un comprobante para el ambiente seleccionado.']);
            }
            $number = $existing?->number ?? (string) $branch->{$counterColumn};
            if (! $existing) {
                $branch->increment($counterColumn);
            }
            $series = $documentType === 'invoice' ? $branch->invoice_series : $branch->receipt_series;

            $attributes = [
                'user_id' => $user->id,
                'document_type' => $documentType,
                'series' => $existing?->series ?? $series,
                'number' => $number,
                'issue_date' => now()->toDateString(),
                'total_cents' => $sale->total_cents,
                'issued_via' => 'see_contributor',
                'environment' => $settings->environment,
                'status' => 'sending',
                'sent_at' => now(),
                'issuer_snapshot' => ['ruc' => $settings->ruc, 'legal_name' => $settings->legal_name, 'trade_name' => $settings->trade_name, 'fiscal_address' => $settings->fiscal_address, 'establishment_code' => $branch->sunat_establishment_code ?: '0000'],
                'customer_snapshot' => ['name' => $sale->customer?->name ?: ($sale->customer_name ?: 'CLIENTE VARIOS'), 'tax_id_type' => $sale->customer?->tax_id_type, 'tax_id' => $sale->customer?->tax_id, 'address' => $sale->customer?->address],
                'payment_snapshot' => ['pending_cents' => max(0, (int) $sale->total_cents - (int) $sale->paid_cents), 'due_date' => $sale->due_date?->format('Y-m-d')],
                'tax_base_cents' => $baseCents,
                'igv_cents' => (int) $sale->total_cents - $baseCents,
                'cdr_path' => null, 'sunat_response_code' => null, 'sunat_message' => null,
            ];
            if ($existing) {
                $existing->attempts()->create([
                    'status' => $existing->status, 'response_code' => $existing->sunat_response_code,
                    'message' => $existing->sunat_message, 'xml_path' => $existing->xml_path,
                    'cdr_path' => $existing->cdr_path, 'attempted_at' => $existing->sent_at,
                ]);
                $existing->forceFill($attributes)->save();

                return $existing;
            }

            return $sale->documents()->create($attributes);
        }, 3);

        try {
            $certificate = $this->certificateMaterial($settings);
            $xml = $this->buildInvoiceXml($sale, $document, $settings, $certificate);
            $xmlPath = 'sunat/documents/'.$document->environment.'/'.$document->id.'-'.Str::uuid().'.xml.enc';
            Storage::disk('local')->put($xmlPath, Crypt::encryptString($xml));
            $document->xml_path = $xmlPath;
            $fileBase = $this->fileBase($settings->ruc, $document->document_type === 'invoice' ? '01' : '03', $document->series, $document->number);
            $response = $this->sendBill($settings, $fileBase, $this->zipDocument($fileBase, $xml));
            $cdr = $this->extractCdr($response);
            $cdrPath = 'sunat/cdr/'.$document->environment.'/'.$document->id.'-'.Str::uuid().'.xml.enc';
            Storage::disk('local')->put($cdrPath, Crypt::encryptString($cdr));
            [$code, $message] = $this->readCdrResult($cdr);
            $document->cdr_path = $cdrPath;
            $document->sunat_response_code = $code;
            $document->sunat_message = $message;
            $document->status = $code === '0' ? 'accepted' : 'rejected';
            $document->save();
        } catch (SunatRejectedException $exception) {
            $document->status = 'rejected';
            $document->sunat_message = mb_substr($exception->getMessage(), 0, 2000);
            $document->save();
        } catch (\Throwable $exception) {
            report($exception);
            $document->status = 'communication_error';
            $document->sunat_message = mb_substr($exception->getMessage(), 0, 2000);
            $document->save();
            throw ValidationException::withMessages(['sunat' => 'SUNAT no confirmó el comprobante. Número reservado: '.$document->series.'-'.$document->number.'. '.$exception->getMessage()]);
        }

        return $document->fresh();
    }

    /**
     * Credit-note reasons (SUNAT catalogue 09) that void the whole referenced document.
     *
     * @var array<string, string>
     */
    public const CREDIT_NOTE_REASONS = [
        '01' => 'Anulación de la operación',
        '02' => 'Anulación por error en el RUC',
        '06' => 'Devolución total',
    ];

    public function issueCreditNote(SaleDocument $document, string $reasonCode, string $reason, User $user): SaleDocumentAdjustment
    {
        $settings = SunatSetting::query()->whereKey(1)->firstOrFail();
        abort_unless($settings->billing_mode === 'integrated', 409, 'Activa el modo de emisión integrada en Facturación Perú.');
        abort_unless($settings->sending_enabled, 409, 'La emisión está desactivada en la configuración SUNAT.');
        abort_unless($document->issued_via === 'see_contributor' && $document->status === 'accepted', 409, 'Solo se puede anular un comprobante emitido desde Lions y aceptado por SUNAT.');
        abort_unless($document->environment === $settings->environment, 409, 'El comprobante pertenece a otro ambiente SUNAT que el configurado.');
        abort_unless(array_key_exists($reasonCode, self::CREDIT_NOTE_REASONS), 422, 'Motivo de nota de crédito no admitido.');
        if ($reasonCode === '02' && $document->document_type !== 'invoice') {
            throw ValidationException::withMessages(['reason_code' => 'La anulación por error en el RUC solo aplica a facturas.']);
        }

        $document->loadMissing(['sale.lines.product', 'sale.warehouse']);
        $sale = $document->sale;
        $branchId = $sale->warehouse?->branch_id;
        abort_unless($branchId, 422, 'Asigna la venta a una tienda antes de emitir.');
        $kind = $document->document_type === 'invoice' ? 'invoice' : 'receipt';
        $counterColumn = 'next_'.$kind.'_credit_'.$settings->environment;

        $note = DB::transaction(function () use ($settings, $document, $branchId, $kind, $counterColumn, $reasonCode, $reason, $user): SaleDocumentAdjustment {
            $branch = Branch::query()->whereKey($branchId)->lockForUpdate()->firstOrFail();
            SaleDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $existing = $document->adjustments()->where('adjustment_type', 'credit_note')->where('environment', $settings->environment)->lockForUpdate()->first();
            if ($existing && $existing->status !== 'rejected') {
                throw ValidationException::withMessages(['document' => 'Este comprobante ya tiene la nota de crédito '.$existing->series.'-'.$existing->number.' ('.$existing->status.').']);
            }
            $series = $existing?->series ?? $branch->{$kind.'_credit_series'};
            if (! $series) {
                throw ValidationException::withMessages(['series' => 'Configura la serie de notas de crédito de la tienda.']);
            }
            $number = $existing?->number ?? (string) $branch->{$counterColumn};
            if (! $existing) {
                $branch->increment($counterColumn);
            }
            $attributes = [
                'user_id' => $user->id, 'adjustment_type' => 'credit_note', 'series' => $series, 'number' => $number,
                'issue_date' => now()->toDateString(), 'total_cents' => $document->total_cents,
                'issued_via' => 'see_contributor', 'environment' => $settings->environment, 'status' => 'sending',
                'reason_code' => $reasonCode, 'reason' => trim($reason), 'sent_at' => now(),
                'issuer_snapshot' => $document->issuer_snapshot, 'customer_snapshot' => $document->customer_snapshot,
                'tax_base_cents' => $document->tax_base_cents, 'igv_cents' => $document->igv_cents,
                'xml_path' => null, 'cdr_path' => null, 'sunat_response_code' => null, 'sunat_message' => null,
            ];
            if ($existing) {
                $existing->forceFill($attributes)->save();

                return $existing;
            }

            return $document->adjustments()->create($attributes);
        }, 3);

        try {
            $certificate = $this->certificateMaterial($settings);
            $xml = $this->buildCreditNoteXml($document, $note, $settings, $certificate);
            $xmlPath = 'sunat/credit-notes/'.$note->environment.'/'.$note->id.'-'.Str::uuid().'.xml.enc';
            Storage::disk('local')->put($xmlPath, Crypt::encryptString($xml));
            $note->xml_path = $xmlPath;
            $fileBase = $this->fileBase($settings->ruc, '07', $note->series, $note->number);
            $cdr = $this->extractCdr($this->sendBill($settings, $fileBase, $this->zipDocument($fileBase, $xml)));
            $cdrPath = 'sunat/cdr/'.$note->environment.'/credit-'.$note->id.'-'.Str::uuid().'.xml.enc';
            Storage::disk('local')->put($cdrPath, Crypt::encryptString($cdr));
            [$code, $message] = $this->readCdrResult($cdr);
            $note->cdr_path = $cdrPath;
            $note->sunat_response_code = $code;
            $note->sunat_message = $message;
            $note->status = $code === '0' ? 'accepted' : 'rejected';
            $note->save();
        } catch (SunatRejectedException $exception) {
            $note->status = 'rejected';
            $note->sunat_message = mb_substr($exception->getMessage(), 0, 2000);
            $note->save();
        } catch (\Throwable $exception) {
            report($exception);
            $note->status = 'communication_error';
            $note->sunat_message = mb_substr($exception->getMessage(), 0, 2000);
            $note->save();
            throw ValidationException::withMessages(['sunat' => 'SUNAT no confirmó la nota de crédito. Número reservado: '.$note->series.'-'.$note->number.'. '.$exception->getMessage()]);
        }

        return $note->fresh();
    }

    public function downloadAdjustment(SaleDocumentAdjustment $adjustment, string $kind): string
    {
        $path = $kind === 'cdr' ? $adjustment->cdr_path : $adjustment->xml_path;
        abort_unless($path, 404, 'El archivo todavía no está disponible.');

        return Crypt::decryptString(Storage::disk('local')->get($path));
    }

    private function buildCreditNoteXml(SaleDocument $document, SaleDocumentAdjustment $note, SunatSetting $settings, array $certificate): string
    {
        $sale = $document->sale;
        $doc = new DOMDocument('1.0', 'ISO-8859-1');
        $doc->formatOutput = false;
        $root = $doc->createElementNS(self::CREDIT_NOTE, 'CreditNote');
        $doc->appendChild($root);
        foreach (['cac' => self::CAC, 'cbc' => self::CBC, 'ext' => self::EXT, 'ds' => 'http://www.w3.org/2000/09/xmldsig#'] as $prefix => $uri) {
            $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:'.$prefix, $uri);
        }
        $exts = $root->appendChild($doc->createElementNS(self::EXT, 'ext:UBLExtensions'));
        $ext = $exts->appendChild($doc->createElementNS(self::EXT, 'ext:UBLExtension'));
        $signatureSlot = $ext->appendChild($doc->createElementNS(self::EXT, 'ext:ExtensionContent'));

        $reference = $document->series.'-'.$document->number;
        $referenceType = $document->document_type === 'invoice' ? '01' : '03';
        $this->el($doc, $root, self::CBC, 'cbc:UBLVersionID', '2.1');
        $this->el($doc, $root, self::CBC, 'cbc:CustomizationID', '2.0');
        $this->el($doc, $root, self::CBC, 'cbc:ID', $note->series.'-'.$note->number);
        $this->el($doc, $root, self::CBC, 'cbc:IssueDate', $note->issue_date->format('Y-m-d'));
        $this->el($doc, $root, self::CBC, 'cbc:IssueTime', now()->format('H:i:s'));
        $words = $this->el($doc, $root, self::CBC, 'cbc:Note', $this->amountInWords($note->total_cents));
        $words->setAttribute('languageLocaleID', '1000');
        $currency = $this->el($doc, $root, self::CBC, 'cbc:DocumentCurrencyCode', 'PEN');
        $currency->setAttribute('listID', 'ISO 4217 Alpha');
        $currency->setAttribute('listName', 'Currency');
        $currency->setAttribute('listAgencyName', 'United Nations Economic Commission for Europe');
        $discrepancy = $root->appendChild($doc->createElementNS(self::CAC, 'cac:DiscrepancyResponse'));
        $this->el($doc, $discrepancy, self::CBC, 'cbc:ReferenceID', $reference);
        $responseCode = $this->el($doc, $discrepancy, self::CBC, 'cbc:ResponseCode', $note->reason_code);
        $responseCode->setAttribute('listAgencyName', 'PE:SUNAT');
        $responseCode->setAttribute('listName', 'Tipo de nota de credito');
        $responseCode->setAttribute('listURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo09');
        $this->el($doc, $discrepancy, self::CBC, 'cbc:Description', mb_substr($note->reason, 0, 250));
        $billing = $root->appendChild($doc->createElementNS(self::CAC, 'cac:BillingReference'));
        $invoiceReference = $billing->appendChild($doc->createElementNS(self::CAC, 'cac:InvoiceDocumentReference'));
        $this->el($doc, $invoiceReference, self::CBC, 'cbc:ID', $reference);
        $typeCode = $this->el($doc, $invoiceReference, self::CBC, 'cbc:DocumentTypeCode', $referenceType);
        $typeCode->setAttribute('listAgencyName', 'PE:SUNAT');
        $typeCode->setAttribute('listName', 'Tipo de Documento');
        $typeCode->setAttribute('listURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo01');
        $this->appendUblSignatureParty($doc, $root, $settings);
        $this->appendSupplier($doc, $root, $settings, $document->issuer_snapshot['establishment_code'] ?? '0000');
        $customer = $document->customer_snapshot ?: [];
        $this->appendCustomer($doc, $root, ['name' => $customer['name'] ?? null, 'tax_id_type' => $customer['tax_id_type'] ?? null, 'tax_id' => $customer['tax_id'] ?? null], $document->document_type);

        $rate = (float) ($settings->igv_rate ?: 18);
        $taxTotal = 0;
        $baseTotal = 0;
        $lineData = [];
        foreach ($sale->lines as $line) {
            $gross = (int) $line->line_total_cents;
            $base = (int) round($gross * 100 / (100 + $rate));
            $taxTotal += $gross - $base;
            $baseTotal += $base;
            $lineData[] = [$line, $gross, $base, $gross - $base];
        }
        abort_unless($baseTotal + $taxTotal === (int) $note->total_cents, 409, 'Las líneas de la venta ya no coinciden con el comprobante original.');
        $taxNode = $root->appendChild($doc->createElementNS(self::CAC, 'cac:TaxTotal'));
        $this->money($doc, $taxNode, 'cbc:TaxAmount', $taxTotal);
        $this->appendIgvSubtotal($doc, $taxNode, $baseTotal, $taxTotal, $rate);
        $legal = $root->appendChild($doc->createElementNS(self::CAC, 'cac:LegalMonetaryTotal'));
        $this->money($doc, $legal, 'cbc:PayableAmount', $note->total_cents);

        foreach ($lineData as $index => [$line, $gross, $base, $tax]) {
            $quantity = (float) $line->quantity;
            $node = $root->appendChild($doc->createElementNS(self::CAC, 'cac:CreditNoteLine'));
            $this->el($doc, $node, self::CBC, 'cbc:ID', (string) ($index + 1));
            $qty = $this->el($doc, $node, self::CBC, 'cbc:CreditedQuantity', $this->decimal($line->quantity));
            $qty->setAttribute('unitCode', 'NIU');
            $this->money($doc, $node, 'cbc:LineExtensionAmount', $base);
            $pricing = $node->appendChild($doc->createElementNS(self::CAC, 'cac:PricingReference'));
            $alternative = $pricing->appendChild($doc->createElementNS(self::CAC, 'cac:AlternativeConditionPrice'));
            $unitPrice = $doc->createElementNS(self::CBC, 'cbc:PriceAmount', number_format($gross / 100 / $quantity, 6, '.', ''));
            $unitPrice->setAttribute('currencyID', 'PEN');
            $alternative->appendChild($unitPrice);
            $priceType = $this->el($doc, $alternative, self::CBC, 'cbc:PriceTypeCode', '01');
            $priceType->setAttribute('listName', 'SUNAT:Tipo de Precio');
            $priceType->setAttribute('listAgencyName', 'PE:SUNAT');
            $lineTax = $node->appendChild($doc->createElementNS(self::CAC, 'cac:TaxTotal'));
            $this->money($doc, $lineTax, 'cbc:TaxAmount', $tax);
            $this->appendIgvSubtotal($doc, $lineTax, $base, $tax, $rate);
            $item = $node->appendChild($doc->createElementNS(self::CAC, 'cac:Item'));
            $this->el($doc, $item, self::CBC, 'cbc:Description', $line->product_name_snapshot);
            $sellerId = $item->appendChild($doc->createElementNS(self::CAC, 'cac:SellersItemIdentification'));
            $this->el($doc, $sellerId, self::CBC, 'cbc:ID', $line->product?->sku ?? (string) $line->product_id);
            $price = $node->appendChild($doc->createElementNS(self::CAC, 'cac:Price'));
            $unitBase = $doc->createElementNS(self::CBC, 'cbc:PriceAmount', number_format($base / 100 / $quantity, 6, '.', ''));
            $unitBase->setAttribute('currencyID', 'PEN');
            $price->appendChild($unitBase);
        }

        return $this->signAndSerialize($doc, $signatureSlot, $certificate);
    }

    private function appendIgvSubtotal(DOMDocument $doc, DOMElement $taxNode, int $baseCents, int $taxCents, float $rate): void
    {
        $subtotal = $taxNode->appendChild($doc->createElementNS(self::CAC, 'cac:TaxSubtotal'));
        $this->money($doc, $subtotal, 'cbc:TaxableAmount', $baseCents);
        $this->money($doc, $subtotal, 'cbc:TaxAmount', $taxCents);
        $category = $subtotal->appendChild($doc->createElementNS(self::CAC, 'cac:TaxCategory'));
        $categoryId = $this->el($doc, $category, self::CBC, 'cbc:ID', 'S');
        $categoryId->setAttribute('schemeID', 'UN/ECE 5305');
        $categoryId->setAttribute('schemeName', 'Tax Category Identifier');
        $categoryId->setAttribute('schemeAgencyName', 'United Nations Economic Commission for Europe');
        $this->el($doc, $category, self::CBC, 'cbc:Percent', number_format($rate, 2, '.', ''));
        $exemption = $this->el($doc, $category, self::CBC, 'cbc:TaxExemptionReasonCode', '10');
        $exemption->setAttribute('listAgencyName', 'PE:SUNAT');
        $exemption->setAttribute('listName', 'SUNAT:Codigo de Tipo de Afectación del IGV');
        $exemption->setAttribute('listURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo07');
        $this->taxScheme($doc, $category);
    }

    public function download(SaleDocument $document, string $kind): string
    {
        $path = $kind === 'cdr' ? $document->cdr_path : $document->xml_path;
        abort_unless($path, 404, 'El archivo todavía no está disponible.');

        return Crypt::decryptString(Storage::disk('local')->get($path));
    }

    private function buildInvoiceXml(Sale $sale, SaleDocument $document, SunatSetting $settings, array $certificate): string
    {
        $doc = new DOMDocument('1.0', 'ISO-8859-1');
        // Whitespace added after signing changes the canonicalized document and invalidates DigestValue.
        $doc->formatOutput = false;
        $root = $doc->createElementNS(self::UBL, 'Invoice');
        $doc->appendChild($root);
        foreach (['cac' => self::CAC, 'cbc' => self::CBC, 'ext' => self::EXT, 'ds' => 'http://www.w3.org/2000/09/xmldsig#'] as $prefix => $uri) {
            $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:'.$prefix, $uri);
        }
        $exts = $root->appendChild($doc->createElementNS(self::EXT, 'ext:UBLExtensions'));
        $ext = $exts->appendChild($doc->createElementNS(self::EXT, 'ext:UBLExtension'));
        $signatureSlot = $ext->appendChild($doc->createElementNS(self::EXT, 'ext:ExtensionContent'));

        $this->el($doc, $root, self::CBC, 'cbc:UBLVersionID', '2.1');
        $this->el($doc, $root, self::CBC, 'cbc:CustomizationID', '2.0');
        $profile = $this->el($doc, $root, self::CBC, 'cbc:ProfileID', '0101');
        $profile->setAttribute('schemeName', 'SUNAT:Identificador de Tipo de Operación');
        $profile->setAttribute('schemeAgencyName', 'PE:SUNAT');
        $profile->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo51');
        $this->el($doc, $root, self::CBC, 'cbc:ID', $document->series.'-'.$document->number);
        $this->el($doc, $root, self::CBC, 'cbc:IssueDate', $document->issue_date->format('Y-m-d'));
        $this->el($doc, $root, self::CBC, 'cbc:IssueTime', now()->format('H:i:s'));
        $type = $this->el($doc, $root, self::CBC, 'cbc:InvoiceTypeCode', $document->document_type === 'invoice' ? '01' : '03');
        $type->setAttribute('listID', '0101');
        $type->setAttribute('listAgencyName', 'PE:SUNAT');
        $type->setAttribute('listName', 'Tipo de Documento');
        $type->setAttribute('listURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo01');
        $type->setAttribute('listSchemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo51');
        $type->setAttribute('name', 'Tipo de Operacion');
        $note = $this->el($doc, $root, self::CBC, 'cbc:Note', $this->amountInWords($sale->total_cents));
        $note->setAttribute('languageLocaleID', '1000');
        $currency = $this->el($doc, $root, self::CBC, 'cbc:DocumentCurrencyCode', 'PEN');
        $currency->setAttribute('listID', 'ISO 4217 Alpha');
        $currency->setAttribute('listName', 'Currency');
        $currency->setAttribute('listAgencyName', 'United Nations Economic Commission for Europe');
        $this->el($doc, $root, self::CBC, 'cbc:LineCountNumeric', (string) $sale->lines->count());
        $this->appendUblSignatureParty($doc, $root, $settings);
        $this->appendSupplier($doc, $root, $settings, $document->issuer_snapshot['establishment_code'] ?? '0000');
        $this->appendCustomer($doc, $root, [
            'name' => $sale->customer?->name ?: ($sale->customer_name ?: 'CLIENTE VARIOS'),
            'tax_id_type' => $sale->customer?->tax_id_type, 'tax_id' => $sale->customer?->tax_id,
        ], $document->document_type);

        if ($document->document_type === 'invoice') {
            $credit = max(0, (int) $sale->total_cents - (int) $sale->paid_cents);
            $payment = $root->appendChild($doc->createElementNS(self::CAC, 'cac:PaymentTerms'));
            $this->el($doc, $payment, self::CBC, 'cbc:ID', 'FormaPago');
            $this->el($doc, $payment, self::CBC, 'cbc:PaymentMeansID', $credit > 0 ? 'Credito' : 'Contado');
            if ($credit > 0) {
                $this->money($doc, $payment, 'cbc:Amount', $credit);
                $installment = $root->appendChild($doc->createElementNS(self::CAC, 'cac:PaymentTerms'));
                $this->el($doc, $installment, self::CBC, 'cbc:ID', 'FormaPago');
                $this->el($doc, $installment, self::CBC, 'cbc:PaymentMeansID', 'Cuota001');
                $this->money($doc, $installment, 'cbc:Amount', $credit);
                $this->el($doc, $installment, self::CBC, 'cbc:PaymentDueDate', $sale->due_date->format('Y-m-d'));
            }
        }

        $rate = (float) ($settings->igv_rate ?: 18);
        $taxTotal = 0;
        $baseTotal = 0;
        $lineData = [];
        foreach ($sale->lines as $line) {
            $gross = (int) $line->line_total_cents;
            $base = (int) round($gross * 100 / (100 + $rate));
            $tax = $gross - $base;
            $taxTotal += $tax;
            $baseTotal += $base;
            $lineData[] = [$line, $gross, $base, $tax];
        }
        $taxNode = $root->appendChild($doc->createElementNS(self::CAC, 'cac:TaxTotal'));
        $this->money($doc, $taxNode, 'cbc:TaxAmount', $taxTotal);
        $subtotal = $taxNode->appendChild($doc->createElementNS(self::CAC, 'cac:TaxSubtotal'));
        $this->money($doc, $subtotal, 'cbc:TaxableAmount', $baseTotal);
        $this->money($doc, $subtotal, 'cbc:TaxAmount', $taxTotal);
        $category = $subtotal->appendChild($doc->createElementNS(self::CAC, 'cac:TaxCategory'));
        $taxCategoryId = $this->el($doc, $category, self::CBC, 'cbc:ID', 'S');
        $taxCategoryId->setAttribute('schemeID', 'UN/ECE 5305');
        $taxCategoryId->setAttribute('schemeName', 'Tax Category Identifier');
        $taxCategoryId->setAttribute('schemeAgencyName', 'United Nations Economic Commission for Europe');
        $this->el($doc, $category, self::CBC, 'cbc:Percent', number_format($rate, 2, '.', ''));
        $reason = $this->el($doc, $category, self::CBC, 'cbc:TaxExemptionReasonCode', '10');
        $reason->setAttribute('listAgencyName', 'PE:SUNAT');
        $reason->setAttribute('listName', 'SUNAT:Codigo de Tipo de Afectación del IGV');
        $reason->setAttribute('listURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo07');
        $this->taxScheme($doc, $category);

        $legal = $root->appendChild($doc->createElementNS(self::CAC, 'cac:LegalMonetaryTotal'));
        $this->money($doc, $legal, 'cbc:LineExtensionAmount', $baseTotal);
        $this->money($doc, $legal, 'cbc:TaxInclusiveAmount', $sale->total_cents);
        $this->money($doc, $legal, 'cbc:PayableAmount', $sale->total_cents);

        foreach ($lineData as $index => [$line, $gross, $base, $tax]) {
            $node = $root->appendChild($doc->createElementNS(self::CAC, 'cac:InvoiceLine'));
            $this->el($doc, $node, self::CBC, 'cbc:ID', (string) ($index + 1));
            $qty = $this->el($doc, $node, self::CBC, 'cbc:InvoicedQuantity', $this->decimal($line->quantity));
            $qty->setAttribute('unitCode', 'NIU');
            $this->money($doc, $node, 'cbc:LineExtensionAmount', $base);
            $pricing = $node->appendChild($doc->createElementNS(self::CAC, 'cac:PricingReference'));
            $alternative = $pricing->appendChild($doc->createElementNS(self::CAC, 'cac:AlternativeConditionPrice'));
            $saleUnitPrice = $doc->createElementNS(self::CBC, 'cbc:PriceAmount', number_format($gross / 100 / (float) $line->quantity, 6, '.', ''));
            $saleUnitPrice->setAttribute('currencyID', 'PEN');
            $alternative->appendChild($saleUnitPrice);
            $priceType = $this->el($doc, $alternative, self::CBC, 'cbc:PriceTypeCode', '01');
            $priceType->setAttribute('listName', 'SUNAT:Tipo de Precio');
            $priceType->setAttribute('listAgencyName', 'PE:SUNAT');
            if ((int) $line->discount_cents > 0) {
                $undiscountedBase = (int) round((int) $line->subtotal_cents * 100 / (100 + $rate));
                $discountBase = $undiscountedBase - $base;
                $allowance = $node->appendChild($doc->createElementNS(self::CAC, 'cac:AllowanceCharge'));
                $this->el($doc, $allowance, self::CBC, 'cbc:ChargeIndicator', 'false');
                $this->el($doc, $allowance, self::CBC, 'cbc:AllowanceChargeReasonCode', '00');
                $this->el($doc, $allowance, self::CBC, 'cbc:MultiplierFactorNumeric', number_format($discountBase / $undiscountedBase, 5, '.', ''));
                $this->money($doc, $allowance, 'cbc:Amount', $discountBase);
                $this->money($doc, $allowance, 'cbc:BaseAmount', $undiscountedBase);
            }
            $lineTax = $node->appendChild($doc->createElementNS(self::CAC, 'cac:TaxTotal'));
            $this->money($doc, $lineTax, 'cbc:TaxAmount', $tax);
            $lineSub = $lineTax->appendChild($doc->createElementNS(self::CAC, 'cac:TaxSubtotal'));
            $this->money($doc, $lineSub, 'cbc:TaxableAmount', $base);
            $this->money($doc, $lineSub, 'cbc:TaxAmount', $tax);
            $lineCategory = $lineSub->appendChild($doc->createElementNS(self::CAC, 'cac:TaxCategory'));
            $lineCategoryId = $this->el($doc, $lineCategory, self::CBC, 'cbc:ID', 'S');
            $lineCategoryId->setAttribute('schemeID', 'UN/ECE 5305');
            $lineCategoryId->setAttribute('schemeName', 'Tax Category Identifier');
            $lineCategoryId->setAttribute('schemeAgencyName', 'United Nations Economic Commission for Europe');
            $this->el($doc, $lineCategory, self::CBC, 'cbc:Percent', number_format($rate, 2, '.', ''));
            $lineReason = $this->el($doc, $lineCategory, self::CBC, 'cbc:TaxExemptionReasonCode', '10');
            $lineReason->setAttribute('listAgencyName', 'PE:SUNAT');
            $lineReason->setAttribute('listName', 'SUNAT:Codigo de Tipo de Afectación del IGV');
            $lineReason->setAttribute('listURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo07');
            $this->taxScheme($doc, $lineCategory);
            $item = $node->appendChild($doc->createElementNS(self::CAC, 'cac:Item'));
            $this->el($doc, $item, self::CBC, 'cbc:Description', $line->product_name_snapshot);
            $sellerId = $item->appendChild($doc->createElementNS(self::CAC, 'cac:SellersItemIdentification'));
            $this->el($doc, $sellerId, self::CBC, 'cbc:ID', $line->product?->sku ?? (string) $line->product_id);
            $price = $node->appendChild($doc->createElementNS(self::CAC, 'cac:Price'));
            $unitBase = $doc->createElementNS(self::CBC, 'cbc:PriceAmount', number_format((int) $line->unit_price_cents / (100 + $rate), 6, '.', ''));
            $unitBase->setAttribute('currencyID', 'PEN');
            $price->appendChild($unitBase);
        }

        return $this->signAndSerialize($doc, $signatureSlot, $certificate);
    }

    private function signAndSerialize(DOMDocument $doc, DOMElement $signatureSlot, array $certificate): string
    {
        $signature = new XMLSecurityDSig('SignatureSP');
        $signature->setCanonicalMethod(XMLSecurityDSig::C14N);
        $signature->addReference($doc, XMLSecurityDSig::SHA1, ['http://www.w3.org/2000/09/xmldsig#enveloped-signature'], ['force_uri' => true]);
        $key = new XMLSecurityKey(XMLSecurityKey::RSA_SHA1, ['type' => 'private']);
        $key->loadKey($certificate['private_key']);
        // sign() inserts the signature first, then canonicalizes SignedInfo in its final namespace context.
        $signature->sign($key, $signatureSlot);
        $signature->add509Cert($certificate['certificate']);

        $xml = $doc->saveXML();
        if (! is_string($xml)) {
            throw new \RuntimeException('No se pudo construir el XML UBL.');
        }

        return $xml;
    }

    private function appendUblSignatureParty(DOMDocument $doc, DOMElement $root, SunatSetting $settings): void
    {
        $signature = $root->appendChild($doc->createElementNS(self::CAC, 'cac:Signature'));
        $this->el($doc, $signature, self::CBC, 'cbc:ID', 'SIGN'.$settings->ruc);
        $party = $signature->appendChild($doc->createElementNS(self::CAC, 'cac:SignatoryParty'));
        $identification = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyIdentification'));
        $this->el($doc, $identification, self::CBC, 'cbc:ID', $settings->ruc);
        $legal = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyLegalEntity'));
        $this->el($doc, $legal, self::CBC, 'cbc:RegistrationName', $settings->legal_name);
        $attachment = $signature->appendChild($doc->createElementNS(self::CAC, 'cac:DigitalSignatureAttachment'));
        $external = $attachment->appendChild($doc->createElementNS(self::CAC, 'cac:ExternalReference'));
        $this->el($doc, $external, self::CBC, 'cbc:URI', '#SignatureSP');
    }

    private function appendSupplier(DOMDocument $doc, DOMElement $root, SunatSetting $settings, string $establishmentCode): void
    {
        $supplier = $root->appendChild($doc->createElementNS(self::CAC, 'cac:AccountingSupplierParty'));
        $party = $supplier->appendChild($doc->createElementNS(self::CAC, 'cac:Party'));
        $identification = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyIdentification'));
        $partyId = $this->el($doc, $identification, self::CBC, 'cbc:ID', $settings->ruc);
        $partyId->setAttribute('schemeID', '6');
        $partyId->setAttribute('schemeName', 'Documento de Identidad');
        $partyId->setAttribute('schemeAgencyName', 'PE:SUNAT');
        $partyId->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');
        if ($settings->trade_name) {
            $partyName = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyName'));
            $this->el($doc, $partyName, self::CBC, 'cbc:Name', $settings->trade_name);
        }
        $taxScheme = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyTaxScheme'));
        $this->el($doc, $taxScheme, self::CBC, 'cbc:RegistrationName', $settings->legal_name);
        $ruc = $this->el($doc, $taxScheme, self::CBC, 'cbc:CompanyID', $settings->ruc);
        $ruc->setAttribute('schemeID', '6');
        $ruc->setAttribute('schemeName', 'SUNAT:Identificador de Documento de Identidad');
        $ruc->setAttribute('schemeAgencyName', 'PE:SUNAT');
        $ruc->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');
        $establishment = $taxScheme->appendChild($doc->createElementNS(self::CAC, 'cac:RegistrationAddress'));
        $this->el($doc, $establishment, self::CBC, 'cbc:AddressTypeCode', $establishmentCode);
        $taxCode = $taxScheme->appendChild($doc->createElementNS(self::CAC, 'cac:TaxScheme'));
        $this->el($doc, $taxCode, self::CBC, 'cbc:ID', '-');

        $legalEntity = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyLegalEntity'));
        $this->el($doc, $legalEntity, self::CBC, 'cbc:RegistrationName', $settings->legal_name);
        $address = $legalEntity->appendChild($doc->createElementNS(self::CAC, 'cac:RegistrationAddress'));
        $ubigeo = $this->el($doc, $address, self::CBC, 'cbc:ID', $settings->ubigeo);
        $ubigeo->setAttribute('schemeName', 'Ubigeos');
        $ubigeo->setAttribute('schemeAgencyName', 'PE:INEI');
        $this->el($doc, $address, self::CBC, 'cbc:AddressTypeCode', $establishmentCode);
        $line = $address->appendChild($doc->createElementNS(self::CAC, 'cac:AddressLine'));
        $this->el($doc, $line, self::CBC, 'cbc:Line', $settings->fiscal_address);
        $country = $address->appendChild($doc->createElementNS(self::CAC, 'cac:Country'));
        $countryCode = $this->el($doc, $country, self::CBC, 'cbc:IdentificationCode', 'PE');
        $countryCode->setAttribute('listID', 'ISO 3166-1');
        $countryCode->setAttribute('listName', 'Country');
        $countryCode->setAttribute('listAgencyName', 'United Nations Economic Commission for Europe');
    }

    /**
     * @param  array{name: ?string, tax_id_type: ?string, tax_id: ?string}  $record
     */
    private function appendCustomer(DOMDocument $doc, DOMElement $root, array $record, string $documentType): void
    {
        $customer = $root->appendChild($doc->createElementNS(self::CAC, 'cac:AccountingCustomerParty'));
        $party = $customer->appendChild($doc->createElementNS(self::CAC, 'cac:Party'));
        $name = $record['name'] ?: 'CLIENTE VARIOS';
        $taxId = (string) ($record['tax_id'] ?? '');
        if (($record['tax_id_type'] ?? null) === 'ruc' && preg_match('/^\\d{11}$/', $taxId)) {
            $idCode = '6';
            $idNumber = $taxId;
        } elseif (($record['tax_id_type'] ?? null) === 'dni' && preg_match('/^\\d{8}$/', $taxId)) {
            $idCode = '1';
            $idNumber = $taxId;
        } elseif ($documentType === 'invoice') {
            throw ValidationException::withMessages(['customer' => 'Registra el RUC del cliente antes de emitir factura.']);
        } elseif ($taxId !== '') {
            $idCode = '0';
            $idNumber = $taxId;
        } else {
            $idCode = '0';
            $idNumber = '0';
        }
        $identification = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyIdentification'));
        $partyId = $this->el($doc, $identification, self::CBC, 'cbc:ID', $idNumber);
        $partyId->setAttribute('schemeID', $idCode);
        $partyId->setAttribute('schemeName', 'Documento de Identidad');
        $partyId->setAttribute('schemeAgencyName', 'PE:SUNAT');
        $partyId->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');
        $taxScheme = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyTaxScheme'));
        $this->el($doc, $taxScheme, self::CBC, 'cbc:RegistrationName', $name);
        $id = $this->el($doc, $taxScheme, self::CBC, 'cbc:CompanyID', $idNumber);
        $id->setAttribute('schemeID', $idCode);
        $id->setAttribute('schemeName', 'SUNAT:Identificador de Documento de Identidad');
        $id->setAttribute('schemeAgencyName', 'PE:SUNAT');
        $id->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');
        $taxCode = $taxScheme->appendChild($doc->createElementNS(self::CAC, 'cac:TaxScheme'));
        $this->el($doc, $taxCode, self::CBC, 'cbc:ID', '-');
        $legalEntity = $party->appendChild($doc->createElementNS(self::CAC, 'cac:PartyLegalEntity'));
        $this->el($doc, $legalEntity, self::CBC, 'cbc:RegistrationName', $name);
    }

    private function certificateMaterial(SunatSetting $settings): array
    {
        if ($settings->certificate_path) {
            $encrypted = Storage::disk('local')->get($settings->certificate_path);
            $p12 = Crypt::decryptString($encrypted);
            $parts = [];
            if (! openssl_pkcs12_read($p12, $parts, (string) $settings->certificate_password) || empty($parts['pkey']) || empty($parts['cert'])) {
                throw new \RuntimeException('No se pudo abrir el certificado guardado. Verifica su contraseña.');
            }

            return ['private_key' => $parts['pkey'], 'certificate' => $parts['cert']];
        }
        if ($settings->environment !== 'beta') {
            throw new \RuntimeException('Producción necesita un certificado digital P12/PFX.');
        }

        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        if (! $private) {
            throw new \RuntimeException('No se pudo crear la clave temporal para pruebas Beta.');
        }
        $csr = openssl_csr_new(['commonName' => $settings->legal_name, 'organizationName' => $settings->legal_name, 'organizationalUnitName' => $settings->ruc, 'countryName' => 'PE'], $private, ['digest_alg' => 'sha256']);
        $certificate = $csr ? openssl_csr_sign($csr, null, $private, 30, ['digest_alg' => 'sha256']) : false;
        $privatePem = $certificatePem = '';
        if (! $certificate || ! openssl_pkey_export($private, $privatePem) || ! openssl_x509_export($certificate, $certificatePem)) {
            throw new \RuntimeException('No se pudo generar el certificado temporal de pruebas Beta.');
        }

        return ['private_key' => $privatePem, 'certificate' => $certificatePem];
    }

    private function fileBase(string $ruc, string $typeCode, string $series, string $number): string
    {
        return strtoupper($ruc.'-'.$typeCode.'-'.$series.'-'.$number);
    }

    private function zipDocument(string $filename, string $xml): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sunat-');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('No se pudo crear el ZIP SUNAT.');
        }
        $zip->addFromString($filename.'.xml', $xml);
        $zip->close();
        $contents = file_get_contents($path);
        @unlink($path);
        if (! is_string($contents)) {
            throw new \RuntimeException('No se pudo leer el ZIP SUNAT.');
        }

        return $contents;
    }

    private function sendBill(SunatSetting $settings, string $fileBase, string $zip): string
    {
        $file = $fileBase.'.ZIP';
        $username = $settings->environment === 'beta' ? $settings->ruc.'MODDATOS' : $settings->ruc.$settings->sol_user;
        $password = $settings->environment === 'beta' ? 'MODDATOS' : $settings->sol_password;
        $url = $settings->environment === 'beta'
            ? 'https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService'
            : 'https://e-factura.sunat.gob.pe/ol-ti-itcpfegem/billService';
        $payload = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ser="http://service.sunat.gob.pe" xmlns:wsse="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd"><soapenv:Header><wsse:Security><wsse:UsernameToken><wsse:Username>'.htmlspecialchars($username, ENT_XML1).'</wsse:Username><wsse:Password>'.htmlspecialchars($password, ENT_XML1).'</wsse:Password></wsse:UsernameToken></wsse:Security></soapenv:Header><soapenv:Body><ser:sendBill><fileName>'.$file.'</fileName><contentFile>'.base64_encode($zip).'</contentFile></ser:sendBill></soapenv:Body></soapenv:Envelope>';
        $response = Http::timeout(40)->withHeaders(['SOAPAction' => 'urn:sendBill'])->withBody($payload, 'text/xml; charset=utf-8')->post($url);
        $body = $response->body();
        if (! $response->successful()) {
            $fault = $this->soapFault($body) ?: 'SUNAT respondió HTTP '.$response->status().'.';
            throw $this->soapFault($body) ? new SunatRejectedException($fault) : new \RuntimeException($fault);
        }
        $xml = new DOMDocument;
        if (! $xml->loadXML($body, LIBXML_NONET)) {
            throw new \RuntimeException('La respuesta de SUNAT no contiene XML SOAP válido.');
        }
        $xpath = new \DOMXPath($xml);
        $fault = $xpath->query('//*[local-name()="Fault"]/*[local-name()="faultstring"]')->item(0)?->textContent;
        if ($fault) {
            throw new SunatRejectedException($fault);
        }
        $node = $xpath->query('//*[local-name()="sendBillResponse"]/*[local-name()="applicationResponse"] | //*[local-name()="sendBillResponse"]/*[local-name()="document"]')->item(0);
        if (! $node) {
            throw new \RuntimeException('SUNAT no devolvió el archivo CDR.');
        }
        $decoded = base64_decode(trim($node->textContent), true);
        if (! is_string($decoded) || $decoded === '') {
            throw new \RuntimeException('El archivo CDR devuelto por SUNAT está vacío o no es base64 válido.');
        }

        return $decoded;
    }

    private function extractCdr(string $zipBytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cdr-');
        file_put_contents($path, $zipBytes);
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            @unlink($path);
            throw new \RuntimeException('SUNAT devolvió una respuesta que no es un ZIP CDR.');
        }
        $xml = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && str_ends_with(strtolower($name), '.xml')) {
                $xml = $zip->getFromIndex($i);
                break;
            }
        }
        $zip->close();
        @unlink($path);
        if (! is_string($xml) || $xml === '') {
            throw new \RuntimeException('El ZIP de respuesta no contiene un CDR XML.');
        }

        return $xml;
    }

    private function readCdrResult(string $cdr): array
    {
        $xml = new DOMDocument;
        if (! $xml->loadXML($cdr, LIBXML_NONET)) {
            throw new \RuntimeException('No se pudo interpretar el XML CDR.');
        }
        $xpath = new \DOMXPath($xml);
        $nodes = $xpath->query('//*[local-name()="DocumentResponse"]/*[local-name()="Response"]/*[local-name()="ResponseCode"]');
        $code = $nodes->item(0)?->textContent;
        $description = $xpath->query('//*[local-name()="DocumentResponse"]/*[local-name()="Response"]/*[local-name()="Description"]')->item(0)?->textContent;
        if (! is_string($code) || $code === '') {
            throw new \RuntimeException('El CDR no incluye un código de respuesta.');
        }

        return [$code, $description ?: ($code === '0' ? 'Aceptado por SUNAT.' : 'SUNAT rechazó el comprobante.')];
    }

    private function soapFault(string $body): ?string
    {
        $xml = new DOMDocument;
        if (! @$xml->loadXML($body, LIBXML_NONET)) {
            return null;
        }

        return (new \DOMXPath($xml))->query('//*[local-name()="Fault"]/*[local-name()="faultstring"]')->item(0)?->textContent;
    }

    private function taxScheme(DOMDocument $doc, DOMElement $category): void
    {
        $scheme = $category->appendChild($doc->createElementNS(self::CAC, 'cac:TaxScheme'));
        $schemeId = $this->el($doc, $scheme, self::CBC, 'cbc:ID', '1000');
        $schemeId->setAttribute('schemeID', 'UN/ECE 5153');
        $schemeId->setAttribute('schemeName', 'Tax Scheme Identifier');
        $schemeId->setAttribute('schemeAgencyName', 'United Nations Economic Commission for Europe');
        $this->el($doc, $scheme, self::CBC, 'cbc:Name', 'IGV');
        $this->el($doc, $scheme, self::CBC, 'cbc:TaxTypeCode', 'VAT');
    }

    private function money(DOMDocument $doc, DOMElement $parent, string $qualifiedName, int $cents): DOMElement
    {
        $namespace = str_starts_with($qualifiedName, 'cbc:') ? self::CBC : self::CAC;
        $node = $this->el($doc, $parent, $namespace, $qualifiedName, number_format($cents / 100, 2, '.', ''));
        $node->setAttribute('currencyID', 'PEN');

        return $node;
    }

    private function el(DOMDocument $doc, DOMElement $parent, string $namespace, string $qualifiedName, string $value): DOMElement
    {
        $node = $doc->createElementNS($namespace, $qualifiedName);
        $node->appendChild($doc->createTextNode($value));
        $parent->appendChild($node);

        return $node;
    }

    private function amountInWords(int $cents): string
    {
        $number = intdiv(max(0, $cents), 100);
        $centsPart = max(0, $cents) % 100;

        return $this->spanishInteger($number).' Y '.str_pad((string) $centsPart, 2, '0', STR_PAD_LEFT).'/100 SOLES';
    }

    private function spanishInteger(int $number): string
    {
        if ($number === 0) {
            return 'CERO';
        }
        $units = ['', 'UNO', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE'];
        $special = [10 => 'DIEZ', 11 => 'ONCE', 12 => 'DOCE', 13 => 'TRECE', 14 => 'CATORCE', 15 => 'QUINCE', 16 => 'DIECISEIS', 17 => 'DIECISIETE', 18 => 'DIECIOCHO', 19 => 'DIECINUEVE', 20 => 'VEINTE', 21 => 'VEINTIUNO', 22 => 'VEINTIDOS', 23 => 'VEINTITRES', 24 => 'VEINTICUATRO', 25 => 'VEINTICINCO', 26 => 'VEINTISEIS', 27 => 'VEINTISIETE', 28 => 'VEINTIOCHO', 29 => 'VEINTINUEVE'];
        $tens = [3 => 'TREINTA', 4 => 'CUARENTA', 5 => 'CINCUENTA', 6 => 'SESENTA', 7 => 'SETENTA', 8 => 'OCHENTA', 9 => 'NOVENTA'];
        $hundreds = [1 => 'CIENTO', 2 => 'DOSCIENTOS', 3 => 'TRESCIENTOS', 4 => 'CUATROCIENTOS', 5 => 'QUINIENTOS', 6 => 'SEISCIENTOS', 7 => 'SETECIENTOS', 8 => 'OCHOCIENTOS', 9 => 'NOVECIENTOS'];
        $parts = [];
        if ($number >= 1000000) {
            $millions = intdiv($number, 1000000);
            $parts[] = $millions === 1 ? 'UN MILLON' : $this->spanishInteger($millions).' MILLONES';
            $number %= 1000000;
        }
        if ($number >= 1000) {
            $thousands = intdiv($number, 1000);
            $parts[] = $thousands === 1 ? 'MIL' : $this->spanishInteger($thousands).' MIL';
            $number %= 1000;
        }
        if ($number === 100) {
            $parts[] = 'CIEN';
        } elseif ($number >= 100) {
            $parts[] = $hundreds[intdiv($number, 100)];
            $number %= 100;
        }
        if ($number >= 10 && $number <= 29) {
            $parts[] = $special[$number];
        } elseif ($number >= 30) {
            $parts[] = $tens[intdiv($number, 10)].($number % 10 ? ' Y '.$units[$number % 10] : '');
        } elseif ($number > 0) {
            $parts[] = $units[$number];
        }

        return implode(' ', $parts);
    }

    private function decimal(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
    }
}
