<?php

namespace Tests\Feature;

use App\Models\CashSession;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\SunatSetting;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class SunatCreditNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_accepted_credit_note_voids_the_receipt_and_cancels_the_sale(): void
    {
        [$warehouse, $product, $session, $sale] = $this->paidReceiptSale();
        $liveBeta = getenv('LIONS_LIVE_BETA_TEST') === '1';
        if (! $liveBeta) {
            Http::fakeSequence()->push($this->acceptedSoap('03-B001-1'))->push($this->acceptedSoap('07-BC01-1'));
        }
        $receipt = $this->postJson("/api/v1/sales/{$sale['id']}/sunat-document", ['document_type' => 'receipt'])
            ->assertCreated()->assertJsonPath('data.status', 'accepted')->json('data');

        $response = $this->postJson("/api/v1/sales/{$sale['id']}/documents/{$receipt['id']}/credit-note", [
            'operation_key' => 'void-receipt', 'reason_code' => '01', 'reason' => 'El cliente desistió de la compra',
            'refund_method' => 'cash', 'cash_session_id' => $session['id'],
        ])->assertCreated()->assertJsonPath('data.status', 'accepted')->assertJsonPath('sale_cancelled', true);

        $note = $response->json('data');
        $this->assertSame('BC01', $note['series']);
        $this->assertSame(1180, $note['total_cents']);
        $this->assertSame('cancelled', Sale::query()->findOrFail($sale['id'])->status);
        $this->assertSame('2.000000', (string) StockBalance::query()->where('product_id', $product->id)->value('physical_quantity'));
        $this->assertSame(0, (int) CashSession::query()->findOrFail($session['id'])->expected_cents);
        $this->assertSame(2, $warehouse->branch->fresh()->next_receipt_credit_beta);

        $base = "/api/v1/sales/{$sale['id']}/documents/{$receipt['id']}/adjustments/{$note['id']}";
        $xml = $this->get("{$base}/files/xml")->assertOk()->getContent();
        $this->assertStringContainsString('<CreditNote', $xml);
        $this->assertStringContainsString('<cbc:ResponseCode listAgencyName="PE:SUNAT" listName="Tipo de nota de credito" listURI="urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo09">01</cbc:ResponseCode>', $xml);
        $this->assertStringContainsString('<cbc:ID>B001-1</cbc:ID>', $xml);
        $this->assertStringContainsString('CreditedQuantity', $xml);
        $this->get("{$base}/pdf")->assertOk()->assertSee('%PDF', false);

        $this->postJson("/api/v1/sales/{$sale['id']}/documents/{$receipt['id']}/credit-note", [
            'operation_key' => 'void-receipt-again', 'reason_code' => '01', 'reason' => 'Segundo intento duplicado',
        ])->assertUnprocessable();
    }

    public function test_rejected_credit_note_keeps_the_sale_and_retries_with_the_same_number(): void
    {
        [, , $session, $sale] = $this->paidReceiptSale();
        Http::fakeSequence()
            ->push($this->acceptedSoap('03-B001-1'))
            ->push('<Envelope><Body><Fault><faultstring>2116: El tipo de documento modificado no corresponde</faultstring></Fault></Body></Envelope>', 500)
            ->push($this->acceptedSoap('07-BC01-1'));
        $receipt = $this->postJson("/api/v1/sales/{$sale['id']}/sunat-document", ['document_type' => 'receipt'])->assertCreated()->json('data');
        $payload = ['reason_code' => '06', 'reason' => 'Devolución total del producto', 'refund_method' => 'cash', 'cash_session_id' => $session['id']];

        $first = $this->postJson("/api/v1/sales/{$sale['id']}/documents/{$receipt['id']}/credit-note", $payload + ['operation_key' => 'retry-1'])
            ->assertCreated()->assertJsonPath('data.status', 'rejected')->assertJsonPath('sale_cancelled', false)->json('data');
        $this->assertSame('completed', Sale::query()->findOrFail($sale['id'])->status);

        $second = $this->postJson("/api/v1/sales/{$sale['id']}/documents/{$receipt['id']}/credit-note", $payload + ['operation_key' => 'retry-2'])
            ->assertCreated()->assertJsonPath('data.status', 'accepted')->json('data');
        $this->assertSame($first['number'], $second['number']);
        $this->assertSame('cancelled', Sale::query()->findOrFail($sale['id'])->status);
    }

    public function test_cash_refund_without_open_cash_is_rejected_before_contacting_sunat(): void
    {
        [, , , $sale] = $this->paidReceiptSale();
        Http::fake(['*' => Http::response($this->acceptedSoap('03-B001-1'))]);
        $receipt = $this->postJson("/api/v1/sales/{$sale['id']}/sunat-document", ['document_type' => 'receipt'])->assertCreated()->json('data');

        $this->postJson("/api/v1/sales/{$sale['id']}/documents/{$receipt['id']}/credit-note", [
            'operation_key' => 'no-cash', 'reason_code' => '01', 'reason' => 'El cliente desistió de la compra', 'refund_method' => 'cash',
        ])->assertUnprocessable()->assertJsonValidationErrors('cash_session_id');
        Http::assertSentCount(1);
    }

    public function test_sale_with_fiscal_document_cannot_be_cancelled_until_it_is_credited(): void
    {
        Storage::fake('local');
        [, , $session, $sale] = $this->paidReceiptSale();
        SunatSetting::query()->whereKey(1)->update(['billing_mode' => 'manual']);
        $document = $this->postJson("/api/v1/sales/{$sale['id']}/external-document", [
            'document_type' => 'receipt', 'series' => 'B001', 'number' => '25', 'issue_date' => now()->toDateString(),
            'total_cents' => 1180, 'issued_via' => 'see_sol',
        ])->assertCreated()->json('data');
        $cancel = ['reason' => 'Cliente desistió', 'refund_method' => 'cash', 'cash_session_id' => $session['id']];

        $this->postJson("/api/v1/sales/{$sale['id']}/cancel", $cancel + ['operation_key' => 'cancel-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('sale');

        $this->postJson("/api/v1/sales/{$sale['id']}/documents/{$document['id']}/adjustments", [
            'adjustment_type' => 'credit_note', 'series' => 'BC01', 'number' => '3', 'issue_date' => now()->toDateString(),
            'total_cents' => 1180, 'reason' => 'Anulación de la operación', 'issued_via' => 'see_sol',
        ])->assertCreated();
        $this->postJson("/api/v1/sales/{$sale['id']}/cancel", $cancel + ['operation_key' => 'cancel-2'])->assertCreated();
    }

    /**
     * @return array{0: Warehouse, 1: Product, 2: array<string, mixed>, 3: array<string, mixed>}
     */
    private function paidReceiptSale(): array
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');
        $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $product = Product::query()->create(['sku' => 'CN-ITEM', 'name' => 'Artículo gravado', 'base_unit' => 'unidad', 'minimum_stock' => 0, 'is_active' => true]);
        $presentation = $product->presentations()->create(['name' => 'unidad', 'factor_to_base' => 1, 'price_cents' => 1180, 'is_base' => true, 'is_active' => true]);
        StockBalance::query()->create(['warehouse_location_id' => $warehouse->locations()->firstOrFail()->id, 'product_id' => $product->id, 'physical_quantity' => 2, 'reserved_quantity' => 0]);
        $session = $this->postJson('/api/v1/cash/sessions', ['warehouse_id' => $warehouse->id, 'opening_cents' => 0])->assertCreated()->json('data');
        $sale = $this->postJson('/api/v1/sales', [
            'operation_key' => 'cn-sale', 'cash_session_id' => $session['id'], 'requested_document_type' => 'receipt',
            'lines' => [['product_id' => $product->id, 'presentation_id' => $presentation->id, 'quantity' => '1']],
            'payments' => [['method' => 'cash', 'amount_cents' => 1180]],
        ])->assertCreated()->json('data');
        SunatSetting::query()->updateOrCreate(['id' => 1], [
            'ruc' => '20613435761', 'legal_name' => 'U. LIONS IMPORT E.I.R.L.', 'fiscal_address' => 'JR. PUNO 860',
            'ubigeo' => '150101', 'igv_rate' => 18, 'environment' => 'beta', 'billing_mode' => 'integrated', 'sending_enabled' => true,
        ]);

        return [$warehouse, $product, $session, $sale];
    }

    private function acceptedSoap(string $document): string
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'cdr-test-');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::OVERWRITE) === true);
        $zip->addFromString("R-20613435761-{$document}.xml", '<ApplicationResponse><DocumentResponse><Response><ResponseCode>0</ResponseCode><Description>Aceptado</Description></Response></DocumentResponse></ApplicationResponse>');
        $zip->close();
        $soap = '<Envelope><Body><sendBillResponse><applicationResponse>'.base64_encode(file_get_contents($zipPath)).'</applicationResponse></sendBillResponse></Body></Envelope>';
        unlink($zipPath);

        return $soap;
    }
}
