<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business', function (Blueprint $table) {
            $table->unsignedInteger('pos_default_customer_id')->nullable();
            $table->boolean('pos_default_customer_configured')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('business', function (Blueprint $table) {
            $table->dropColumn(['pos_default_customer_id', 'pos_default_customer_configured']);
        });
    }
};
