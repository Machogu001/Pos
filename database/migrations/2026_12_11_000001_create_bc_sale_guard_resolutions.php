<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bc_sale_guard_resolutions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('posting_key', 41)->index();
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('admin_id');
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->text('reason');
            $table->longText('recovery_snapshot')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bc_sale_guard_resolutions');
    }
};
