<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sunat_settings', fn (Blueprint $table) => $table->string('phone', 40)->nullable()->after('fiscal_address'));
    }

    public function down(): void
    {
        Schema::table('sunat_settings', fn (Blueprint $table) => $table->dropColumn('phone'));
    }
};
