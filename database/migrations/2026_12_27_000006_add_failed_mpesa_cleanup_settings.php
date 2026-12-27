<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business', function (Blueprint $table) {
            $table->boolean('mpesa_failed_cleanup_enabled')->default(false);
            $table->unsignedInteger('mpesa_failed_cleanup_minutes')->default(1440);
        });
    }

    public function down(): void
    {
        Schema::table('business', function (Blueprint $table) {
            $table->dropColumn(['mpesa_failed_cleanup_enabled', 'mpesa_failed_cleanup_minutes']);
        });
    }
};
