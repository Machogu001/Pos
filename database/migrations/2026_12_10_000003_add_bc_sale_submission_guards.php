<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('bc_posting_key', 41)->nullable()->unique('transactions_bc_posting_key_unique');
        });

        Schema::create('bc_posting_guard_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('installation_id', 32);
        });
        DB::table('bc_posting_guard_settings')->insert([
            'id' => 1,
            'installation_id' => str_replace('-', '', (string) Str::uuid()),
        ]);

        Schema::create('bc_sale_submission_guards', function (Blueprint $table) {
            $table->string('posting_key', 41)->primary();
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('user_id');
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->string('status', 20)->default('processing');
            $table->text('last_error')->nullable();
            $table->longText('recovery_snapshot')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bc_sale_submission_guards');
        Schema::dropIfExists('bc_posting_guard_settings');
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique('transactions_bc_posting_key_unique');
            $table->dropColumn('bc_posting_key');
        });
    }
};
