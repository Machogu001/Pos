<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_pos_mpesa_settings', function (Blueprint $table) {
            $table->boolean('use_child_paybills')->default(false);
        });
        Schema::table('business_locations', function (Blueprint $table) {
            $table->string('pos_mpesa_child_paybill', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_locations', function (Blueprint $table) {
            $table->dropColumn('pos_mpesa_child_paybill');
        });
        Schema::table('business_pos_mpesa_settings', function (Blueprint $table) {
            $table->dropColumn('use_child_paybills');
        });
    }
};
