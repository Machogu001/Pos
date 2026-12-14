<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->boolean('business_central_branch_payments_enabled')->default(false);
            $table->string('business_central_branch_payment_missing', 10)->default('global');
            $table->timestamp('business_central_branch_payments_activated_at')->nullable();
        });
        Schema::table('business_central_location_mappings', function (Blueprint $table) {
            $table->json('payment_methods')->nullable();
        });
        Schema::table('business_central_mappings', function (Blueprint $table) {
            $table->boolean('payment_review_required')->default(false);
        });
        Schema::create('bc_payment_plan_approvals', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('mapping_id');
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('admin_id');
            $table->string('signature', 64);
            $table->json('payment_methods');
            $table->text('reason');
            $table->timestamps();
            $table->index('mapping_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bc_payment_plan_approvals');
        Schema::table('business_central_mappings', function (Blueprint $table) {
            $table->dropColumn('payment_review_required');
        });
        Schema::table('business_central_location_mappings', function (Blueprint $table) {
            $table->dropColumn('payment_methods');
        });
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn([
                'business_central_branch_payments_enabled',
                'business_central_branch_payment_missing',
                'business_central_branch_payments_activated_at',
            ]);
        });
    }
};
