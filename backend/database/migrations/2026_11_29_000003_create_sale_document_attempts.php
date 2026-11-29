<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_document_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_document_id')->constrained()->cascadeOnDelete();
            $table->string('status', 40);
            $table->string('response_code', 20)->nullable();
            $table->text('message')->nullable();
            $table->string('xml_path')->nullable();
            $table->string('cdr_path')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_document_attempts');
    }
};
