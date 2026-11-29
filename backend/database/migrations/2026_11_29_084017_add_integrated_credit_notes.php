<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('invoice_credit_series', 4)->nullable()->unique();
            $table->string('receipt_credit_series', 4)->nullable()->unique();
            $table->unsignedInteger('next_invoice_credit_beta')->default(1);
            $table->unsignedInteger('next_receipt_credit_beta')->default(1);
            $table->unsignedInteger('next_invoice_credit_production')->default(1);
            $table->unsignedInteger('next_receipt_credit_production')->default(1);
        });

        foreach (DB::table('branches')->get(['id', 'invoice_series', 'receipt_series']) as $branch) {
            DB::table('branches')->where('id', $branch->id)->update([
                'invoice_credit_series' => 'FC'.substr((string) $branch->invoice_series, -2),
                'receipt_credit_series' => 'BC'.substr((string) $branch->receipt_series, -2),
            ]);
        }

        Schema::table('sale_document_adjustments', function (Blueprint $table): void {
            $table->string('environment', 20)->default('external');
            $table->string('reason_code', 2)->nullable();
            $table->string('xml_path')->nullable();
            $table->string('cdr_path')->nullable();
            $table->string('sunat_response_code', 10)->nullable();
            $table->text('sunat_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->json('issuer_snapshot')->nullable();
            $table->json('customer_snapshot')->nullable();
            $table->unsignedBigInteger('tax_base_cents')->nullable();
            $table->unsignedBigInteger('igv_cents')->nullable();
            $table->foreignId('sale_return_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('sale_document_adjustments', function (Blueprint $table): void {
            $table->dropUnique(['series', 'number']);
            $table->unique(['series', 'number', 'environment']);
        });
    }

    public function down(): void
    {
        Schema::table('sale_document_adjustments', function (Blueprint $table): void {
            $table->dropUnique(['series', 'number', 'environment']);
            $table->unique(['series', 'number']);
        });
        Schema::table('sale_document_adjustments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sale_return_id');
            $table->dropColumn(['environment', 'reason_code', 'xml_path', 'cdr_path', 'sunat_response_code', 'sunat_message', 'sent_at', 'issuer_snapshot', 'customer_snapshot', 'tax_base_cents', 'igv_cents']);
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropUnique(['invoice_credit_series']);
            $table->dropUnique(['receipt_credit_series']);
            $table->dropColumn(['invoice_credit_series', 'receipt_credit_series', 'next_invoice_credit_beta', 'next_receipt_credit_beta', 'next_invoice_credit_production', 'next_receipt_credit_production']);
        });
    }
};
