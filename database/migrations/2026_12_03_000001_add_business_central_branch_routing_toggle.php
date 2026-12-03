<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->boolean('business_central_branch_routing_enabled')
                ->default(false)
                ->after('business_central_item_tracking_enabled');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('bc_sale_location_code', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('bc_sale_location_code');
        });
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn('business_central_branch_routing_enabled');
        });
    }
};
