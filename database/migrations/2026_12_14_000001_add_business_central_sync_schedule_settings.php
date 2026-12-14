<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->boolean('business_central_sync_schedule_enabled')->default(true);
            $table->unsignedInteger('business_central_sync_interval_minutes')->default(1);
            $table->dateTime('business_central_sync_scheduled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn([
                'business_central_sync_schedule_enabled',
                'business_central_sync_interval_minutes',
                'business_central_sync_scheduled_at',
            ]);
        });
    }
};
