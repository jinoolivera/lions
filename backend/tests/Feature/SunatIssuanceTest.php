<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Customer;
use App\Models\StockBalance;
use App\Models\SunatSetting;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class SunatIssuanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_explicit_sunat_rejection_can_be_resubmitted_with_the_same_number(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');
        $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $product = Product::query()->create(['sku' => 'BETA-RETRY', 'name' => 'Artículo de prueba', 'base_unit' => 'unidad', 'minimum_stock' => 0, 'is_active' => true]);
        $presentation = $product->presentations()->create(['name' => 'unidad', 'factor_to_base' => 1, 'price_cents' => 1180, 'is_base' => true, 'is_active' => true]);
        StockBalance::query()->create(['warehouse_location_id' => $warehouse->locations()->firstOrFail()->id, 'product_id' => $product->id, 'physical_quantity' => 1, 'reserved_quantity' => 0]);
        $session = $this->postJson('/api/v1/cash/sessions', ['warehouse_id' => $warehouse->id, 'opening_cents' => 0])->assertCreated()->json('data');
        $sale = $this->postJson('/api/v1/sales', [
            'operation_key' => 'retry-sale', 'cash_session_id' => $session['id'], 'requested_document_type' => 'receipt',
            'lines' => [['product_id' => $product->id, 'presentation_id' => $presentation->id, 'quantity' => '1']],
            'payments' => [['method' => 'cash', 'amount_cents' => 1180]],
        ])->assertCreated()->json('data');
        SunatSetting::query()->updateOrCreate(['id' => 1], [
            'ruc' => '20613435761', 'legal_name' => 'U. LIONS IMPORT E.I.R.L.', 'fiscal_address' => 'JR. PUNO 860',
            'ubigeo' => '150101', 'igv_rate' => 18, 'environment' => 'beta', 'billing_mode' => 'integrated', 'sending_enabled' => true,
        ]);
        $zipPath = tempnam(sys_get_temp_dir(), 'cdr-test-');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::OVERWRITE) === true);
        $zip->addFromString('R-20613435761-03-B001-1.xml', '<ApplicationResponse><DocumentResponse><Response><ResponseCode>0</ResponseCode><Description>Boleta aceptada</Description></Response></DocumentResponse></ApplicationResponse>');
        $zip->close();
        $accepted = '<Envelope><Body><sendBillResponse><applicationResponse>'.base64_encode(file_get_contents($zipPath)).'</applicationResponse></sendBillResponse></Body></Envelope>';
        unlink($zipPath);
        Http::fakeSequence()->push('<Envelope><Body><Fault><faultstring>XML rechazado: 3205</faultstring></Fault></Body></Envelope>', 500)->push($accepted, 200);
        $first = $this->postJson('/api/v1/sales/'.$sale['id'].'/sunat-document', ['document_type' => 'receipt'])
            ->assertCreated()->assertJsonPath('data.status', 'rejected')->json('data');
        $second = $this->postJson('/api/v1/sales/'.$sale['id'].'/sunat-document', ['document_type' => 'receipt'])
            ->assertCreated()->assertJsonPath('data.status', 'accepted')->json('data');
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame($first['number'], $second['number']);
        $this->assertSame(1, \App\Models\SaleDocument::query()->findOrFail($second['id'])->attempts()->count());
        $this->assertSame(2, $warehouse->branch->fresh()->next_receipt_beta);
        Http::assertSentCount(2);
    }

    public function test_beta_invoice_with_credit_and_discount_contains_payment_and_tax_details(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');
        $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $product = Product::query()->create(['sku' => 'BETA-INVOICE', 'name' => 'Artículo con descuento', 'base_unit' => 'unidad', 'minimum_stock' => 0, 'is_active' => true]);
        $presentation = $product->presentations()->create(['name' => 'unidad', 'factor_to_base' => 1, 'price_cents' => 1298, 'is_base' => true, 'is_active' => true]);
        StockBalance::query()->create(['warehouse_location_id' => $warehouse->locations()->firstOrFail()->id, 'product_id' => $product->id, 'physical_quantity' => 2, 'reserved_quantity' => 0]);
        $customer = Customer::query()->create(['name' => 'Comprador de prueba', 'tax_id_type' => 'ruc', 'tax_id' => '20100070970', 'credit_limit_cents' => 100000, 'is_active' => true]);
        $session = $this->postJson('/api/v1/cash/sessions', ['warehouse_id' => $warehouse->id, 'opening_cents' => 0])->assertCreated()->json('data');
        $sale = $this->postJson('/api/v1/sales', [
            'operation_key' => 'beta-invoice-credit', 'cash_session_id' => $session['id'], 'customer_id' => $customer->id,
            'requested_document_type' => 'invoice', 'due_date' => now()->addDays(7)->toDateString(),
            'lines' => [['product_id' => $product->id, 'presentation_id' => $presentation->id, 'quantity' => '1', 'discount_cents' => 118]],
            'payments' => [['method' => 'cash', 'amount_cents' => 500]],
        ])->assertCreated()->json('data');
        SunatSetting::query()->updateOrCreate(['id' => 1], [
            'ruc' => '20613435761', 'legal_name' => 'U. LIONS IMPORT E.I.R.L.', 'fiscal_address' => 'JR. PUNO 860',
            'ubigeo' => '150101', 'igv_rate' => 18, 'environment' => 'beta', 'billing_mode' => 'integrated', 'sending_enabled' => true,
        ]);
        $liveBeta = getenv('LIONS_LIVE_BETA_TEST') === '1';
        if (! $liveBeta) {
            $zipPath = tempnam(sys_get_temp_dir(), 'cdr-test-');
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($zipPath, ZipArchive::OVERWRITE) === true);
            $zip->addFromString('R-20613435761-01-F001-1.xml', '<ApplicationResponse><DocumentResponse><Response><ResponseCode>0</ResponseCode><Description>Factura aceptada</Description></Response></DocumentResponse></ApplicationResponse>');
            $zip->close();
            $soap = '<Envelope><Body><sendBillResponse><applicationResponse>'.base64_encode(file_get_contents($zipPath)).'</applicationResponse></sendBillResponse></Body></Envelope>';
            unlink($zipPath);
            Http::fake(['*' => Http::response($soap)]);
        }
        $response = $this->postJson('/api/v1/sales/'.$sale['id'].'/sunat-document', ['document_type' => 'invoice']);
        $document = $response->assertCreated()->assertJsonPath('data.status', 'accepted')->json('data');
        $this->assertSame(1000, $document['tax_base_cents']);
        $this->assertSame(180, $document['igv_cents']);
        $this->assertSame(680, $document['payment_snapshot']['pending_cents']);
        $xml = $this->getJson('/api/v1/sales/documents/'.$document['id'].'/xml')->assertOk()->getContent();
        $this->assertStringContainsString('Cuota001', $xml);
        $this->assertStringContainsString('AllowanceChargeReasonCode', $xml);
    }

    public function test_beta_receipt_is_accepted_once_with_tax_snapshot_and_pdf(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');
        $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $product = Product::query()->create(['sku' => 'BETA-CPE', 'name' => 'Artículo gravado', 'base_unit' => 'unidad', 'minimum_stock' => 0, 'is_active' => true]);
        $presentation = $product->presentations()->create(['name' => 'unidad', 'factor_to_base' => 1, 'price_cents' => 1180, 'is_base' => true, 'is_active' => true]);
        StockBalance::query()->create(['warehouse_location_id' => $warehouse->locations()->firstOrFail()->id, 'product_id' => $product->id, 'physical_quantity' => 2, 'reserved_quantity' => 0]);
        $session = $this->postJson('/api/v1/cash/sessions', ['warehouse_id' => $warehouse->id, 'opening_cents' => 0])->assertCreated()->json('data');
        $sale = $this->postJson('/api/v1/sales', [
            'operation_key' => 'beta-receipt', 'cash_session_id' => $session['id'],
            'requested_document_type' => 'receipt',
            'lines' => [['product_id' => $product->id, 'presentation_id' => $presentation->id, 'quantity' => '1']],
            'payments' => [['method' => 'cash', 'amount_cents' => 1180]],
        ])->assertCreated()->json('data');
        SunatSetting::query()->updateOrCreate(['id' => 1], [
            'ruc' => '20613435761', 'legal_name' => 'U. LIONS IMPORT E.I.R.L.',
            'fiscal_address' => 'JR. PUNO 860', 'ubigeo' => '150101', 'igv_rate' => 18,
            'environment' => 'beta', 'billing_mode' => 'integrated', 'sending_enabled' => true,
        ]);
        $zipPath = tempnam(sys_get_temp_dir(), 'cdr-test-');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::OVERWRITE) === true);
        $zip->addFromString('R-20613435761-03-B001-1.xml', '<ApplicationResponse><DocumentResponse><Response><ResponseCode>0</ResponseCode><Description>La boleta ha sido aceptada</Description></Response></DocumentResponse></ApplicationResponse>');
        $zip->close();
        $soap = '<Envelope><Body><sendBillResponse><applicationResponse>'.base64_encode(file_get_contents($zipPath)).'</applicationResponse></sendBillResponse></Body></Envelope>';
        unlink($zipPath);
        $liveBeta = getenv('LIONS_LIVE_BETA_TEST') === '1';
        if (! $liveBeta) {
            Http::fake(['*' => Http::response($soap)]);
        }

        $response = $this->postJson('/api/v1/sales/'.$sale['id'].'/sunat-document', ['document_type' => 'receipt']);
        $document = $response->assertCreated()->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.has_pdf', true)->json('data');
        $this->assertSame(1000, $document['tax_base_cents']);
        $this->assertSame(180, $document['igv_cents']);
        $this->getJson('/api/v1/sales/'.$sale['id'].'/documents/'.$document['id'].'/pdf')->assertOk()->assertSee('%PDF', false);
        $this->postJson('/api/v1/sales/'.$sale['id'].'/sunat-document', ['document_type' => 'receipt'])->assertUnprocessable();
        if (! $liveBeta) {
            Http::assertSentCount(1);
        }
    }
}
