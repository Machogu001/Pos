<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_pos_mpesa_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id')->unique();
            $table->text('consumer_key');
            $table->text('consumer_secret');
            $table->string('shortcode', 20);
            $table->string('shortcode_type', 20);
            $table->text('passkey');
            $table->string('callback_url');
            $table->timestamps();
        });
        Schema::table('business_locations', function (Blueprint $table) {
            $table->string('pos_mpesa_store_number', 20)->nullable();
        });
        Schema::table('mpesa_payments', function (Blueprint $table) {
            $table->unsignedInteger('pos_location_id')->nullable();
            $table->text('pos_credentials')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_payments', function (Blueprint $table) {
            $table->dropColumn(['pos_location_id', 'pos_credentials']);
        });
        Schema::table('business_locations', function (Blueprint $table) {
            $table->dropColumn('pos_mpesa_store_number');
        });
        Schema::dropIfExists('business_pos_mpesa_settings');
    }
};
