<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_documents', function (Blueprint $table) {
            $table->json('issuer_snapshot')->nullable();
            $table->json('customer_snapshot')->nullable();
            $table->json('payment_snapshot')->nullable();
            $table->unsignedBigInteger('tax_base_cents')->nullable();
            $table->unsignedBigInteger('igv_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_documents', function (Blueprint $table) {
            $table->dropColumn(['issuer_snapshot', 'customer_snapshot', 'payment_snapshot', 'tax_base_cents', 'igv_cents']);
        });
    }
};
