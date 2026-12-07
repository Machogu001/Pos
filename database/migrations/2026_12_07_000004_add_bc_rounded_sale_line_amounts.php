<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_sell_lines', function (Blueprint $table) {
            $table->decimal('bc_line_net_amount', 22, 4)->nullable();
            $table->decimal('bc_line_vat_amount', 22, 4)->nullable();
            $table->decimal('bc_line_total', 22, 4)->nullable();
            $table->decimal('bc_line_discount_amount', 22, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transaction_sell_lines', function (Blueprint $table) {
            $table->dropColumn(['bc_line_net_amount', 'bc_line_vat_amount', 'bc_line_total', 'bc_line_discount_amount']);
        });
    }
};
