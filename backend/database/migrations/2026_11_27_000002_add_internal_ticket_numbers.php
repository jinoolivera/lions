<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('ticket_series', 4)->nullable()->unique();
            $table->unsignedBigInteger('next_ticket_number')->default(1);
        });
        Schema::table('sales', function (Blueprint $table): void {
            $table->string('ticket_series', 4)->nullable();
            $table->unsignedBigInteger('ticket_number')->nullable();
            $table->unique(['ticket_series', 'ticket_number']);
        });

        foreach (DB::table('branches')->orderBy('id')->get() as $branch) {
            $series = $branch->code === 'LIONS_A' ? 'LA01' : ($branch->code === 'LIONS_B' ? 'LB01' : 'LI'.str_pad((string) $branch->id, 2, '0', STR_PAD_LEFT));
            DB::table('branches')->where('id', $branch->id)->update(['ticket_series' => $series]);
            $number = 1;
            foreach (DB::table('sales')->join('warehouses', 'warehouses.id', '=', 'sales.warehouse_id')
                ->where('warehouses.branch_id', $branch->id)->orderBy('sales.id')->pluck('sales.id') as $saleId) {
                DB::table('sales')->where('id', $saleId)->update(['ticket_series' => $series, 'ticket_number' => $number++]);
            }
            DB::table('branches')->where('id', $branch->id)->update(['next_ticket_number' => $number]);
        }
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropUnique(['ticket_series', 'ticket_number']);
            $table->dropColumn(['ticket_series', 'ticket_number']);
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropUnique(['ticket_series']);
            $table->dropColumn(['ticket_series', 'next_ticket_number']);
        });
    }
};
