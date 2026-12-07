<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_locations', function (Blueprint $table) {
            $table->string('pos_mpesa_c2b_shortcode', 20)->nullable()->unique();
        });
        Schema::table('mpesa_payments', function (Blueprint $table) {
            $table->string('c2b_receipt_id', 20)->nullable()->unique();
            $table->index(['business_id', 'pos_location_id', 'transaction_status'], 'mpesa_branch_status_index');
        });
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->string('business_central_mpesa_change_payment_method', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn('business_central_mpesa_change_payment_method');
        });
        Schema::table('mpesa_payments', function (Blueprint $table) {
            $table->dropIndex('mpesa_branch_status_index');
            $table->dropUnique(['c2b_receipt_id']);
            $table->dropColumn('c2b_receipt_id');
        });
        Schema::table('business_locations', function (Blueprint $table) {
            $table->dropUnique(['pos_mpesa_c2b_shortcode']);
            $table->dropColumn('pos_mpesa_c2b_shortcode');
        });
    }
};
