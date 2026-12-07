<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_pos_mpesa_settings', function (Blueprint $table) {
            $table->boolean('enabled')->default(false);
        });

        DB::table('business_pos_mpesa_settings')->update(['enabled' => true]);
    }

    public function down(): void
    {
        Schema::table('business_pos_mpesa_settings', function (Blueprint $table) {
            $table->dropColumn('enabled');
        });
    }
};
