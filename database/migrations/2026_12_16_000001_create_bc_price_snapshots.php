<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_central_price_snapshots', function (Blueprint $table) {
            $table->bigInteger('business_id')->unsigned()->primary();
            $table->string('company_id', 100);
            $table->string('connection_key', 64);
            $table->string('price_model', 16);
            $table->longText('prices');
            $table->longText('customers');
            $table->longText('vat_configuration');
            $table->longText('promotion_configuration');
            $table->timestamp('synced_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_central_price_snapshots');
    }
};
