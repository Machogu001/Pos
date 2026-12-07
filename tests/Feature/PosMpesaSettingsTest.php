<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessPosMpesaSetting;
use App\Http\Controllers\MpesaController;
use App\MpesaPayment;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PosMpesaSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $user = User::factory()->create();
        $currency = DB::table('currencies')->insertGetId([
            'country' => 'Kenya', 'currency' => 'Shilling', 'code' => 'KES', 'symbol' => 'KSh',
            'thousand_separator' => ',', 'decimal_separator' => '.',
        ]);
        $business = Business::create([
            'name' => 'Test', 'currency_id' => $currency, 'owner_id' => $user->id,
            'tax_number_1' => 'P000000000A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
        $user->update(['business_id' => $business->id]);
        $layout = \App\InvoiceLayout::create(['name' => 'Default', 'business_id' => $business->id]);
        $scheme = \App\InvoiceScheme::create([
            'business_id' => $business->id, 'name' => 'Default', 'scheme_type' => 'blank',
            'start_number' => 1, 'invoice_count' => 0, 'total_digits' => 4, 'is_default' => true,
        ]);
        $location = [
            'business_id' => $business->id, 'country' => 'Kenya', 'state' => 'Nairobi',
            'city' => 'Nairobi', 'zip_code' => '00100', 'invoice_scheme_id' => $scheme->id,
            'invoice_layout_id' => $layout->id, 'is_active' => true,
        ];
        $first = DB::table('business_locations')->insertGetId($location + ['name' => 'First']);
        $second = DB::table('business_locations')->insertGetId($location + ['name' => 'Second']);
        return [$business, $user, $first, $second];
    }

    public function test_c2b_callbacks_require_signed_urls_and_store_branch_receipts_once(): void
    {
        [$business, , $first, $second] = $this->fixture();
        DB::table('business_locations')->where('id', $first)->update(['pos_mpesa_c2b_shortcode' => '5426425']);
        $data = [
            'TransID' => 'C2BTEST001', 'TransAmount' => '150.00', 'BusinessShortCode' => '5426425',
            'TransTime' => '20261207065000', 'MSISDN' => '254712345678', 'FirstName' => 'Customer',
        ];
        $url = \Illuminate\Support\Facades\URL::signedRoute('pos.mpesa.c2b.confirmation', ['location' => $first]);
        $this->postJson(route('pos.mpesa.c2b.confirmation', $first), $data)->assertForbidden();
        $validation = \Illuminate\Support\Facades\URL::signedRoute('pos.mpesa.c2b.validation', ['location' => $first]);
        $this->postJson($validation, $data)->assertOk()->assertJson(['ResultCode' => 0]);
        $this->assertDatabaseMissing('mpesa_payments', ['mpesa_receipt_number' => 'C2BTEST001']);
        $this->postJson($url, $data)->assertOk()->assertJson(['ResultCode' => 0]);
        $this->postJson($url, $data)->assertOk();
        $this->assertSame(1, MpesaPayment::where('mpesa_receipt_number', 'C2BTEST001')->count());
        $this->assertDatabaseHas('mpesa_payments', [
            'business_id' => $business->id, 'pos_location_id' => $first,
            'c2b_receipt_id' => 'C2BTEST001', 'transaction_status' => 'paid', 'amount' => 150,
        ]);
        $data['TransAmount'] = '151.00';
        $this->postJson($url, $data)->assertUnprocessable();
        $wrongBranch = \Illuminate\Support\Facades\URL::signedRoute('pos.mpesa.c2b.confirmation', ['location' => $second]);
        $this->postJson($wrongBranch, $data)->assertUnprocessable();
        $this->assertSame(1, MpesaPayment::whereNotNull('c2b_receipt_id')->count());
    }

    public function test_cashier_only_finds_unused_direct_receipts_for_an_authorized_branch(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        [, , $foreign] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('sell.create'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Route::middleware('web')->get('/test-c2b-receipts', [\App\Http\Controllers\PosMpesaC2bController::class, 'receipts']);
        $this->actingAs($user);
        foreach ([
            ['id' => 'AVAILABLE1', 'location' => $first, 'type' => 'sell', 'used' => null],
            ['id' => 'USED000001', 'location' => $first, 'type' => 'sell', 'used' => 999],
            ['id' => 'SUB0000001', 'location' => $first, 'type' => 'subscription', 'used' => null],
            ['id' => 'OTHER00001', 'location' => $second, 'type' => 'sell', 'used' => null],
        ] as $item) {
            MpesaPayment::create([
                'business_id' => $business->id, 'pos_location_id' => $item['location'],
                'phone_number' => '254712345678', 'amount' => 15,
                'account_reference' => $item['id'], 'c2b_receipt_id' => $item['id'],
                'mpesa_receipt_number' => $item['id'], 'payment_type' => $item['type'],
                'transaction_status' => 'paid', 'consumed_by_transaction_id' => $item['used'],
            ]);
        }
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$first)
            ->assertOk()->assertJsonCount(1, 'receipts')->assertJsonPath('receipts.0.mpesa_receipt_number', 'AVAILABLE1');
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$second)->assertForbidden();
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$foreign)->assertForbidden();
        $this->getJson('http://localhost/test-c2b-receipts?location_id='.$first.'&search=notfound')
            ->assertOk()->assertJsonCount(0, 'receipts');
    }

    public function test_c2b_registration_uses_saved_branch_number_and_authenticated_callback_urls(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        DB::table('business_locations')->where('id', $first)->update(['pos_mpesa_store_number' => '5426425']);
        config(['mpesa.consumer_key' => 'c2b-key', 'mpesa.consumer_secret' => 'c2b-secret']);
        \Illuminate\Support\Facades\URL::forceScheme('https');
        Route::middleware('web')->post('/test-c2b-register/{location}', [\App\Http\Controllers\PosMpesaC2bController::class, 'register']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response(['ResponseCode' => '0']),
        ]);
        $this->actingAs($user)->postJson('https://localhost/test-c2b-register/'.$first)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/registerurl')
            && $request['ShortCode'] === '5426425'
            && str_starts_with($request['ConfirmationURL'], 'https://')
            && str_contains($request['ConfirmationURL'], 'signature=')
            && str_contains($request['ValidationURL'], '/validation'));
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_c2b_shortcode' => '5426425']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-token']),
            'https://api.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response(['errorMessage' => 'C2B not enabled'], 403),
        ]);
        $this->postJson('https://localhost/test-c2b-register/'.$first)
            ->assertUnprocessable()->assertJsonValidationErrors('c2b');
        \Illuminate\Support\Facades\URL::forceScheme(null);
    }

    public function test_credentials_and_branch_mappings_are_private_validated_and_business_scoped(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        [$otherBusiness, , $foreign] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        Route::middleware('web')->post('/test-pos-mpesa-settings', [\App\Http\Controllers\PosMpesaSettingsController::class, 'update']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $this->post('http://localhost/test-pos-mpesa-settings', [
            'consumer_key' => 'partial-key', 'shortcode_type' => 'till',
        ])->assertSessionHasErrors(['consumer_secret', 'shortcode', 'passkey', 'callback_url'], null, 'posMpesa');
        $this->assertNull(session('_old_input.consumer_key'));
        $this->assertDatabaseMissing('business_pos_mpesa_settings', ['business_id' => $business->id]);
        $data = [
            'enabled' => 1,
            'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret', 'shortcode' => '174379',
            'shortcode_type' => 'till', 'passkey' => 'pos-passkey', 'callback_url' => 'https://pos.test/mpesa/callback',
            'store_numbers' => [$first => '5426425', $second => '5426426'],
        ];
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHas('status.success', 1);
        $settings = BusinessPosMpesaSetting::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('pos-secret', $settings->consumer_secret);
        $raw = DB::table('business_pos_mpesa_settings')->where('business_id', $business->id)->first();
        $this->assertStringNotContainsString('pos-secret', $raw->consumer_secret);
        $this->assertStringNotContainsString('pos-passkey', $raw->passkey);
        $this->assertArrayNotHasKey('consumer_secret', $settings->toArray());
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_store_number' => '5426425']);
        $modal = view('business.partials.pos_mpesa_settings_modal', [
            'pos_mpesa_settings' => $settings,
            'pos_mpesa_locations' => \App\BusinessLocation::where('business_id', $business->id)->get(),
        ])->render();
        $this->assertStringContainsString('5426425', $modal);
        $this->assertStringNotContainsString('pos-secret', $modal);
        $this->assertStringNotContainsString('pos-passkey', $modal);
        $data['store_numbers'] = [$first => 'not-a-number'];
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHasErrors('store_numbers.'.$first, null, 'posMpesa');

        $data['store_numbers'] = [$foreign => '111111'];
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHasErrors('store_numbers', null, 'posMpesa');
        $this->assertDatabaseHas('business_locations', ['id' => $foreign, 'pos_mpesa_store_number' => null]);
        $this->assertDatabaseMissing('business_pos_mpesa_settings', ['business_id' => $otherBusiness->id]);
        $data['store_numbers'] = [$first => '5426427'];
        unset($data['consumer_key'], $data['consumer_secret'], $data['passkey']);
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHas('status.success', 1);
        $this->assertSame('pos-secret', $settings->fresh()->consumer_secret);
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_store_number' => '5426427']);

        $data['clear_credentials'] = 1;
        $this->post('http://localhost/test-pos-mpesa-settings', $data)->assertSessionHas('status.success', 1);
        $this->assertDatabaseMissing('business_pos_mpesa_settings', ['business_id' => $business->id]);
        $user->revokePermissionTo('business_settings.access');
        $this->actingAs($user->fresh())->post('http://localhost/test-pos-mpesa-settings', $data)->assertForbidden();
    }

    public function test_till_prompts_use_branch_store_and_status_uses_original_credentials(): void
    {
        [$business, $user, $first, $second] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$second));
        DB::table('business_locations')->where('id', $first)->update(['pos_mpesa_store_number' => '5426425']);
        $setting = BusinessPosMpesaSetting::create([
            'business_id' => $business->id, 'enabled' => true, 'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'shortcode_type' => 'till', 'passkey' => 'pos-passkey',
            'callback_url' => 'https://pos.test/mpesa/callback',
        ]);
        config(['mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999', 'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => 'https://env.test/callback']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant', 'CheckoutRequestID' => 'checkout'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-2', 'CheckoutRequestID' => 'checkout-2'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-3', 'CheckoutRequestID' => 'checkout-mobile']),
            'https://api.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(['ResultCode' => '4999', 'ResultDesc' => 'Pending']),
        ]);
        Route::middleware('web')->post('/test-pos-mpesa-push', [MpesaController::class, 'initiatePayment']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $input = ['payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 100, 'location_id' => $second];
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertStatus(422)->assertJson(['message' => __('payment.pos_mpesa_store_required')]);
        Http::assertNothingSent();
        $input['location_id'] = 999999;
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertStatus(422)->assertJson(['message' => __('payment.pos_mpesa_location_required')]);
        Http::assertNothingSent();
        $setting->update(['passkey' => '']);
        $input['location_id'] = $first;
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertStatus(503)
            ->assertJson(['message' => __('payment.pos_mpesa_incomplete')]);
        Http::assertNothingSent();
        $setting->update(['passkey' => 'pos-passkey']);
        $input['location_id'] = $first;
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertOk()->assertJson(['checkout_request_id' => 'checkout']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '174379' && $request['PartyB'] === '5426425' &&
            $request['TransactionType'] === 'CustomerBuyGoodsOnline' && $request['CallBackURL'] === 'https://pos.test/mpesa/callback');
        $payment = MpesaPayment::where('checkout_request_id', 'checkout')->firstOrFail();
        $this->assertSame($first, (int) $payment->pos_location_id);
        $this->assertArrayNotHasKey('pos_credentials', $payment->toArray());
        $this->assertStringNotContainsString('pos-secret', DB::table('mpesa_payments')->where('id', $payment->id)->value('pos_credentials'));
        DB::table('business_locations')->where('id', $second)->update(['pos_mpesa_store_number' => '5426426']);
        $user->revokePermissionTo('location.'.$second);
        $this->actingAs($user->fresh())->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $input['location_id'] = $second;
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertStatus(422)
            ->assertJson(['message' => __('payment.pos_mpesa_location_required')]);
        $user->givePermissionTo('location.'.$second);
        $this->actingAs($user->fresh())->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $this->postJson('http://localhost/test-pos-mpesa-push', $input)->assertOk()->assertJson(['checkout_request_id' => 'checkout-2']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '174379' && $request['PartyB'] === '5426426');
        Route::middleware('web')->post('/test-mobile-mpesa-push', [\App\Http\Controllers\Api\Mobile\MpesaController::class, 'stkPush']);
        $this->postJson('http://localhost/test-mobile-mpesa-push', $input)
            ->assertOk()->assertJsonPath('data.checkout_request_id', 'checkout-mobile');
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-mobile', 'pos_location_id' => $second]);

        $setting->update(['consumer_key' => 'new-key', 'consumer_secret' => 'new-secret', 'shortcode' => '888888']);
        $result = app(MpesaController::class)->queryMpesaPaymentStatus('checkout');
        $this->assertSame('pending', $result['status']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpushquery/') && $request['BusinessShortCode'] === '174379');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/') &&
            $request->hasHeader('Authorization', 'Basic '.base64_encode('pos-key:pos-secret')));
    }

    public function test_unconfigured_sales_use_environment_and_paybill_uses_its_shortcode(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        config(['mpesa.store_number' => null]);
        config(['mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999', 'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => 'https://env.test/callback', 'mpesa.shortcode_type' => 'paybill']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-1', 'CheckoutRequestID' => 'checkout-1'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-2', 'CheckoutRequestID' => 'checkout-2'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-3', 'CheckoutRequestID' => 'checkout-3'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'merchant-4', 'CheckoutRequestID' => 'checkout-4']),
        ]);
        Route::middleware('web')->post('/test-pos-mpesa-fallback', [MpesaController::class, 'initiatePayment']);
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        $input = ['payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 100, 'location_id' => $first];
        $this->postJson('http://localhost/test-pos-mpesa-fallback', $input)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '999999' && $request['PartyB'] === '999999');
        BusinessPosMpesaSetting::create([
            'business_id' => $business->id, 'enabled' => true, 'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'shortcode_type' => 'paybill', 'passkey' => 'pos-passkey',
            'callback_url' => 'https://pos.test/mpesa/callback',
        ]);
        $this->postJson('http://localhost/test-pos-mpesa-fallback', $input)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '174379' && $request['PartyB'] === '174379' &&
            $request['TransactionType'] === 'CustomerPayBillOnline');
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-1']);
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-2', 'pos_location_id' => $first]);
        \App\AdminSetting::firstOrCreate([])->update([
            'subscription_mpesa_consumer_key' => 'sub-key', 'subscription_mpesa_consumer_secret' => 'sub-secret',
            'subscription_mpesa_shortcode' => '777777', 'subscription_mpesa_passkey' => 'sub-passkey',
            'subscription_mpesa_callback' => 'https://subscription.test/callback',
            'subscription_mpesa_shortcode_type' => 'paybill',
        ]);
        $input['payment_type'] = 'subscription';
        $this->postJson('http://localhost/test-pos-mpesa-fallback', $input)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpush/v1/') &&
            $request['BusinessShortCode'] === '777777' && $request['CallBackURL'] === 'https://subscription.test/callback');

        BusinessPosMpesaSetting::where('business_id', $business->id)->delete();
        Route::middleware('web')->post('/test-pos-mpesa-after-clear', [MpesaController::class, 'initiatePayment']);
        $input['payment_type'] = 'sell';
        $this->postJson('http://localhost/test-pos-mpesa-after-clear', $input)->assertOk()->assertJson(['checkout_request_id' => 'checkout-4']);
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-2', 'pos_location_id' => $first]);
        $this->assertDatabaseHas('mpesa_payments', ['checkout_request_id' => 'checkout-4', 'pos_location_id' => null]);
    }

    public function test_toggle_retains_credentials_and_switches_new_prompts_without_changing_pending_queries(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('business_settings.access'));
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        Route::middleware('web')->post('/test-toggle-settings', [\App\Http\Controllers\PosMpesaSettingsController::class, 'update']);
        $url = 'http://localhost/test-toggle-settings';
        $this->post($url, ['enabled' => 1, 'shortcode_type' => 'till'])
            ->assertSessionHasErrors(['consumer_key', 'consumer_secret', 'shortcode', 'passkey', 'callback_url'], null, 'posMpesa');
        $data = [
            'enabled' => 1, 'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'shortcode_type' => 'till', 'passkey' => 'pos-passkey',
            'callback_url' => 'https://pos.test/callback', 'store_numbers' => [$first => '5426425'],
        ];
        $this->post($url, $data)->assertSessionHas('status.success', 1);
        config(['mpesa.store_number' => null]);
        config(['mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999', 'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => 'https://env.test/callback', 'mpesa.shortcode_type' => 'paybill']);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'toggle-on'])
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'toggle-off'])
                ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'toggle-on-again']),
            'https://api.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(['ResultCode' => '4999', 'ResultDesc' => 'Pending']),
        ]);
        $input = ['payment_type' => 'sell', 'phone' => '0712345678', 'amount' => 100, 'location_id' => $first];
        Route::middleware('web')->post('/test-toggle-push-on', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-toggle-push-on', $input)->assertOk()->assertJson(['checkout_request_id' => 'toggle-on']);

        $this->post($url, ['enabled' => 0, 'shortcode_type' => 'till'])->assertSessionHas('status.success', 1);
        $setting = BusinessPosMpesaSetting::where('business_id', $business->id)->firstOrFail();
        $this->assertFalse($setting->enabled);
        $this->assertSame('pos-secret', $setting->consumer_secret);
        $this->assertDatabaseHas('business_locations', ['id' => $first, 'pos_mpesa_store_number' => '5426425']);
        Route::middleware('web')->post('/test-toggle-push-off', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-toggle-push-off', $input)->assertOk()->assertJson(['checkout_request_id' => 'toggle-off']);
        $this->assertSame('pending', app(MpesaController::class)->queryMpesaPaymentStatus('toggle-on')['status']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/stkpushquery/') && $request['BusinessShortCode'] === '174379');

        $this->post($url, ['enabled' => 1, 'shortcode_type' => 'till'])->assertSessionHas('status.success', 1);
        $this->assertTrue($setting->fresh()->enabled);
        Route::middleware('web')->post('/test-toggle-push-on-again', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-toggle-push-on-again', $input)->assertOk()->assertJson(['checkout_request_id' => 'toggle-on-again']);
        $pushes = Http::recorded(fn ($request) => str_contains($request->url(), '/stkpush/v1/'))->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertSame(['174379', '999999', '174379'], $pushes->pluck('BusinessShortCode')->all());
        $this->assertSame(['5426425', '999999', '5426425'], $pushes->pluck('PartyB')->all());
    }

    public function test_existing_configurations_remain_enabled_after_toggle_migration(): void
    {
        [$business] = $this->fixture();
        $setting = BusinessPosMpesaSetting::create([
            'business_id' => $business->id, 'consumer_key' => 'pos-key', 'consumer_secret' => 'pos-secret',
            'shortcode' => '174379', 'shortcode_type' => 'paybill', 'passkey' => 'pos-passkey',
            'callback_url' => 'https://pos.test/callback',
        ]);
        $this->assertFalse($setting->fresh()->enabled);
        $migration = require database_path('migrations/2026_12_06_000004_add_pos_mpesa_enabled.php');
        $migration->down();
        $migration->up();
        $this->assertTrue($setting->fresh()->enabled);
    }

    public function test_sales_and_subscriptions_use_default_configuration_or_report_when_it_is_missing(): void
    {
        [$business, $user, $first] = $this->fixture();
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id]);
        config([
            'mpesa.consumer_key' => null, 'mpesa.consumer_secret' => null, 'mpesa.shortcode' => null,
            'mpesa.passkey' => null, 'mpesa.callback' => null, 'mpesa.shortcode_type' => 'paybill',
        ]);
        Http::fake([
            'https://api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token']),
            'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'm1', 'CheckoutRequestID' => 'env-sale'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'm2', 'CheckoutRequestID' => 'env-subscription'])
                ->push(['ResponseCode' => '0', 'MerchantRequestID' => 'm3', 'CheckoutRequestID' => 'env-subscription-direct']),
        ]);
        Route::middleware('web')->post('/test-mpesa-no-config', [MpesaController::class, 'initiatePayment']);
        $url = 'http://localhost/test-mpesa-no-config';
        $input = ['phone' => '0712345678', 'amount' => 100, 'location_id' => $first];
        foreach (['sell', 'subscription'] as $type) {
            $this->postJson($url, $input + ['payment_type' => $type])
                ->assertStatus(503)->assertJson(['message' => __('payment.mpesa_configuration_missing')]);
        }
        Route::middleware('web')->post('/test-mobile-mpesa-no-config', [\App\Http\Controllers\Api\Mobile\MpesaController::class, 'stkPush']);
        $this->postJson('http://localhost/test-mobile-mpesa-no-config', $input)
            ->assertStatus(503)->assertJson(['message' => __('payment.mpesa_configuration_missing')]);
        $direct = app(MpesaController::class);
        $direct->applySubscriptionCredentials();
        $this->assertSame(
            ['success' => false, 'errorMessage' => __('payment.mpesa_configuration_missing')],
            $direct->initiatePaymentDirect('254712345678', 100, 'SUB-REF')
        );
        Http::assertNothingSent();

        config([
            'mpesa.consumer_key' => 'env-key', 'mpesa.consumer_secret' => 'env-secret', 'mpesa.shortcode' => '999999',
            'mpesa.passkey' => 'env-passkey', 'mpesa.callback' => null,
        ]);
        Route::middleware('web')->post('/test-mpesa-no-callback', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-mpesa-no-callback', $input + ['payment_type' => 'sell'])
            ->assertStatus(503)->assertJson(['message' => __('payment.mpesa_configuration_missing')]);
        $direct = app(MpesaController::class);
        $direct->applySubscriptionCredentials();
        $this->assertSame(
            ['success' => false, 'errorMessage' => __('payment.mpesa_configuration_missing')],
            $direct->initiatePaymentDirect('254712345678', 100, 'SUB-REF')
        );
        Http::assertNothingSent();

        config(['mpesa.callback' => 'https://env.test/callback']);
        Route::middleware('web')->post('/test-mpesa-env-sale', [MpesaController::class, 'initiatePayment']);
        Route::middleware('web')->post('/test-mpesa-env-subscription', [MpesaController::class, 'initiatePayment']);
        $this->postJson('http://localhost/test-mpesa-env-sale', $input + ['payment_type' => 'sell'])->assertOk();
        $this->postJson('http://localhost/test-mpesa-env-subscription', $input + ['payment_type' => 'subscription'])->assertOk();
        $direct = app(MpesaController::class);
        $direct->applySubscriptionCredentials();
        $this->assertTrue($direct->initiatePaymentDirect('254712345678', 100, 'SUB-REF')['success']);
        $pushes = Http::recorded(fn ($request) => str_contains($request->url(), '/stkpush/v1/'))->map(fn ($pair) => $pair[0]->data());
        $this->assertCount(3, $pushes);
        $this->assertSame(['999999', '999999', '999999'], $pushes->pluck('BusinessShortCode')->all());
        $this->assertSame(['https://env.test/callback', 'https://env.test/callback', 'https://env.test/callback'], $pushes->pluck('CallBackURL')->all());
    }
}
