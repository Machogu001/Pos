<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        // subscriptions.id is INT UNSIGNED when created by the Superadmin module,
        // BIGINT UNSIGNED otherwise — match it so the foreign key is compatible.
        // information_schema only exists on MySQL/MariaDB; other drivers keep bigint.
        $subscriptionsIdIsBigInt = true;
        if (Schema::hasTable('subscriptions')
            && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $col = DB::selectOne(
                "SELECT DATA_TYPE AS t FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscriptions' AND COLUMN_NAME = 'id'"
            );
            $subscriptionsIdIsBigInt = $col && strtolower($col->t) === 'bigint';
        }

        Schema::create('mpesa_payments', function (Blueprint $table) use ($subscriptionsIdIsBigInt) {
            $table->id();            
            $table->unsignedInteger('user_id')->nullable(); // match users.id
            if ($subscriptionsIdIsBigInt) {
                $table->unsignedBigInteger('subscription_id')->nullable(); // match subscriptions.id
            } else {
                $table->unsignedInteger('subscription_id')->nullable(); // match subscriptions.id
            }
            $table->string('payer_name')->nullable();
            $table->string('first_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('phone_number');
            $table->string('account_reference')->unique(); // unique reference to match STK
            $table->decimal('amount', 10, 2);
            $table->string('mpesa_receipt_number')->nullable();
            $table->string('merchant_request_id')->nullable();
            $table->string('checkout_request_id')->nullable();
            $table->string('result_code')->nullable(); // Safaricom STK result code
            $table->string('result_desc')->nullable(); // Safaricom STK result description
            $table->string('transaction_status')->default('PENDING'); // e.g. SUCCESS, FAILED
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id')
                ->references('id')->on('users')
                ->onDelete('set null');

            $table->foreign('subscription_id')
                ->references('id')->on('subscriptions')
                ->onDelete('set null');
        });
    }

    public function down()
    {
        Schema::dropIfExists('mpesa_payments');
    }
};
