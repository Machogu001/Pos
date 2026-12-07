<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->boolean('business_central_item_barcodes_enabled')->default(false);
        });
        Schema::table('products', function (Blueprint $table) {
            $table->string('bc_barcode', 100)->nullable();
            $table->index(['business_id', 'bc_barcode']);
        });
    }

    public function down()
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'bc_barcode']);
            $table->dropColumn('bc_barcode');
        });
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn('business_central_item_barcodes_enabled');
        });
    }
};
