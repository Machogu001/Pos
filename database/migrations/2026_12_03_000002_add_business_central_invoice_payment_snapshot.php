<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('bc_invoice_amount', 22, 4)->nullable();
            $table->decimal('bc_invoice_remaining_amount', 22, 4)->nullable();
            $table->boolean('bc_invoice_open')->nullable();
            $table->timestamp('bc_invoice_payment_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn([
                'bc_invoice_amount', 'bc_invoice_remaining_amount',
                'bc_invoice_open', 'bc_invoice_payment_synced_at',
            ]);
        });
    }
};
