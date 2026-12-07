<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->boolean('business_central_vat_enabled')->default(false);
            $table->string('business_central_vat_catalog_group', 20)->default('LOCAL');
            $table->json('business_central_vat_configuration')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn([
                'business_central_vat_enabled',
                'business_central_vat_catalog_group',
                'business_central_vat_configuration',
            ]);
        });
    }
};
