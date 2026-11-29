<?php

namespace Tests\Feature;

use App\Models\SunatSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SunatCertificateUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_upload_a_valid_pkcs12_even_when_fileinfo_does_not_recognize_its_mime_type(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'U. LIONS IMPORT E.I.R.L.'], $key);
        $certificate = openssl_csr_sign($csr, null, $key, 1);
        $this->assertTrue(openssl_pkcs12_export($certificate, $p12, $key, 'test-private-password'));

        $this->post('/api/v1/sunat/settings', [
            ...$this->settings(),
            'certificate' => UploadedFile::fake()->createWithContent('certificado.p12', $p12),
            'certificate_password' => 'test-private-password',
        ])->assertOk()->assertJsonPath('data.has_certificate', true)
            ->assertJsonPath('data.certificate_name', 'certificado.p12');

        $settings = SunatSetting::query()->findOrFail(1);
        Storage::disk('local')->assertExists($settings->certificate_path);
        $this->assertSame('test-private-password', $settings->certificate_password);
    }

    public function test_invalid_pkcs12_is_rejected_after_file_validation(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');

        $this->post('/api/v1/sunat/settings', [
            ...$this->settings(),
            'certificate' => UploadedFile::fake()->createWithContent('certificado.p12', 'invalid-content'),
            'certificate_password' => 'test-private-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('certificate')
            ->assertJsonMissing(['validation.mimes']);

        $this->assertDatabaseMissing('sunat_settings', ['id' => 1]);
    }

    public function test_production_integrated_emission_requires_real_credentials(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');
        $this->postJson('/api/v1/sunat/settings', [
            ...$this->settings(), 'environment' => 'production', 'billing_mode' => 'integrated',
            'sending_enabled' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('sending_enabled');
    }

    public function test_production_can_be_enabled_without_creating_test_sales_in_the_live_database(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');
        $this->postJson('/api/v1/sunat/settings', [
            ...$this->settings(), 'environment' => 'production', 'billing_mode' => 'integrated',
            'sol_user' => 'SECONDARY', 'sol_password' => 'sample-password', 'sending_enabled' => false,
        ])->assertOk();
        $setting = SunatSetting::query()->findOrFail(1);
        $setting->certificate_path = 'sunat/certificates/existing.enc';
        $setting->save();

        $this->postJson('/api/v1/sunat/settings', [
            ...$this->settings(), 'environment' => 'production', 'billing_mode' => 'integrated',
            'sol_user' => 'SECONDARY', 'sending_enabled' => true,
        ])->assertOk()->assertJsonPath('data.sending_enabled', true);
    }

    private function settings(): array
    {
        return [
            'ruc' => '20613435761',
            'legal_name' => 'U. LIONS IMPORT E.I.R.L.',
            'fiscal_address' => 'JR. PUNO NRO. 860 INT. 109',
            'ubigeo' => '150101',
            'environment' => 'beta',
            'billing_mode' => 'manual',
            'igv_rate' => '18.00',
            'sending_enabled' => '0',
        ];
    }
}
