<?php

namespace Tests\Feature;

use App\AdminSetting;
use App\Http\Controllers\Api\Mobile\MpesaController;
use App\Http\Controllers\Api\Mobile\SaleController;
use App\Services\BusinessCentralMobileCheckout;
use App\Services\MobilePricingService;
use App\User;
use App\Utils\CashRegisterUtil;
use App\Utils\ProductUtil;
use App\Utils\Util;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BusinessCentralMobileCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('admin_settings');
        Schema::create('admin_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('business_central_enabled')->default(false);
            $table->boolean('business_central_pricing_checkout_enabled')->default(false);
            $table->unsignedBigInteger('business_central_business_id')->nullable();
        });
        Schema::dropIfExists('business_locations');
        Schema::create('business_locations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('admin_settings');
        Schema::dropIfExists('business_locations');
        parent::tearDown();
    }

    public function test_policy_only_applies_to_the_configured_business_when_both_settings_are_enabled(): void
    {
        $policy = app(BusinessCentralMobileCheckout::class);
        $this->assertFalse($policy->requiresWebPos(1));

        $settings = new AdminSetting();
        $settings->business_central_enabled = true;
        $settings->business_central_pricing_checkout_enabled = true;
        $settings->business_central_business_id = 1;
        $this->assertTrue($policy->requiresWebPosForSettings($settings, 1));
        $this->assertFalse($policy->requiresWebPosForSettings($settings, 2));
        $settings->business_central_enabled = false;
        $this->assertFalse($policy->requiresWebPosForSettings($settings, 1));
        $settings->business_central_enabled = true;
        $settings->business_central_pricing_checkout_enabled = false;
        $this->assertFalse($policy->requiresWebPosForSettings($settings, 1));
    }

    public function test_native_stk_is_blocked_before_the_payment_provider_is_called(): void
    {
        DB::table('admin_settings')->insert([
            'business_central_enabled' => true,
            'business_central_pricing_checkout_enabled' => true,
            'business_central_business_id' => 1,
        ]);
        $provider = \Mockery::mock(\App\Http\Controllers\MpesaController::class);
        $provider->shouldNotReceive('initiatePayment');
        $this->app->instance(\App\Http\Controllers\MpesaController::class, $provider);

        $request = Request::create('/api/mobile/v1/mpesa/stk-push', 'POST', [
            'phone' => '254700000000', 'amount' => 100, 'location_id' => 1,
        ]);
        $request->setUserResolver(fn () => new class extends User {
            public function __construct()
            {
                parent::__construct();
                $this->business_id = 1;
            }

            public function permitted_locations($businessId = null)
            {
                return 'all';
            }
        });

        $response = app(MpesaController::class)->stkPush($request);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('web_pos_required', $response->getData(true)['code']);
    }

    public function test_standalone_stk_reaches_the_existing_payment_provider(): void
    {
        $provider = \Mockery::mock(\App\Http\Controllers\MpesaController::class);
        $provider->shouldReceive('initiatePayment')->once()
            ->with(\Mockery::on(function ($request) {
                return $request->input('phone') === '254700000000'
                    && (int) $request->input('amount') === 100
                    && (int) $request->input('location_id') === 1
                    && $request->input('payment_type') === 'sell'
                    && (int) $request->input('is_pos') === 1
                    && (int) $request->user()->business_id === 1;
            }))
            ->andReturn(response()->json(['transaction_status' => 'error', 'message' => 'Provider unavailable'], 422));
        $this->app->instance(\App\Http\Controllers\MpesaController::class, $provider);

        $request = Request::create('/api/mobile/v1/mpesa/stk-push', 'POST', [
            'phone' => '254700000000', 'amount' => 100, 'location_id' => 1,
        ]);
        $request->setLaravelSession(app('session')->driver());
        $request->setUserResolver(fn () => new class extends User {
            public function __construct()
            {
                parent::__construct();
                $this->business_id = 1;
            }

            public function permitted_locations($businessId = null)
            {
                return 'all';
            }
        });

        $response = app(MpesaController::class)->stkPush($request);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('mpesa_error', $response->getData(true)['code']);
        $this->assertSame('Provider unavailable', $response->getData(true)['message']);
    }

    public function test_stock_check_reports_current_checkout_policy(): void
    {
        DB::table('admin_settings')->insert([
            'business_central_enabled' => true,
            'business_central_pricing_checkout_enabled' => true,
            'business_central_business_id' => 1,
        ]);
        DB::table('business_locations')->insert(['id' => 1, 'business_id' => 1]);
        $controller = new class(
            \Mockery::mock(ProductUtil::class),
            \Mockery::mock(CashRegisterUtil::class),
            \Mockery::mock(Util::class),
            \Mockery::mock(MobilePricingService::class)
        ) extends SaleController {
            protected function checkStock(int $businessId, int $locationId, array $items)
            {
                return $this->success(['items' => [['variation_id' => 10, 'enable_stock' => false, 'stock' => null]]]);
            }
        };
        $request = Request::create('/api/mobile/v1/sales/validate-stock', 'POST', [
            'location_id' => 1, 'items' => [['variation_id' => 10, 'quantity' => 1]],
        ]);
        $request->setUserResolver(fn () => new class extends User {
            public function __construct()
            {
                parent::__construct();
                $this->business_id = 1;
            }

            public function can($abilities, $arguments = [])
            {
                return $abilities === 'sell.create';
            }

            public function permitted_locations($businessId = null)
            {
                return 'all';
            }
        });

        $response = $controller->validateStock($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['data']['native_sale_requires_web_pos']);
        $this->assertSame(10, $response->getData(true)['data']['items'][0]['variation_id']);

        DB::table('admin_settings')->delete();
        $response = $controller->validateStock($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['data']['native_sale_requires_web_pos']);
        $this->assertSame(10, $response->getData(true)['data']['items'][0]['variation_id']);
    }
}
