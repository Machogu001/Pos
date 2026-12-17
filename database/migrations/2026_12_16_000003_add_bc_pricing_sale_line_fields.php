<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_sell_lines', function (Blueprint $table) {
            $table->decimal('bc_unit_multiplier', 22, 8)->nullable();
            $table->decimal('bc_bonus_quantity', 22, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transaction_sell_lines', function (Blueprint $table) {
            $table->dropColumn(['bc_unit_multiplier', 'bc_bonus_quantity']);
        });
    }
};
