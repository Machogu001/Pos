<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->json('business_central_change_methods')->nullable();
        });
        Schema::table('business_central_mappings', function (Blueprint $table) {
            $table->json('payment_plan')->nullable();
        });

        foreach (DB::table('admin_settings')->whereNotNull('business_central_mpesa_change_payment_method')->get(['id', 'business_central_mpesa_change_payment_method']) as $settings) {
            $code = trim($settings->business_central_mpesa_change_payment_method);
            if ($code === '') {
                continue;
            }
            $methods = ['cash', 'mpesa', 'card', 'cheque', 'bank_transfer', 'other', 'custom_pay_1', 'custom_pay_2', 'custom_pay_3', 'custom_pay_4', 'custom_pay_5', 'custom_pay_6', 'custom_pay_7'];
            $changeMethods = [];
            foreach ($methods as $method) {
                $changeMethods[$method] = ['enabled' => true, 'code' => $code];
            }
            DB::table('admin_settings')->where('id', $settings->id)->update([
                'business_central_change_methods' => json_encode($changeMethods, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('business_central_mappings', function (Blueprint $table) {
            $table->dropColumn('payment_plan');
        });
        Schema::table('admin_settings', function (Blueprint $table) {
            $table->dropColumn('business_central_change_methods');
        });
    }
};
