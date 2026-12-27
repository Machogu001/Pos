<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('mpesa_payments')
            ->whereNotNull('mpesa_receipt_number')
            ->groupBy('mpesa_receipt_number')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if ($duplicate) {
            throw new RuntimeException('Duplicate M-Pesa receipt numbers must be reconciled before enabling receipt protection.');
        }

        Schema::table('mpesa_payments', function (Blueprint $table) {
            $table->unique('mpesa_receipt_number', 'mpesa_receipt_number_unique');
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_payments', function (Blueprint $table) {
            $table->dropUnique('mpesa_receipt_number_unique');
        });
    }
};
