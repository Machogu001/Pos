<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->boolean('business_central_pos_balance_sync_enabled')->default(false);
        });

        if (config('services.business_central_pos_balance_sync', false)) {
            DB::table('admin_settings')->update(['business_central_pos_balance_sync_enabled' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn('business_central_pos_balance_sync_enabled');
        });
    }
};
