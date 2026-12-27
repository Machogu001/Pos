<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_c2b_parents', function (Blueprint $table) {
            $table->timestamp('manually_registered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_c2b_parents', function (Blueprint $table) {
            $table->dropColumn('manually_registered_at');
        });
    }
};
