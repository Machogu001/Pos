<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->boolean('business_central_price_snapshot_sync_enabled')->default(false);
            $table->boolean('business_central_price_sync_failed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn(['business_central_price_snapshot_sync_enabled', 'business_central_price_sync_failed']);
        });
    }
};
