<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_c2b_parents', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id')->index();
            $table->string('name');
            $table->string('shortcode', 20)->unique();
            $table->text('consumer_key');
            $table->text('consumer_secret');
            $table->timestamp('registered_at')->nullable();
            $table->timestamps();
        });
        Schema::create('pos_c2b_parent_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->constrained('pos_c2b_parents');
            $table->unsignedInteger('location_id');
            $table->string('shortcode', 20);
            $table->unique(['parent_id', 'shortcode']);
            $table->timestamps();
        });
        Schema::create('pos_c2b_parent_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->constrained('pos_c2b_parents');
            $table->string('receipt', 20)->unique();
            $table->string('recipient', 20);
            $table->decimal('amount', 10, 2);
            $table->string('phone_number')->nullable();
            $table->string('payer_name')->nullable();
            $table->timestamp('paid_at');
            $table->string('status', 20)->default('held');
            $table->unsignedInteger('location_id')->nullable();
            $table->unsignedBigInteger('mpesa_payment_id')->nullable();
            $table->unsignedInteger('assigned_by')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_c2b_parent_confirmations');
        Schema::dropIfExists('pos_c2b_parent_mappings');
        Schema::dropIfExists('pos_c2b_parents');
    }
};
