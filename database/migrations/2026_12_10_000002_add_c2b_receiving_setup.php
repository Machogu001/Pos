<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_locations', function (Blueprint $table) {
            $table->string('pos_c2b_paybill_number', 20)->nullable();
            $table->string('pos_c2b_till_number', 20)->nullable();
            $table->boolean('pos_c2b_paybill_shared')->default(false);
            $table->boolean('pos_c2b_registered_shared')->default(false);
        });
        Schema::table('mpesa_payments', function (Blueprint $table) {
            $table->boolean('c2b_shared')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_payments', function (Blueprint $table) {
            $table->dropColumn('c2b_shared');
        });
        Schema::table('business_locations', function (Blueprint $table) {
            $table->dropColumn(['pos_c2b_paybill_number', 'pos_c2b_till_number', 'pos_c2b_paybill_shared', 'pos_c2b_registered_shared']);
        });
    }
};
