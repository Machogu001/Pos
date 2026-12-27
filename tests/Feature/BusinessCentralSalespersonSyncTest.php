<?php

namespace Tests\Feature;

use App\AdminSetting;
use App\Business;
use App\BusinessCentralLocationMapping;
use App\BusinessCentralMapping;
use App\BusinessCentralSalesperson;
use App\Contact;
use App\InvoiceLayout;
use App\InvoiceScheme;
use App\Product;
use App\ProductUnitConversion;
use App\ProductVariation;
use App\PurchaseLine;
use App\Services\BusinessCentralSyncService;
use App\Transaction;
use App\Unit;
use App\User;
use App\Utils\ProductUtil;
use App\Variation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BusinessCentralSalespersonSyncTest extends TestCase
{
    use RefreshDatabase;

    private ?string $bcSyncTestStorage = null;
    private ?string $originalStorage = null;

    protected function setUp(): void
    {
        parent::setUp();
        // This suite also covers installations that have not applied the posting-guard migration.
        \Illuminate\Support\Facades\Schema::dropIfExists('bc_sale_submission_guards');
    }

    protected function tearDown(): void
    {
        if ($this->bcSyncTestStorage !== null) {
            $this->app->useStoragePath($this->originalStorage);
            $lock = $this->bcSyncTestStorage.'/framework/cache/business-central-sync.lock';
            if (is_file($lock)) {
                unlink($lock);
            }
            rmdir($this->bcSyncTestStorage.'/framework/cache');
            rmdir($this->bcSyncTestStorage.'/framework');
            rmdir($this->bcSyncTestStorage);
        }
        parent::tearDown();
    }

    private function isolateBusinessCentralSyncLock(): void
    {
        $this->originalStorage = $this->app->storagePath();
        $this->bcSyncTestStorage = sys_get_temp_dir().'/bc-sync-test-'.bin2hex(random_bytes(8));
        mkdir($this->bcSyncTestStorage.'/framework/cache', 0770, true);
        $this->app->useStoragePath($this->bcSyncTestStorage);
    }

    public function test_bc_automatic_sync_respects_minutes_and_manual_sync_remains_available(): void
    {
        $this->isolateBusinessCentralSyncLock();
        $this->configureIntegration();
        $settings = AdminSetting::first();
        $settings->update([
            'business_central_sync_schedule_enabled' => true,
            'business_central_sync_interval_minutes' => 7,
            'business_central_sync_scheduled_at' => null,
        ]);
        $result = array_fill_keys([
            'items', 'customers', 'vendors', 'purchases', 'salespeople',
            'inventory', 'sales', 'invoice_payments', 'invoice_payments_unresolved',
        ], 0) + ['enabled' => true];
        $service = \Mockery::mock(BusinessCentralSyncService::class);
        $service->shouldReceive('syncAll')->twice()->with(false)->andReturn($result);
        $service->shouldReceive('syncAll')->twice()->with(true)->andReturn($result);
        $this->app->instance(BusinessCentralSyncService::class, $service);
        $this->travelTo(now()->setTime(10, 58, 0));

        $this->artisan('business-central:sync', ['--scheduled' => true])->assertExitCode(0);
        $this->travel(6)->minutes();
        $this->artisan('business-central:sync', ['--scheduled' => true])->assertExitCode(0);
        $this->travel(1)->minute();
        $this->artisan('business-central:sync', ['--scheduled' => true])->assertExitCode(0);

        $settings->update(['business_central_sync_schedule_enabled' => false]);
        $this->travel(7)->minutes();
        $this->artisan('business-central:sync', ['--scheduled' => true])->assertExitCode(0);
        $this->artisan('business-central:sync', ['--scheduled' => true, '--full' => true])->assertExitCode(0);
        $this->artisan('business-central:sync', ['--full' => true])->assertExitCode(0);
        $settings->update(['business_central_sync_schedule_enabled' => true]);
        $this->artisan('business-central:sync', ['--scheduled' => true, '--full' => true])->assertExitCode(0);
    }

    public function test_bc_schedule_registers_automatic_delta_and_full_commands(): void
    {
        AdminSetting::first()->update(['business_central_sync_full_time' => '09:42']);
        $schedule = new \Illuminate\Console\Scheduling\Schedule();
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $method = new \ReflectionMethod($kernel, 'schedule');
        $method->invoke($kernel, $schedule);
        $events = collect($schedule->events())
            ->filter(fn ($event) => str_contains($event->command ?? '', 'business-central:sync'))
            ->values();

        $this->assertCount(2, $events);
        $this->assertStringContainsString('business-central:sync --scheduled', $events[0]->command);
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertStringContainsString('business-central:sync --full --scheduled', $events[1]->command);
        $this->assertSame('42 9 * * *', $events[1]->expression);
        $this->travelTo(\Carbon\Carbon::parse('2026-01-03 06:42:00', 'UTC'));
        $this->assertTrue($events[1]->isDue($this->app));
        $this->travelTo(\Carbon\Carbon::parse('2026-01-03 09:42:00', 'UTC'));
        $this->assertFalse($events[1]->isDue($this->app));
    }

    public function test_admin_can_save_and_validate_bc_sync_schedule(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_sync_scheduled_at' => now()]);
        \Illuminate\Support\Facades\Gate::before(fn () => true);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-bc-schedule-settings',
            [\App\Http\Controllers\AdminController::class, 'updateSettings']
        );
        $data = [
            'monthly_price' => 0, 'quarterly_price' => 0, 'yearly_price' => 0,
            'grace_period_days' => 7, 'recent_limit' => 5,
            'business_central_sync_schedule_enabled' => 0,
            'business_central_sync_interval_minutes' => 7,
            'business_central_sync_full_time' => '18:45',
        ];
        $this->actingAs(User::findOrFail($business->owner_id))
            ->postJson('http://localhost/test-bc-schedule-settings', $data)
            ->assertOk();
        $this->assertDatabaseHas('admin_settings', [
            'business_central_sync_schedule_enabled' => false,
            'business_central_sync_interval_minutes' => 7,
            'business_central_sync_full_time' => '18:45',
            'business_central_sync_scheduled_at' => null,
        ]);
        $data['business_central_sync_schedule_enabled'] = 1;
        $this->postJson('http://localhost/test-bc-schedule-settings', $data)->assertOk();
        $this->assertDatabaseHas('admin_settings', [
            'business_central_sync_schedule_enabled' => true,
            'business_central_sync_interval_minutes' => 7,
        ]);
        $data['business_central_sync_interval_minutes'] = 0;
        $this->postJson('http://localhost/test-bc-schedule-settings', $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_central_sync_interval_minutes');
        $data['business_central_sync_interval_minutes'] = 7;
        $data['business_central_sync_full_time'] = '25:90';
        $this->postJson('http://localhost/test-bc-schedule-settings', $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_central_sync_full_time');
    }

    public function test_bc_scheduled_sync_retries_after_the_configured_interval_when_a_run_fails(): void
    {
        $this->isolateBusinessCentralSyncLock();
        $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sync_schedule_enabled' => true,
            'business_central_sync_interval_minutes' => 3,
            'business_central_sync_scheduled_at' => null,
        ]);
        $service = \Mockery::mock(BusinessCentralSyncService::class);
        $service->shouldReceive('syncAll')->twice()->with(false)
            ->andThrow(new \RuntimeException('BC unavailable'));
        $this->app->instance(BusinessCentralSyncService::class, $service);
        $this->travelTo(now()->startOfMinute());

        $this->artisan('business-central:sync', ['--scheduled' => true])->assertExitCode(1);
        $this->travel(2)->minutes();
        $this->artisan('business-central:sync', ['--scheduled' => true])->assertExitCode(0);
        $this->travel(1)->minute();
        $this->artisan('business-central:sync', ['--scheduled' => true])->assertExitCode(1);
    }

    public function test_bc_sync_does_not_run_when_another_process_holds_the_lock(): void
    {
        $this->isolateBusinessCentralSyncLock();
        $this->configureIntegration();
        $service = \Mockery::mock(BusinessCentralSyncService::class);
        $service->shouldNotReceive('syncAll');
        $this->app->instance(BusinessCentralSyncService::class, $service);
        $file = fopen(storage_path('framework/cache/business-central-sync.lock'), 'c');
        $this->assertTrue(flock($file, LOCK_EX | LOCK_NB));
        try {
            $this->artisan('business-central:sync', ['--scheduled' => true])->assertExitCode(0);
            $this->artisan('business-central:sync', ['--full' => true])->assertExitCode(0);
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    public function test_bc_sync_fails_safely_when_the_cache_lock_is_unavailable(): void
    {
        $this->isolateBusinessCentralSyncLock();
        $this->configureIntegration();
        $service = \Mockery::mock(BusinessCentralSyncService::class);
        $service->shouldNotReceive('syncAll');
        $this->app->instance(BusinessCentralSyncService::class, $service);
        \Illuminate\Support\Facades\Cache::shouldReceive('lock')
            ->once()->andThrow(new \RuntimeException('Cache unavailable'));

        $this->artisan('business-central:sync')->assertExitCode(1);
        $file = fopen(storage_path('framework/cache/business-central-sync.lock'), 'c');
        try {
            $this->assertTrue(flock($file, LOCK_EX | LOCK_NB));
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    public function test_it_imports_salespeople_without_creating_pos_users(): void
    {
        $business = $this->configureIntegration();
        Http::fake([
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posSalespeople*' => Http::response('Not Found', 404),
            'https://bc.test/BC240/api/v2.0/companies(company-id)/salespeoplePurchasers*' => Http::response([
                'value' => [[
                    'id' => 'salesperson-id',
                    'code' => 'SP001',
                    'displayName' => 'Jane Seller',
                    'email' => 'jane@example.test',
                    'phoneNo' => '0700000000',
                    'blocked' => '_x0020_',
                ]],
            ]),
        ]);

        $userCount = User::count();
        $count = app(BusinessCentralSyncService::class)->syncSalespeople();

        $this->assertSame(1, $count);
        $this->assertSame($userCount, User::count());
        $this->assertDatabaseHas('business_central_salespeople', [
            'business_id' => $business->id,
            'bc_id' => 'salesperson-id',
            'code' => 'SP001',
            'display_name' => 'Jane Seller',
            'available_in_bc' => true,
            'pos_user_id' => null,
        ]);
        $this->assertFalse(BusinessCentralSalesperson::first()->blocked);
    }

    public function test_it_imports_salespeople_from_a_bc24_odata_page(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_salespeople_url' => "https://bc.test/BC240/ODataV4/Company('TEST')/SalespeoplePurchasers",
        ]);

        Http::fake([
            "https://bc.test/BC240/ODataV4/Company('TEST')/SalespeoplePurchasers" => Http::response([
                'value' => [[
                    '@odata.etag' => 'W/"etag"',
                    'Code' => 'SP002',
                    'Name' => 'BC24 Seller',
                    'Phone_No' => '0712345678',
                    'Privacy_Blocked' => false,
                ]],
            ]),
        ]);

        $count = app(BusinessCentralSyncService::class)->syncSalespeople();

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('business_central_salespeople', [
            'business_id' => $business->id,
            'bc_id' => 'SP002',
            'code' => 'SP002',
            'display_name' => 'BC24 Seller',
            'phone_number' => '0712345678',
            'blocked' => false,
            'available_in_bc' => true,
        ]);
    }

    public function test_disabled_integration_leaves_pos_running_without_bc_requests(): void
    {
        $business = $this->configureIntegration();
        $importedCustomer = Contact::create([
            'business_id' => $business->id,
            'type' => 'customer',
            'name' => 'Imported Customer',
            'mobile' => '-',
            'created_by' => $business->owner_id,
            'contact_status' => 'active',
            'is_default' => 1,
            'contact_id' => 'CUS001',
        ]);
        BusinessCentralMapping::create([
            'business_id' => $business->id,
            'entity_type' => 'customer',
            'local_id' => $importedCustomer->id,
            'bc_number' => 'CUS001',
        ]);
        $business->update(['pos_default_customer_configured' => true, 'pos_default_customer_id' => $importedCustomer->id]);
        AdminSetting::first()->update(['business_central_enabled' => false]);
        Http::fake();

        $result = app(BusinessCentralSyncService::class)->syncAll();

        $this->assertFalse($result['enabled']);
        $this->assertSame(0, $result['salespeople']);
        $this->assertDatabaseHas('contacts', [
            'business_id' => $business->id,
            'contact_id' => 'CO0001',
            'name' => 'Walk-In Customer',
            'contact_status' => 'active',
            'is_default' => 1,
        ]);
        $this->assertDatabaseHas('contacts', [
            'id' => $importedCustomer->id,
            'is_default' => 0,
        ]);
        $this->assertSame($importedCustomer->id, app(\App\Utils\ContactUtil::class)->getPosDefaultCustomer($business->fresh())['id']);
        Http::assertNothingSent();
    }

    public function test_strict_sale_mode_only_applies_when_business_central_is_enabled(): void
    {
        $business = $this->configureIntegration();
        $settings = AdminSetting::first();
        $settings->update(['business_central_require_sale_sync' => true]);
        $service = app(BusinessCentralSyncService::class);

        $this->assertTrue($service->requiresSuccessfulSaleSyncFor($business->id));

        $settings->update(['business_central_enabled' => false]);
        $this->assertFalse(
            app(BusinessCentralSyncService::class)->requiresSuccessfulSaleSyncFor($business->id)
        );
    }

    public function test_suspended_sales_are_not_posted_or_retried_until_completed(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
        ]);
        $sale = ($this->createSaleFixture($business))('SUSPENDED-1');
        $sale->update(['is_suspend' => 1]);
        $this->assertSame(1, (int) $sale->is_suspend);
        BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->delete();
        $this->assertDatabaseMissing('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id,
        ]);
        $service = app(BusinessCentralSyncService::class);
        Http::fake([
            'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<PostSaleV4_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"id":"posted-id","number":"INV-1"}</return_value>'
                .'</PostSaleV4_Result></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']
            ),
        ]);

        $this->assertFalse($service->syncSale($sale));
        $service->queueSale($sale);
        $this->assertDatabaseMissing('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id,
        ]);
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'sale',
            'local_id' => $sale->id, 'status' => 'pending',
        ]);
        $this->assertSame(0, $service->syncPendingSales());
        $result = app(\App\Listeners\SyncSaleToBusinessCentral::class)
            ->handle(new \App\Events\SellCreatedOrModified($sale));
        $this->assertNull($result['success']);
        Http::assertNothingSent();

        $sale->update(['is_suspend' => 0]);
        $this->assertTrue($service->syncSale($sale));
    }

    public function test_suspended_sale_access_is_limited_to_its_cashier_and_supervisors_at_the_location(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('SUSPENDED-ACCESS');
        $sale->update(['is_suspend' => 1]);
        $cashier = User::findOrFail($business->owner_id);
        $other = User::factory()->create(['business_id' => $business->id]);
        foreach ([$cashier, $other] as $user) {
            $user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
            $user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('location.'.$sale->location_id));
        }
        $this->assertTrue($cashier->canAccessSuspendedSale($sale));
        $this->assertFalse($other->canAccessSuspendedSale($sale));
        $other->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('pos.approve_removal'));
        $this->assertTrue($other->canAccessSuspendedSale($sale));
        $other->revokePermissionTo('pos.approve_removal');
        $other->update(['is_pos_supervisor' => true]);
        $this->assertTrue($other->canAccessSuspendedSale($sale));
        $other->revokePermissionTo('location.'.$sale->location_id);
        $this->assertFalse($other->fresh()->canAccessSuspendedSale($sale));
    }

    public function test_supervisor_approval_checks_credentials_permissions_and_location(): void
    {
        $business = $this->configureIntegration();
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 1])]);
        $sale = ($this->createSaleFixture($business))('SUPERVISOR-APPROVAL');
        $sale->update(['is_suspend' => 1, 'is_direct_sale' => 0]);
        $cashier = User::findOrFail($business->owner_id);
        $supervisor = User::factory()->create([
            'business_id' => $business->id, 'username' => 'supervisor-test',
            'password' => bcrypt('test-password'), 'status' => 'active', 'allow_login' => 1,
        ]);
        foreach ([$cashier, $supervisor] as $user) {
            $user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('location.'.$sale->location_id));
        }

        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        $supervisor->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('pos.approve_removal'));
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-pos-supervisor-approval', [\App\Http\Controllers\PosSupervisorApprovalController::class, 'store']
        );
        $session = ['user.business_id' => $business->id, 'user.id' => $cashier->id];
        $input = [
            'password' => 'wrong-password', 'action' => 'remove_line',
            'transaction_id' => $sale->id, 'line_id' => $sale->sell_lines->first()->id,
            'location_id' => $sale->location_id,
        ];
        $this->actingAs($cashier)->withSession($session)->postJson('http://localhost/test-pos-supervisor-approval', $input)
            ->assertUnprocessable();
        $input['password'] = 'test-password';
        $supervisor->revokePermissionTo('pos.approve_removal');
        $this->actingAs($cashier)->withSession($session)->postJson('http://localhost/test-pos-supervisor-approval', $input)
            ->assertUnprocessable();
        $supervisor->givePermissionTo('pos.approve_removal');
        $supervisor->revokePermissionTo('location.'.$sale->location_id);
        $this->actingAs($cashier)->withSession($session)->postJson('http://localhost/test-pos-supervisor-approval', $input)
            ->assertUnprocessable();
        $supervisor->givePermissionTo('location.'.$sale->location_id);
        $response = $this->actingAs($cashier)->withSession($session)->postJson('http://localhost/test-pos-supervisor-approval', $input)
            ->assertOk()->assertJsonPath('success', true);
        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertSame($sale->id, session('pos_line_approvals.'.$token.'.sale_id'));
        $this->assertSame($cashier->id, session('pos_line_approvals.'.$token.'.cashier_id'));
        $supervisor->revokePermissionTo('pos.approve_removal');
        $supervisor->update(['is_pos_supervisor' => true, 'pos_supervisor_pin' => bcrypt('123456')]);
        $input['password'] = '123456';
        $this->actingAs($cashier)->withSession($session)
            ->postJson('http://localhost/test-pos-supervisor-approval', $input)->assertOk();
        $supervisor->update(['is_pos_supervisor' => false]);
        $this->actingAs($cashier)->withSession($session)
            ->postJson('http://localhost/test-pos-supervisor-approval', $input)->assertUnprocessable();
        $supervisor->update(['is_pos_supervisor' => true]);
        $duplicate = User::factory()->create([
            'business_id' => $business->id, 'status' => 'active', 'allow_login' => 1,
            'is_pos_supervisor' => true, 'pos_supervisor_pin' => bcrypt('123456'),
        ]);
        $duplicate->givePermissionTo('location.'.$sale->location_id);
        $this->actingAs($cashier)->withSession($session)
            ->postJson('http://localhost/test-pos-supervisor-approval', $input)
            ->assertUnprocessable()->assertJson(['message' => __('lang_v1.pos_supervisor_ambiguous')]);
        $duplicate->update(['is_pos_supervisor' => false]);

        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.delete'));
        $util = \Mockery::mock(\App\Utils\TransactionUtil::class)->makePartial();
        $util->shouldReceive('deleteSale')->twice()->andReturn(['success' => true]);
        $this->app->instance(\App\Utils\TransactionUtil::class, $util);
        \Illuminate\Support\Facades\Route::middleware('web')->delete(
            '/test-pos-approved-delete/{id}', [\App\Http\Controllers\SellPosController::class, 'destroy']
        );
        $deleteUrl = 'http://localhost/test-pos-approved-delete/'.$sale->id;
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->actingAs($cashier)->withSession($session)
            ->deleteJson($deleteUrl, ['supervisor_approval' => $token], $headers)->assertForbidden();
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 0])]);
        $this->actingAs($cashier)->withSession($session)
            ->deleteJson($deleteUrl, [], $headers)->assertOk()->assertJson(['success' => true]);
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 1])]);
        $input['action'] = 'cancel';
        $input['line_id'] = null;
        $cancelToken = $this->actingAs($cashier)->withSession($session)
            ->postJson('http://localhost/test-pos-supervisor-approval', $input)->assertOk()->json('token');
        $this->actingAs($cashier)->withSession($session)
            ->deleteJson($deleteUrl, ['supervisor_approval' => $cancelToken], $headers)
            ->assertOk()->assertJson(['success' => true]);
        $this->assertNull(session('pos_line_approvals.'.$cancelToken));
        BusinessCentralMapping::updateOrCreate([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
        ], ['status' => 'synced']);
        \Illuminate\Support\Facades\Route::middleware('web')->put(
            '/test-pos-posted-update/{id}', [\App\Http\Controllers\SellPosController::class, 'update']
        );
        $this->actingAs($cashier)->withSession($session)
            ->putJson('http://localhost/test-pos-posted-update/'.$sale->id, [])
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('lang_v1.pos_suspended_already_in_bc')]);
        $this->actingAs($cashier)->withSession($session)
            ->deleteJson($deleteUrl, [], $headers)->assertStatus(409)
            ->assertJson(['msg' => __('lang_v1.pos_suspended_already_in_bc')]);
    }

    public function test_failed_supervisor_credentials_are_rate_limited(): void
    {
        $business = $this->configureIntegration();
        $this->assertFalse($business->requiresPosSupervisor());
        $sale = ($this->createSaleFixture($business))('SUPERVISOR-RATE');
        $cashier = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'location.'.$sale->location_id] as $permission) {
            $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-pos-supervisor-rate', [\App\Http\Controllers\PosSupervisorApprovalController::class, 'store']
        );
        $this->actingAs($cashier)->withSession(['user.business_id' => $business->id, 'user.id' => $cashier->id]);
        $input = ['password' => 'invalid', 'action' => 'cancel', 'location_id' => $sale->location_id];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('http://localhost/test-pos-supervisor-rate', $input)->assertUnprocessable();
        }
        $this->postJson('http://localhost/test-pos-supervisor-rate', $input)
            ->assertStatus(429)->assertJson(['message' => __('lang_v1.pos_supervisor_rate_limited')]);
        \Illuminate\Support\Facades\RateLimiter::clear('pos-supervisor:'.$business->id.':'.$cashier->id);
    }

    public function test_suspended_sales_list_shows_own_sales_or_all_for_supervisors(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $own = $makeSale('OWN-SUSPENDED');
        $other = $makeSale('OTHER-SUSPENDED');
        $completed = $makeSale('OTHER-COMPLETED');
        $cashier = User::findOrFail($business->owner_id);
        $otherUser = User::factory()->create(['business_id' => $business->id]);
        $own->update(['is_suspend' => 1, 'is_direct_sale' => 0]);
        $other->update(['is_suspend' => 1, 'is_direct_sale' => 0, 'created_by' => $otherUser->id]);
        $completed->update(['is_suspend' => 0, 'created_by' => $otherUser->id]);
        foreach (['sell.create', 'sell.delete', 'direct_sell.view', 'location.'.$own->location_id] as $permission) {
            $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }
        $util = \Mockery::mock(\App\Utils\TransactionUtil::class)->makePartial();
        $util->shouldReceive('isModuleEnabled')->andReturn(false);
        $util->shouldReceive('getListSells')->andReturnUsing(function ($businessId) {
            return Transaction::leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
                ->where('transactions.business_id', $businessId)->where('transactions.type', 'sell')
                ->select('transactions.id', 'transactions.invoice_no', 'transactions.invoice_no as invoice_no_text', 'transactions.transaction_date',
                    'transactions.final_total', 'transactions.type', 'contacts.name');
        });
        $this->app->instance(\App\Utils\TransactionUtil::class, $util);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isModuleInstalled')->andReturn(false);
        $module->shouldReceive('isModuleEnabled')->andReturn(false);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-pos-suspended-list', [\App\Http\Controllers\SellController::class, 'index']
        );
        $session = ['user.business_id' => $business->id, 'user.id' => $cashier->id];
        $url = 'http://localhost/test-pos-suspended-list?suspended=1';
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->actingAs($cashier)->withSession($session)->get($url, $headers)
            ->assertOk()->assertSee('OWN-SUSPENDED')->assertDontSee('OTHER-SUSPENDED')
            ->assertSee(__('sale.edit_sale'));
        $this->actingAs($cashier)->withSession($session)->get('http://localhost/test-pos-suspended-list', $headers)
            ->assertOk()->assertSee('OWN-SUSPENDED')->assertDontSee('OTHER-SUSPENDED')->assertSee('OTHER-COMPLETED');
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 1])]);
        $response = $this->actingAs($cashier)->withSession($session)->get('http://localhost/test-pos-suspended-list', $headers)->assertOk();
        $actions = collect($response->json('data'))->firstWhere('invoice_no_text', 'OWN-SUSPENDED')['action'];
        $this->assertStringContainsString('class="delete-sale is_suspended"', $actions);
        $this->assertStringContainsString('data-supervisor-required="1"', $actions);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-pos-suspended-show/{id}', [\App\Http\Controllers\SellController::class, 'show']
        );
        $this->actingAs($cashier)->withSession($session)
            ->get('http://localhost/test-pos-suspended-show/'.$other->id)->assertForbidden();
        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('pos.approve_removal'));
        $this->actingAs($cashier)->withSession($session)->get($url, $headers)
            ->assertOk()->assertSee('OWN-SUSPENDED')->assertSee('OTHER-SUSPENDED');
        $this->actingAs($cashier)->withSession($session)->get('http://localhost/test-pos-suspended-list', $headers)
            ->assertOk()->assertSee('OTHER-SUSPENDED')->assertSee('OTHER-COMPLETED');
        $cashier->revokePermissionTo('pos.approve_removal');
        $cashier->update(['is_pos_supervisor' => true]);
        $this->actingAs($cashier->fresh())->withSession($session)->get($url, $headers)
            ->assertOk()->assertSee('OTHER-SUSPENDED');
    }

    public function test_sales_list_joins_returns_by_parent_and_selects_bc_invoice_fields(): void
    {
        $business = $this->configureIntegration();
        $query = app(\App\Utils\TransactionUtil::class)->getListSells($business->id)->toBase();
        $join = collect($query->joins)->first(fn ($join) => $join->table === 'transactions AS SR');
        $this->assertSame('transactions.id', $join->wheres[0]['first']);
        $this->assertSame('=', $join->wheres[0]['operator']);
        $this->assertSame('SR.return_parent_id', $join->wheres[0]['second']);
        $this->assertContains('transactions.bc_invoice_amount', $query->columns);
        $this->assertContains('transactions.business_id', $query->columns);
    }

    public function test_cashier_cannot_edit_or_delete_a_sale_posted_to_business_central(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('BC-POSTED-CASHIER-LOCK');
        $cashier = User::factory()->create(['business_id' => $business->id, 'status' => 'active']);
        $sale->update(['is_direct_sale' => 0, 'created_by' => $cashier->id]);
        BusinessCentralMapping::updateOrCreate([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
        ], ['status' => 'synced', 'bc_id' => 'posted-cashier-sale', 'bc_number' => 'BC-POSTED-1']);
        foreach (['sell.view', 'sell.create', 'sell.update', 'sell.delete', 'location.'.$sale->location_id] as $permission) {
            $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }

        $util = \Mockery::mock(\App\Utils\TransactionUtil::class)->makePartial();
        $util->shouldReceive('isModuleEnabled')->andReturn(false);
        $util->shouldReceive('getListSells')->andReturnUsing(function ($businessId) {
            return Transaction::leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
                ->where('transactions.business_id', $businessId)->where('transactions.type', 'sell')
                ->select('transactions.id', 'transactions.invoice_no', 'transactions.invoice_no as invoice_no_text',
                    'transactions.transaction_date', 'transactions.final_total', 'transactions.type',
                    'contacts.name', 'transactions.created_by', 'transactions.is_direct_sale');
        });
        $this->app->instance(\App\Utils\TransactionUtil::class, $util);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isModuleInstalled')->andReturn(false);
        $module->shouldReceive('isModuleEnabled')->andReturn(false);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);

        \Illuminate\Support\Facades\Route::middleware('web')->get('/test-bc-posted-sales', [\App\Http\Controllers\SellController::class, 'index']);
        \Illuminate\Support\Facades\Route::middleware('web')->put('/test-bc-posted-sale/{id}', [\App\Http\Controllers\SellPosController::class, 'update']);
        \Illuminate\Support\Facades\Route::middleware('web')->delete('/test-bc-posted-sale/{id}', [\App\Http\Controllers\SellPosController::class, 'destroy']);
        $session = ['user.business_id' => $business->id, 'user.id' => $cashier->id];
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];

        $response = $this->actingAs($cashier)->withSession($session)
            ->get('http://localhost/test-bc-posted-sales', $headers)->assertOk();
        $actions = collect($response->json('data'))->firstWhere('invoice_no_text', 'BC-POSTED-CASHIER-LOCK')['action'];
        $this->assertStringNotContainsString('fa-edit', $actions);
        $this->assertStringNotContainsString('delete-sale', $actions);
        $this->actingAs($cashier)->withSession($session)
            ->putJson('http://localhost/test-bc-posted-sale/'.$sale->id, [])
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('lang_v1.bc_posted_sale_cashier_locked')]);
        $this->actingAs($cashier)->withSession($session)
            ->deleteJson('http://localhost/test-bc-posted-sale/'.$sale->id, [], $headers)
            ->assertStatus(409)->assertJson(['success' => false, 'msg' => __('lang_v1.bc_posted_sale_cashier_locked')]);
        $this->assertDatabaseHas('transactions', ['id' => $sale->id]);
    }

    public function test_all_sales_permission_and_admin_can_see_other_users_pos_and_direct_sales(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $own = $makeSale('OWN-SALE-VISIBILITY');
        $pos = $makeSale('OTHER-POS-VISIBILITY');
        $direct = $makeSale('OTHER-DIRECT-VISIBILITY');
        $suspended = $makeSale('OTHER-SUSPENDED-VISIBILITY');
        $otherUser = User::factory()->create(['business_id' => $business->id]);
        $cashier = User::findOrFail($business->owner_id);
        $pos->update(['created_by' => $otherUser->id, 'is_direct_sale' => 0]);
        $direct->update(['created_by' => $otherUser->id, 'is_direct_sale' => 1]);
        $suspended->update(['created_by' => $otherUser->id, 'is_direct_sale' => 0, 'is_suspend' => 1]);
        $otherLocation = DB::table('business_locations')->where('id', $own->location_id)->first();
        $otherLocation = (array) $otherLocation;
        unset($otherLocation['id']);
        $otherLocation['name'] = 'Restricted';
        $otherLocationId = DB::table('business_locations')->insertGetId($otherLocation);
        $restricted = $makeSale('OTHER-LOCATION-VISIBILITY');
        $restricted->update(['created_by' => $otherUser->id, 'location_id' => $otherLocationId]);
        $otherBusiness = $business->replicate();
        $otherBusiness->name = 'Separate business';
        $otherBusiness->save();
        $foreign = $makeSale('OTHER-BUSINESS-VISIBILITY');
        $foreign->update(['business_id' => $otherBusiness->id, 'created_by' => $otherUser->id]);
        foreach (['view_own_sell_only', 'location.'.$own->location_id] as $permission) {
            $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }
        $util = \Mockery::mock(\App\Utils\TransactionUtil::class)->makePartial();
        $util->shouldReceive('isModuleEnabled')->andReturn(false);
        $util->shouldReceive('getListSells')->andReturnUsing(function ($businessId) {
            return Transaction::leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
                ->where('transactions.business_id', $businessId)->where('transactions.type', 'sell')
                ->select('transactions.id', 'transactions.invoice_no', 'transactions.invoice_no as invoice_no_text',
                    'transactions.transaction_date', 'transactions.final_total', 'transactions.type', 'contacts.name');
        });
        $this->app->instance(\App\Utils\TransactionUtil::class, $util);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isModuleInstalled')->andReturn(false);
        $module->shouldReceive('isModuleEnabled')->andReturn(false);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Route::middleware('web')->get('/test-all-sales-list', [\App\Http\Controllers\SellController::class, 'index']);
        $session = ['user.business_id' => $business->id, 'user.id' => $cashier->id];
        $url = 'http://localhost/test-all-sales-list';
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->actingAs($cashier)->withSession($session)->get($url, $headers)
            ->assertOk()->assertSee('OWN-SALE-VISIBILITY')->assertDontSee('OTHER-POS-VISIBILITY')->assertDontSee('OTHER-DIRECT-VISIBILITY');
        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.view'));
        $this->actingAs($cashier->fresh())->withSession($session)->get($url, $headers)
            ->assertOk()->assertSee('OTHER-POS-VISIBILITY')->assertSee('OTHER-DIRECT-VISIBILITY')
            ->assertDontSee('OTHER-SUSPENDED-VISIBILITY')->assertDontSee('OTHER-LOCATION-VISIBILITY')->assertDontSee('OTHER-BUSINESS-VISIBILITY');
        $cashier->revokePermissionTo('sell.view');
        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('direct_sell.view'));
        $this->actingAs($cashier->fresh())->withSession($session)->get($url, $headers)
            ->assertOk()->assertSee('OTHER-POS-VISIBILITY')->assertSee('OTHER-DIRECT-VISIBILITY')->assertDontSee('OTHER-LOCATION-VISIBILITY');
        $cashier->revokePermissionTo('direct_sell.view');
        $cashier->assignRole(\Spatie\Permission\Models\Role::create(['name' => 'Admin#'.$business->id, 'guard_name' => 'web']));
        $this->actingAs($cashier->fresh())->withSession($session)->get($url, $headers)
            ->assertOk()->assertSee('OTHER-POS-VISIBILITY')->assertSee('OTHER-DIRECT-VISIBILITY')->assertSee('OTHER-LOCATION-VISIBILITY')->assertDontSee('OTHER-BUSINESS-VISIBILITY');
    }

    public function test_recent_completed_pos_sales_respect_all_sales_permission_and_location_access(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $own = $makeSale('RECENT-OWN');
        $other = $makeSale('RECENT-OTHER');
        $suspended = $makeSale('RECENT-SUSPENDED');
        $draft = $makeSale('RECENT-DRAFT');
        $otherUser = User::factory()->create(['business_id' => $business->id]);
        $cashier = User::findOrFail($business->owner_id);
        $own->update(['is_direct_sale' => 0]);
        $other->update(['is_direct_sale' => 0, 'created_by' => $otherUser->id]);
        $suspended->update(['is_direct_sale' => 0, 'created_by' => $otherUser->id, 'is_suspend' => 1]);
        $draft->update(['is_direct_sale' => 0, 'created_by' => $otherUser->id, 'status' => 'draft']);
        $location = (array) DB::table('business_locations')->where('id', $own->location_id)->first();
        unset($location['id']);
        $location['name'] = 'Restricted recent';
        $restrictedLocation = DB::table('business_locations')->insertGetId($location);
        $restricted = $makeSale('RECENT-RESTRICTED');
        $restricted->update(['is_direct_sale' => 0, 'created_by' => $otherUser->id, 'location_id' => $restrictedLocation]);
        $other->update(['payment_status' => 'due']);
        foreach (['sell.create', 'location.'.$own->location_id] as $permission) {
            $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }
        \Illuminate\Support\Facades\Route::middleware('web')->get('/test-recent-sales', [\App\Http\Controllers\SellPosController::class, 'getRecentTransactions']);
        $session = ['user.business_id' => $business->id, 'user.id' => $cashier->id];
        $url = 'http://localhost/test-recent-sales?status=final';
        $this->actingAs($cashier)->withSession($session)->get($url)->assertOk()->assertSee('RECENT-OWN')->assertDontSee('RECENT-OTHER');
        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.view'));
        $this->actingAs($cashier->fresh())->withSession($session)->get($url)
            ->assertOk()->assertSee('RECENT-OWN')->assertSee('RECENT-OTHER')->assertDontSee('RECENT-SUSPENDED')->assertDontSee('RECENT-RESTRICTED');
        $this->get('http://localhost/test-recent-sales?status=draft')->assertOk()->assertDontSee('RECENT-DRAFT');
        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('view_paid_sells_only'));
        $this->actingAs($cashier->fresh())->withSession($session)->get($url)->assertOk()->assertDontSee('RECENT-OTHER');
        $cashier->revokePermissionTo('view_paid_sells_only');
        $cashier->revokePermissionTo('sell.view');
        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('direct_sell.view'));
        $this->actingAs($cashier->fresh())->withSession($session)->get($url)->assertOk()->assertSee('RECENT-OTHER');
        $cashier->revokePermissionTo('direct_sell.view');
        $cashier->assignRole(\Spatie\Permission\Models\Role::create(['name' => 'Admin#'.$business->id, 'guard_name' => 'web']));
        $this->actingAs($cashier->fresh())->withSession($session)->get($url)->assertOk()->assertSee('RECENT-OTHER')->assertSee('RECENT-RESTRICTED');
    }

    public function test_saved_pos_quantity_reduction_requires_a_matching_supervisor_approval(): void
    {
        $business = $this->configureIntegration();
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 1])]);
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $sale = ($this->createSaleFixture($business))('SUPERVISOR-QUANTITY');
        $sale->update(['is_suspend' => 1, 'is_direct_sale' => 0]);
        $line = $sale->sell_lines->first();
        $line->update(['quantity' => 5]);
        $line->product->update(['enable_stock' => false]);
        $cashier = User::findOrFail($business->owner_id);
        $supervisor = User::factory()->create([
            'business_id' => $business->id, 'is_pos_supervisor' => true, 'status' => 'active',
            'allow_login' => 1, 'pos_supervisor_pin' => bcrypt('654321'),
        ]);
        foreach ([$cashier, $supervisor] as $user) {
            $user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('location.'.$sale->location_id));
        }
        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $cashier->id,
            'location_id' => $sale->location_id, 'status' => 'open',
        ]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isModuleEnabled')->andReturn(false);
        $module->shouldReceive('getModuleData')->andReturn([]);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        $notification = \Mockery::mock(\App\Utils\NotificationUtil::class);
        $notification->shouldReceive('autoSendNotification')->andReturn(null);
        $this->app->instance(\App\Utils\NotificationUtil::class, $notification);
        $audit = \Mockery::mock(\App\Services\SellPostingAuditService::class);
        $audit->shouldReceive('reconcileTransaction')->andReturn([]);
        $this->app->instance(\App\Services\SellPostingAuditService::class, $audit);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-pos-quantity-approval', [\App\Http\Controllers\PosSupervisorApprovalController::class, 'store']
        );
        \Illuminate\Support\Facades\Route::middleware('web')->put(
            '/test-pos-quantity-update/{id}', [\App\Http\Controllers\SellPosController::class, 'update']
        );
        $session = [
            'user.business_id' => $business->id, 'user.id' => $cashier->id,
            'business.accounting_method' => 'fifo',
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ];
        $input = [
            'status' => 'final', 'is_suspend' => 1, 'contact_id' => $sale->contact_id,
            'location_id' => $sale->location_id, 'discount_type' => 'fixed', 'discount_amount' => 0,
            'tax_rate_id' => null, 'final_total' => 30,
            'products' => [[
                'transaction_sell_lines_id' => $line->id, 'product_id' => $line->product_id,
                'variation_id' => $line->variation_id, 'quantity' => 2, 'unit_price' => 15,
                'unit_price_inc_tax' => 15, 'line_discount_type' => 'fixed', 'line_discount_amount' => 0,
                'item_tax' => 0, 'tax_id' => null, 'enable_stock' => 0, 'product_type' => 'single',
                'product_unit_id' => $line->product->unit_id,
            ]],
        ];
        $url = 'http://localhost/test-pos-quantity-update/'.$sale->id;
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('lang_v1.pos_supervisor_required')]);
        $approval = [
            'password' => 'wrong', 'action' => 'reduce_quantity', 'transaction_id' => $sale->id,
            'line_id' => $line->id, 'location_id' => $sale->location_id, 'new_base_quantity' => 2,
        ];
        $this->actingAs($cashier)->withSession($session)
            ->postJson('http://localhost/test-pos-quantity-approval', $approval)->assertUnprocessable();
        $approval['password'] = '654321';
        $token = $this->actingAs($cashier)->withSession($session)
            ->postJson('http://localhost/test-pos-quantity-approval', $approval)->assertOk()->json('token');
        $input['pos_quantity_approvals'] = [$line->id => $token];
        $input['products'][0]['quantity'] = 1;
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('lang_v1.pos_supervisor_required')]);
        $this->assertEquals(5, $line->fresh()->quantity);
        $input['products'][0]['quantity'] = 1;
        $input['products'][0]['base_unit_multiplier'] = 2;
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 1]);
        $this->assertEquals(2, $line->fresh()->quantity);
        $this->assertNull(session('pos_line_approvals.'.$token));
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 0])]);
        unset($input['pos_quantity_approvals']);
        $input['products'][0]['quantity'] = 1;
        unset($input['products'][0]['base_unit_multiplier']);
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 1]);
        $this->assertEquals(1, $line->fresh()->quantity);
    }

    public function test_saved_pos_line_cannot_be_removed_without_a_matching_supervisor_approval(): void
    {
        $business = $this->configureIntegration();
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 1])]);
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $sale = ($this->createSaleFixture($business))('SUPERVISOR-REMOVAL');
        $sale->update(['is_suspend' => 1, 'is_direct_sale' => 0]);
        $firstLine = $sale->sell_lines->first();
        $firstLine->product->update(['enable_stock' => false]);
        $secondLine = $firstLine->replicate();
        $secondLine->save();
        $cashier = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'location.'.$sale->location_id] as $permission) {
            $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $cashier->id,
            'location_id' => $sale->location_id, 'status' => 'open',
        ]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isModuleEnabled')->andReturn(false);
        $module->shouldReceive('getModuleData')->andReturn([]);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Route::middleware('web')->put(
            '/test-pos-approved-update/{id}', [\App\Http\Controllers\SellPosController::class, 'update']
        );
        $input = [
            'status' => 'final', 'is_suspend' => 1, 'contact_id' => $sale->contact_id,
            'location_id' => $sale->location_id, 'discount_type' => 'fixed', 'discount_amount' => 0,
            'tax_rate_id' => null, 'final_total' => 15,
            'products' => [[
                'transaction_sell_lines_id' => $firstLine->id, 'product_id' => $firstLine->product_id,
                'variation_id' => $firstLine->variation_id, 'quantity' => 1, 'unit_price' => 15,
                'unit_price_inc_tax' => 15, 'line_discount_type' => 'fixed', 'line_discount_amount' => 0,
                'item_tax' => 0, 'tax_id' => null, 'enable_stock' => 0, 'product_type' => 'single',
                'product_unit_id' => $firstLine->product->unit_id,
            ]],
        ];
        $session = [
            'user.business_id' => $business->id, 'user.id' => $cashier->id,
            'business.accounting_method' => 'fifo',
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ];
        $url = 'http://localhost/test-pos-approved-update/'.$sale->id;
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('lang_v1.pos_supervisor_required')]);
        $this->assertDatabaseHas('transaction_sell_lines', ['id' => $secondLine->id]);
        $input['pos_line_approvals'] = [$secondLine->id => 'approval-token'];
        $session['pos_line_approvals'] = ['approval-token' => [
            'cashier_id' => $cashier->id, 'sale_id' => $sale->id,
            'line_id' => $firstLine->id, 'action' => 'remove_line',
            'expires_at' => now()->addMinutes(15)->timestamp,
        ]];
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('lang_v1.pos_supervisor_required')]);
        $this->assertDatabaseHas('transaction_sell_lines', ['id' => $secondLine->id]);

        $notification = \Mockery::mock(\App\Utils\NotificationUtil::class);
        $notification->shouldReceive('autoSendNotification')->andReturn(null);
        $this->app->instance(\App\Utils\NotificationUtil::class, $notification);
        $audit = \Mockery::mock(\App\Services\SellPostingAuditService::class);
        $audit->shouldReceive('reconcileTransaction')->andReturn([]);
        $this->app->instance(\App\Services\SellPostingAuditService::class, $audit);
        $session['pos_line_approvals']['approval-token']['line_id'] = $secondLine->id;
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 1]);
        $this->assertDatabaseMissing('transaction_sell_lines', ['id' => $secondLine->id]);
        $this->assertNull(session('pos_line_approvals.approval-token'));
        $thirdLine = $firstLine->replicate();
        $thirdLine->save();
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 0])]);
        unset($input['pos_line_approvals']);
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 1]);
        $this->assertDatabaseMissing('transaction_sell_lines', ['id' => $thirdLine->id]);

        \App\MpesaPayment::create([
            'business_id' => $business->id, 'user_id' => $cashier->id, 'phone_number' => '254712345678',
            'amount' => 15, 'account_reference' => 'BRANCH-PAYMENT', 'checkout_request_id' => 'BRANCH-CHECKOUT',
            'payment_type' => 'sell', 'transaction_status' => 'paid', 'pos_location_id' => $sale->location_id + 100,
        ]);
        $input['is_suspend'] = 0;
        $input['payment'] = [[
            'method' => 'mpesa', 'amount' => 15, 'mpesa_phone' => '0712345678',
            'checkout_request_id' => 'BRANCH-CHECKOUT',
        ]];
        // Production uses VARCHAR and MySQL's IF function for register totals.
        DB::statement('PRAGMA ignore_check_constraints = ON');
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        try {
            $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
                ->assertOk()->assertJson(['success' => 0, 'msg' => __('payment.pos_mpesa_wrong_branch')]);
            $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.payments'));
            $sale->update(['is_direct_sale' => 1]);
            $this->actingAs($cashier->fresh())->withSession($session)->from('http://localhost/sells')
                ->put($url, $input)->assertRedirect('http://localhost/sells')
                ->assertSessionHas('status', ['success' => 0, 'msg' => __('payment.pos_mpesa_wrong_branch')]);
            $sale->update(['is_direct_sale' => 0]);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $this->assertTrue((bool) $sale->fresh()->is_suspend);
        $this->assertNull(\App\MpesaPayment::where('checkout_request_id', 'BRANCH-CHECKOUT')->first()->consumed_by_transaction_id);
        unset($input['payment']);

        AdminSetting::first()->update([
            'business_central_enabled' => true,
            'business_central_require_sale_sync' => true,
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
        ]);
        BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->delete();
        Http::fake([
            'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<soap:Fault><faultstring>BC rejected completion</faultstring></soap:Fault>'
                .'</soap:Body></soap:Envelope>', 500, ['Content-Type' => 'text/xml']
            ),
        ]);
        unset($input['pos_line_approvals']);
        $input['is_suspend'] = 0;
        $input['is_credit_sale'] = 1;
        $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('payment.pos_credit_sale_disabled')]);
        Http::assertNothingSent();
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 0, 'disable_credit_sale_button' => 0])]);
        $response = $this->actingAs($cashier)->withSession($session)->putJson($url, $input)
            ->assertOk()->assertJson(['success' => 0, 'integration' => 'business_central']);
        $this->assertSame('BC rejected completion', $response->json('msg'));
        $response->assertJsonFragment(['business_central_notice' => 'Sale was not completed in POS.']);
        $this->assertTrue((bool) $sale->fresh()->is_suspend);
        Http::assertSentCount(1);
    }

    public function test_customer_sync_updates_the_legacy_number_after_a_bc_customer_rename(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('CUSTOMER-RENUMBER');
        Http::fake([
            '*customers*' => Http::response(['value' => [[
                'id' => 'bc-customer-id', 'number' => 'RN', 'displayName' => 'Rongai Cash Sale',
                'phoneNumber' => '-', 'blocked' => '_x0020_',
            ]]]),
            '*posCustomerLocations*' => Http::response(['value' => []]),
            '*paymentTerms*' => Http::response(['value' => []]),
        ]);
        $this->assertSame(1, app(BusinessCentralSyncService::class)->syncCustomers());
        $this->assertDatabaseHas('contacts', [
            'id' => $sale->contact_id, 'contact_id' => 'RN', 'custom_field1' => 'RN',
            'name' => 'Rongai Cash Sale',
        ]);
        $this->assertDatabaseHas('business_central_mappings', [
            'business_id' => $business->id, 'entity_type' => 'customer',
            'local_id' => $sale->contact_id, 'bc_number' => 'RN', 'status' => 'synced',
        ]);
        $this->assertSame(1, Contact::where('business_id', $business->id)->count());
    }

    public function test_customer_sync_never_overwrites_the_default_walk_in_customer(): void
    {
        $business = $this->configureIntegration();
        $walkInCustomer = Contact::create([
            'business_id' => $business->id,
            'type' => 'customer',
            'name' => 'Walk-In Customer',
            'mobile' => '-',
            'created_by' => $business->owner_id,
            'contact_status' => 'active',
            'is_default' => 1,
            'contact_id' => 'CO0001',
            'custom_field1' => 'CUS001',
        ]);
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/customers*' => Http::response([
                'value' => [[
                    'id' => 'customer-id',
                    'number' => 'CUS001',
                    'displayName' => 'Imported Customer',
                    'taxRegistrationNumber' => 'A012345678Z',
                    'creditLimit' => 150000,
                    'paymentTermsId' => 'term-30d',
                    'balanceDue' => 2500.75,
                    'blocked' => '_x0020_',
                ]],
            ]),
            'https://bc.test/BC240/api/v2.0/companies(company-id)/paymentTerms*' => Http::response([
                'value' => [[
                    'id' => 'term-30d',
                    'code' => '30D',
                    'dueDateCalculation' => '30D',
                ]],
            ]),
        ]);

        $this->assertSame(1, app(BusinessCentralSyncService::class)->syncCustomers());

        $this->assertDatabaseHas('contacts', [
            'id' => $walkInCustomer->id,
            'contact_id' => 'CO0001',
            'name' => 'Walk-In Customer',
            'is_default' => 1,
        ]);
        $this->assertDatabaseHas('contacts', [
            'business_id' => $business->id,
            'contact_id' => 'CUS001',
            'name' => 'Imported Customer',
            'is_default' => 0,
            'contact_status' => 'active',
            'tax_number' => 'A012345678Z',
            'credit_limit' => 150000,
            'pay_term_number' => 30,
            'pay_term_type' => 'days',
            'bc_balance_due' => 2500.75,
        ]);
        $this->assertSame(2, Contact::where('business_id', $business->id)->count());

        $importedContact = Contact::where('business_id', $business->id)
            ->where('contact_id', 'CUS001')
            ->firstOrFail();
        $transactionUtil = app(\App\Utils\TransactionUtil::class);
        $this->assertSame(2500.75, (float) $transactionUtil->getContactDue($importedContact->id, $business->id));

        // Disabled integration must stop overriding the POS-computed due.
        $balanceDueProbe = new class extends \App\Utils\Util
        {
            public function bcBalanceDue($contactId, $businessId): ?float
            {
                return $this->getBusinessCentralBalanceDue($contactId, $businessId);
            }
        };
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->assertNull($balanceDueProbe->bcBalanceDue($importedContact->id, $business->id));
    }

    public function test_inventory_sync_creates_and_reconciles_a_sellable_purchase_layer(): void
    {
        $business = $this->configureIntegration();
        $invoiceLayout = InvoiceLayout::create([
            'name' => 'Default Layout',
            'business_id' => $business->id,
        ]);
        $invoiceScheme = InvoiceScheme::create([
            'business_id' => $business->id,
            'name' => 'Default Scheme',
            'scheme_type' => 'blank',
            'start_number' => 1,
            'invoice_count' => 0,
            'total_digits' => 4,
            'is_default' => true,
        ]);
        $locationId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id,
            'name' => 'Main Branch',
            'country' => 'Kenya',
            'state' => 'Nairobi',
            'city' => 'Nairobi',
            'zip_code' => '00100',
            'invoice_scheme_id' => $invoiceScheme->id,
            'invoice_layout_id' => $invoiceLayout->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = DB::table('units')->insertGetId([
            'business_id' => $business->id,
            'actual_name' => 'Pieces',
            'short_name' => 'PCS',
            'allow_decimal' => true,
            'created_by' => $business->owner_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $product = Product::create([
            'business_id' => $business->id,
            'unit_id' => $unitId,
            'name' => 'BC Item',
            'sku' => 'ITM00038',
            'type' => 'single',
            'tax_type' => 'exclusive',
            'barcode_type' => 'C128',
            'enable_stock' => true,
            'created_by' => $business->owner_id,
        ]);
        $productVariation = ProductVariation::create([
            'product_id' => $product->id,
            'name' => 'DUMMY',
            'is_dummy' => true,
        ]);
        $variation = Variation::create([
            'product_id' => $product->id,
            'product_variation_id' => $productVariation->id,
            'name' => 'DUMMY',
            'sub_sku' => 'ITM00038',
            'default_purchase_price' => 10,
            'dpp_inc_tax' => 10,
            'default_sell_price' => 15,
            'sell_price_inc_tax' => 15,
        ]);
        BusinessCentralMapping::create([
            'business_id' => $business->id,
            'entity_type' => 'product',
            'local_id' => $product->id,
            'bc_id' => 'bc-item-id',
            'bc_number' => 'ITM00038',
            'status' => 'synced',
        ]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id,
            'pos_location_id' => $locationId,
            'bc_location_code' => 'HQ',
            'bc_location_id' => 'bc-location-id',
            'enabled' => true,
        ]);
        AdminSetting::first()->update([
            'business_central_inventory_url' => 'https://bc.test/odata/inventory',
        ]);
        Http::fake([
            'https://bc.test/odata/inventory*' => Http::sequence()
                ->push([
                    'value' => [[
                        'itemNumber' => 'ITM00038',
                        'locationCode' => 'HQ',
                        'remainingQuantity' => 10,
                    ]],
                ])
                ->push([
                    'value' => [[
                        'itemNumber' => 'ITM00038',
                        'locationCode' => 'HQ',
                        'remainingQuantity' => 8,
                    ]],
                ]),
        ]);

        app(BusinessCentralSyncService::class)->syncInventory();

        $bridge = Transaction::where('opening_stock_product_id', $product->id)
            ->where('location_id', $locationId)
            ->where('additional_notes', 'Business Central inventory bridge')
            ->firstOrFail();
        $this->assertSame('opening_stock', $bridge->type);
        $line = PurchaseLine::where('transaction_id', $bridge->id)->firstOrFail();
        $this->assertSame(10.0, $line->quantity);
        $this->assertDatabaseHas('variation_location_details', [
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'location_id' => $locationId,
            'qty_available' => 10,
        ]);

        $line->update(['quantity_sold' => 4]);
        app(BusinessCentralSyncService::class)->syncInventory();

        $line->refresh();
        $this->assertSame(12.0, $line->quantity);
        $this->assertSame(8.0, $line->quantity_remaining);
    }

    public function test_inventory_sync_preserves_suspended_sale_reservations(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('STOCK-SUSPEND');
        $sale->update(['is_suspend' => 1]);
        $line = $sale->sell_lines->first();
        $line->update(['quantity' => 3, 'bonus_quantity' => 1]);
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'product', 'local_id' => $line->product_id,
            'bc_number' => 'ITM00038', 'status' => 'synced',
        ]);
        BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->delete();
        AdminSetting::first()->update(['business_central_inventory_url' => 'https://bc.test/odata/inventory']);
        Http::fake(['https://bc.test/odata/inventory*' => Http::response([
            'value' => [['itemNumber' => 'ITM00038', 'locationCode' => 'HQ', 'remainingQuantity' => 10]],
        ])]);
        $service = app(BusinessCentralSyncService::class);
        $service->syncInventory();
        $this->assertDatabaseHas('variation_location_details', [
            'variation_id' => $line->variation_id, 'location_id' => $sale->location_id, 'qty_available' => 6,
        ]);
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'status' => 'synced', 'bc_id' => 'previously-posted',
        ]);
        $service->syncInventory();
        $this->assertDatabaseHas('variation_location_details', [
            'variation_id' => $line->variation_id, 'location_id' => $sale->location_id, 'qty_available' => 10,
        ]);
    }

    public function test_inventory_sync_commits_each_item_atomically_and_recovers_after_failure(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('STOCK-ATOMIC');
        $first = $sale->sell_lines()->firstOrFail()->product;
        $second = Product::create([
            'business_id' => $business->id, 'unit_id' => $first->unit_id, 'name' => 'Second Item',
            'sku' => 'SECOND', 'type' => 'single', 'tax_type' => 'exclusive', 'barcode_type' => 'C128',
            'enable_stock' => true, 'created_by' => $business->owner_id,
        ]);
        $productVariation = ProductVariation::create(['product_id' => $second->id, 'name' => 'DUMMY', 'is_dummy' => true]);
        $variation = Variation::create([
            'product_id' => $second->id, 'product_variation_id' => $productVariation->id, 'name' => 'DUMMY',
            'sub_sku' => 'SECOND', 'default_purchase_price' => 10, 'dpp_inc_tax' => 10,
            'default_sell_price' => 15, 'sell_price_inc_tax' => 15,
        ]);
        foreach ([$first, $second] as $product) {
            BusinessCentralMapping::create([
                'business_id' => $business->id, 'entity_type' => 'product', 'local_id' => $product->id,
                'bc_number' => $product->sku, 'status' => 'synced',
            ]);
        }
        AdminSetting::first()->update(['business_central_inventory_url' => 'https://bc.test/odata/inventory']);
        Http::fake(['https://bc.test/odata/inventory*' => Http::response(['value' => [
            ['itemNumber' => 'ITM00038', 'locationCode' => 'HQ', 'remainingQuantity' => 10],
            ['itemNumber' => 'SECOND', 'locationCode' => 'HQ', 'remainingQuantity' => 8],
        ]])]);

        $service = new class(app(ProductUtil::class), $second->id) extends BusinessCentralSyncService
        {
            public function __construct(ProductUtil $products, private int $failingProductId)
            {
                parent::__construct($products);
            }

            protected function ensureInventoryPurchaseLayer(Product $product, $variation, int $locationId, float $inventory, int $creatorId): void
            {
                parent::ensureInventoryPurchaseLayer($product, $variation, $locationId, $inventory, $creatorId);
                if ($product->id === $this->failingProductId) {
                    throw new \RuntimeException('Simulated inventory failure');
                }
            }
        };
        try {
            $service->syncInventory();
            $this->fail('The inventory failure must be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated inventory failure', $exception->getMessage());
        }
        $this->assertDatabaseHas('variation_location_details', [
            'product_id' => $first->id, 'location_id' => $sale->location_id, 'qty_available' => 10,
        ]);
        $this->assertDatabaseHas('transactions', [
            'opening_stock_product_id' => $first->id, 'additional_notes' => 'Business Central inventory bridge',
        ]);
        $this->assertDatabaseMissing('variation_location_details', [
            'product_id' => $second->id, 'location_id' => $sale->location_id,
        ]);
        $this->assertDatabaseMissing('transactions', [
            'opening_stock_product_id' => $second->id, 'additional_notes' => 'Business Central inventory bridge',
        ]);
        $mapping = BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)->firstOrFail();
        $this->assertSame('Simulated inventory failure', $mapping->last_error);
        $this->assertNull($mapping->last_inventory_sync_at);

        $this->assertSame(2, app(BusinessCentralSyncService::class)->syncInventory());
        $this->assertDatabaseHas('variation_location_details', [
            'variation_id' => $variation->id, 'location_id' => $sale->location_id, 'qty_available' => 8,
        ]);
        $this->assertDatabaseHas('transactions', [
            'opening_stock_product_id' => $second->id, 'additional_notes' => 'Business Central inventory bridge',
        ]);
        $this->assertNull($mapping->fresh()->last_error);
        $this->assertNotNull($mapping->fresh()->last_inventory_sync_at);
    }

    public function test_it_imports_bc_vendors_as_pos_suppliers(): void
    {
        $business = $this->configureIntegration();

        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/vendors*' => Http::response([
                'value' => [[
                    'id' => 'vendor-id',
                    'number' => 'V0001',
                    'displayName' => 'Medical Supplies Ltd',
                    'addressLine1' => 'Industrial Road',
                    'city' => 'Nairobi',
                    'country' => 'KE',
                    'phoneNumber' => '0711000000',
                    'email' => 'vendor@example.test',
                    'taxRegistrationNumber' => 'P111111111A',
                    'balance' => 7800.5,
                    'blocked' => false,
                ]],
            ]),
        ]);

        $count = app(BusinessCentralSyncService::class)->syncVendors();

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('contacts', [
            'business_id' => $business->id,
            'type' => 'supplier',
            'contact_id' => 'V0001',
            'supplier_business_name' => 'Medical Supplies Ltd',
            'contact_status' => 'active',
            'tax_number' => 'P111111111A',
            'bc_purchase_balance_due' => 7800.5,
        ]);
        $this->assertDatabaseHas('business_central_mappings', [
            'business_id' => $business->id,
            'entity_type' => 'vendor',
            'bc_id' => 'vendor-id',
            'bc_number' => 'V0001',
            'status' => 'synced',
        ]);
    }

    public function test_it_imports_bc_purchase_invoices_for_suppliers(): void
    {
        $business = $this->configureIntegration();
        $invoiceLayout = InvoiceLayout::create([
            'name' => 'Default Layout',
            'business_id' => $business->id,
        ]);
        $invoiceScheme = InvoiceScheme::create([
            'business_id' => $business->id,
            'name' => 'Default Scheme',
            'scheme_type' => 'blank',
            'start_number' => 1,
            'invoice_count' => 0,
            'total_digits' => 4,
            'is_default' => true,
        ]);
        $locationId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id,
            'name' => 'Main Branch',
            'country' => 'Kenya',
            'state' => 'Nairobi',
            'city' => 'Nairobi',
            'zip_code' => '00100',
            'invoice_scheme_id' => $invoiceScheme->id,
            'invoice_layout_id' => $invoiceLayout->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id,
            'pos_location_id' => $locationId,
            'bc_location_code' => 'HQ',
            'bc_location_id' => 'bc-location-id',
            'enabled' => true,
        ]);
        $supplier = Contact::create([
            'business_id' => $business->id,
            'type' => 'supplier',
            'name' => 'Medical Supplies Ltd',
            'supplier_business_name' => 'Medical Supplies Ltd',
            'contact_id' => 'V0001',
            'mobile' => '-',
            'created_by' => $business->owner_id,
        ]);
        BusinessCentralMapping::create([
            'business_id' => $business->id,
            'entity_type' => 'vendor',
            'local_id' => $supplier->id,
            'bc_id' => 'vendor-id',
            'bc_number' => 'V0001',
            'status' => 'synced',
        ]);
        $unitId = DB::table('units')->insertGetId([
            'business_id' => $business->id,
            'actual_name' => 'Pieces',
            'short_name' => 'PCS',
            'allow_decimal' => true,
            'created_by' => $business->owner_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $product = Product::create([
            'business_id' => $business->id,
            'unit_id' => $unitId,
            'name' => 'BC Item',
            'sku' => 'ITM00038',
            'type' => 'single',
            'tax_type' => 'exclusive',
            'barcode_type' => 'C128',
            'enable_stock' => true,
            'created_by' => $business->owner_id,
        ]);
        $productVariation = ProductVariation::create([
            'product_id' => $product->id,
            'name' => 'DUMMY',
            'is_dummy' => true,
        ]);
        $variation = Variation::create([
            'product_id' => $product->id,
            'product_variation_id' => $productVariation->id,
            'name' => 'DUMMY',
            'sub_sku' => 'ITM00038',
            'default_purchase_price' => 10,
            'dpp_inc_tax' => 10,
            'default_sell_price' => 15,
            'sell_price_inc_tax' => 15,
        ]);
        BusinessCentralMapping::create([
            'business_id' => $business->id,
            'entity_type' => 'product',
            'local_id' => $product->id,
            'bc_id' => 'bc-item-id',
            'bc_number' => 'ITM00038',
            'status' => 'synced',
        ]);

        $invoiceResponse = [
            'value' => [[
                'id' => 'purchase-invoice-id',
                'number' => 'PINV001',
                'vendorId' => 'vendor-id',
                'vendorNumber' => 'V0001',
                'invoiceDate' => '2026-11-10',
                'postingDate' => '2026-11-10',
                'status' => 'Open',
                'totalAmountExcludingTax' => 1100,
                'totalAmountIncludingTax' => 1276,
                'totalTaxAmount' => 176,
            ]],
        ];
        $invoiceLinesResponse = [
            'value' => [[
                'lineType' => 'Item',
                'lineObjectNumber' => 'ITM00038',
                'quantity' => 100,
                'unitOfMeasureCode' => 'PCS',
                'amountExcludingTax' => 1100,
                'amountIncludingTax' => 1276,
                'locationId' => 'bc-location-id',
            ]],
        ];
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/purchaseInvoices(purchase-invoice-id)/purchaseInvoiceLines*' => Http::response($invoiceLinesResponse),
            'https://bc.test/BC240/api/v2.0/companies(company-id)/purchaseInvoices*' => Http::response($invoiceResponse),
        ]);

        $service = app(BusinessCentralSyncService::class);
        $this->assertSame(1, $service->syncPurchaseInvoices());

        $transaction = Transaction::where('business_id', $business->id)
            ->where('type', 'purchase')
            ->where('ref_no', 'PINV001')
            ->firstOrFail();
        $this->assertSame('received', $transaction->status);
        $this->assertSame('due', $transaction->payment_status);
        $this->assertSame($supplier->id, (int) $transaction->contact_id);
        $this->assertSame($locationId, (int) $transaction->location_id);
        $this->assertSame(1276.0, (float) $transaction->final_total);
        $this->assertDatabaseHas('purchase_lines', [
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => 100,
            'purchase_price' => 11,
        ]);
        $this->assertDatabaseHas('business_central_mappings', [
            'business_id' => $business->id,
            'entity_type' => 'purchase_invoice',
            'bc_id' => 'purchase-invoice-id',
            'bc_number' => 'PINV001',
            'status' => 'synced',
        ]);

        AdminSetting::first()->update([
            'business_central_inventory_url' => 'https://bc.test/odata/inventory',
        ]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'https://bc.test/odata/inventory*' => Http::response([
                'value' => [[
                    'itemNumber' => 'ITM00038',
                    'locationCode' => 'HQ',
                    'remainingQuantity' => 100,
                ]],
            ]),
        ]);

        $service = app(BusinessCentralSyncService::class);
        $service->syncInventory();

        $this->assertDatabaseHas('variation_location_details', [
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'location_id' => $locationId,
            'qty_available' => 100,
        ]);
        $this->assertSame(0, Transaction::where('business_id', $business->id)
            ->where('type', 'opening_stock')
            ->where('additional_notes', 'Business Central inventory bridge')
            ->count());

        // Re-syncing a now-paid invoice settles it without duplicating the purchase.
        $paidInvoiceResponse = $invoiceResponse;
        $paidInvoiceResponse['value'][0]['status'] = 'Paid';
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/purchaseInvoices*' => Http::response($paidInvoiceResponse),
        ]);
        $this->assertSame(1, $service->syncPurchaseInvoices());

        $this->assertSame(1, Transaction::where('business_id', $business->id)->where('type', 'purchase')->count());
        $this->assertSame('paid', $transaction->fresh()->payment_status);
        $this->assertDatabaseHas('transaction_payments', [
            'transaction_id' => $transaction->id,
            'amount' => 1276,
            'note' => 'Paid in Business Central',
        ]);
    }

    public function test_item_sync_imports_bc_units_for_the_pos_selector(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_inventory_url' => 'https://bc.test/BC240/api/bremac/pos/v1.0/companies({company_id})/posInventoryEntries',
        ]);
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => Http::response([
                'value' => [[
                    'id' => 'bc-item-id',
                    'number' => 'ITM00038',
                    'displayName' => 'BC Item',
                    'baseUnitOfMeasureCode' => 'PCS',
                    'unitPrice' => 6.05,
                    'unitCost' => 5.50,
                    'blocked' => false,
                ]],
            ]),
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posItemUnits*' => Http::response([
                'value' => [
                    [
                        'id' => 'pcs-id',
                        'itemNumber' => 'ITM00038',
                        'code' => 'PCS',
                        'qtyPerUnitOfMeasure' => 1,
                    ],
                    [
                        'id' => 'whl-id',
                        'itemNumber' => 'ITM00038',
                        'code' => 'WHL',
                        'qtyPerUnitOfMeasure' => 100,
                    ],
                ],
            ]),
        ]);

        $this->assertSame(1, app(BusinessCentralSyncService::class)->syncItems());

        $product = Product::where('business_id', $business->id)->where('sku', 'ITM00038')->firstOrFail();
        $this->assertFalse($product->is_inactive);
        $wholesaleUnit = Unit::where('business_id', $business->id)->where('short_name', 'WHL')->firstOrFail();
        $this->assertDatabaseHas('product_unit_conversions', [
            'business_id' => $business->id,
            'product_id' => $product->id,
            'unit_id' => $wholesaleUnit->id,
            'qty_per_base' => 100,
        ]);
        $this->assertSame(
            100.0,
            ProductUnitConversion::where('product_id', $product->id)
                ->where('unit_id', $wholesaleUnit->id)
                ->value('qty_per_base')
        );
        $subUnits = app(\App\Utils\ProductUtil::class)->getSubUnits(
            $business->id,
            $product->unit_id,
            false,
            $product->id
        );
        $this->assertArrayHasKey($wholesaleUnit->id, $subUnits);
        $this->assertSame(100.0, $subUnits[$wholesaleUnit->id]['multiplier']);
    }

    public function test_barcode_sync_reconciles_changes_and_rejects_bad_bc_data(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('BARCODE-FIXTURE');
        $product = $sale->sell_lines()->firstOrFail()->product;
        BusinessCentralMapping::create([
            'business_id' => $business->id,
            'entity_type' => 'product',
            'local_id' => $product->id,
            'bc_number' => 'ITM00038',
            'status' => 'synced',
        ]);
        AdminSetting::first()->update(['business_central_item_barcodes_enabled' => true]);
        $rows = [['id' => 'item-id', 'number' => 'ITM00038', 'barCodeNo' => '000123']];
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => Http::response(['value' => []]),
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posItemBarcodes*' => function () use (&$rows) {
                return Http::response(['value' => $rows]);
            },
        ]);
        $service = app(BusinessCentralSyncService::class);
        $this->assertSame(0, $service->syncItems());
        $this->assertSame('000123', $product->fresh()->bc_barcode);
        $this->assertSame('ITM00038', $product->fresh()->sku);
        $this->assertSame('ITM00038', $product->variations()->first()->sub_sku);

        $rows[0]['barCodeNo'] = '000456';
        $service->syncItems();
        $this->assertSame('000456', $product->fresh()->bc_barcode);
        $rows[0]['barCodeNo'] = '';
        $service->syncItems();
        $this->assertNull($product->fresh()->bc_barcode);

        $rows = [
            ['number' => 'ITM00038', 'barCodeNo' => 'DUPLICATE'],
            ['number' => 'ITM00039', 'barCodeNo' => 'duplicate'],
        ];
        try {
            $service->syncItems();
            $this->fail('Duplicate BC barcodes must fail synchronization.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Duplicate Business Central barcode', $exception->getMessage());
        }
        $this->assertNull($product->fresh()->bc_barcode);
        $rows = [['number' => 'ITM00038']];
        try {
            $service->syncItems();
            $this->fail('Missing barcode field must fail synchronization.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('invalid item barcode', $exception->getMessage());
        }
    }

    public function test_new_bc_items_receive_barcode_and_an_unavailable_endpoint_fails_without_erasing_it(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_item_barcodes_enabled' => true]);
        $endpointAvailable = true;
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => Http::response([
                'value' => [[
                    'id' => 'bc-item-id', 'number' => 'ITEM1', 'displayName' => 'Item 1',
                    'baseUnitOfMeasureCode' => 'PCS', 'unitPrice' => 10, 'unitCost' => 5, 'blocked' => false,
                ]],
            ]),
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posItemUnits*' => Http::response(['value' => []]),
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posItemBarcodes*' => function () use (&$endpointAvailable) {
                return $endpointAvailable
                    ? Http::response(['value' => [['id' => 'bc-item-id', 'number' => 'ITEM1', 'barCodeNo' => '000123']]])
                    : Http::response('Not Found', 404);
            },
        ]);
        $service = app(BusinessCentralSyncService::class);
        $this->assertSame(1, $service->syncItems());
        $product = Product::where('business_id', $business->id)->where('sku', 'ITEM1')->firstOrFail();
        $this->assertSame('000123', $product->bc_barcode);
        $this->assertSame('ITEM1', $product->variations()->first()->sub_sku);

        $endpointAvailable = false;
        try {
            $service->syncItems();
            $this->fail('A missing barcode endpoint must fail synchronization.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('posItemBarcodes', $exception->getMessage());
        }
        $this->assertSame('000123', $product->fresh()->bc_barcode);
    }

    public function test_scanned_bc_barcode_respects_conflicts_business_location_and_opt_in(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('SCAN-FIXTURE');
        $line = $sale->sell_lines()->firstOrFail();
        $product = $line->product;
        $product->update(['bc_barcode' => '000123']);
        $product->product_locations()->attach($sale->location_id);
        $owner = User::findOrFail($business->owner_id);
        AdminSetting::first()->update(['business_central_item_barcodes_enabled' => true]);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-bc-barcode-search',
            [\App\Http\Controllers\ProductController::class, 'getProducts']
        );
        $this->actingAs($owner)->withSession([
            'user.business_id' => $business->id,
            'business' => ['quantity_precision' => 2],
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ])->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $url = 'http://localhost/test-bc-barcode-search?bc_barcode_lookup=1&term=000123&location_id='.$sale->location_id;
        $this->getJson($url)->assertStatus(403);
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        $this->getJson($url)->assertOk()->assertJsonPath('found', true)
            ->assertJsonPath('item.variation_id', $line->variation_id);
        $this->getJson($url.'&weighing_barcode_lookup=1')->assertOk()->assertJsonPath('item.variation_id', $line->variation_id);
        $this->getJson(str_replace('000123', '123', $url))->assertOk()->assertJsonPath('found', false);
        $searchUrl = 'http://localhost/test-bc-barcode-search?term=000123&location_id='.$sale->location_id.'&search_fields[]=name&search_fields[]=sku&not_for_selling=0';
        $this->getJson($searchUrl)->assertOk()->assertJsonPath('0.variation_id', $line->variation_id);

        $conflict = Product::create([
            'business_id' => $business->id, 'unit_id' => $product->unit_id,
            'name' => 'Conflicting SKU', 'sku' => '000123', 'type' => 'single',
            'tax_type' => 'exclusive', 'barcode_type' => 'C128', 'created_by' => $business->owner_id,
        ]);
        $this->getJson($url)->assertStatus(409);
        $this->getJson($url.'&weighing_barcode_lookup=1')->assertStatus(409);
        $conflict->update(['sku' => 'OTHER', 'bc_barcode' => '000123']);
        $this->getJson($url)->assertStatus(409);
        $conflict->update(['bc_barcode' => null]);
        $conflictVariation = ProductVariation::create([
            'product_id' => $conflict->id, 'name' => 'DUMMY', 'is_dummy' => true,
        ]);
        Variation::create([
            'product_id' => $conflict->id, 'product_variation_id' => $conflictVariation->id,
            'name' => 'DUMMY', 'sub_sku' => '000123',
            'default_purchase_price' => 1, 'dpp_inc_tax' => 1,
            'default_sell_price' => 1, 'sell_price_inc_tax' => 1,
        ]);
        $this->getJson($url)->assertStatus(409);
        $conflict->variations()->update(['sub_sku' => 'OTHER']);
        $product->product_locations()->detach($sale->location_id);
        $this->getJson($url)->assertStatus(422);
        AdminSetting::first()->update(['business_central_item_barcodes_enabled' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('found', false);
        $product->product_locations()->attach($sale->location_id);
        $this->getJson($searchUrl)->assertOk()->assertExactJson([]);
    }

    public function test_ean13_scale_scans_extract_quantity_while_ordinary_barcodes_stay_unchanged(): void
    {
        [$business, $sale, $line, $url] = $this->createScaleBarcodeFixture();
        $this->getJson($url)->assertOk()->assertJsonPath('found', true)
            ->assertJsonPath('item.variation_id', $line->variation_id)->assertJsonPath('quantity', 25);
        $product = $line->product;
        $product->update(['sku' => '2110011000253', 'barcode_type' => 'C128']);
        Variation::findOrFail($line->variation_id)->update(['sub_sku' => '2110011000253']);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('item.variation_id', $line->variation_id);
        $this->assertArrayNotHasKey('quantity', $response->json());
        $business->update(['pos_settings' => json_encode(['enable_weighing_scale' => 0])]);
        $this->getJson($url)->assertOk()->assertExactJson(['found' => false]);
    }

    public function test_variable_scale_labels_find_the_same_prefixed_item_with_each_labels_quantity(): void
    {
        [$business, $sale, $line, $url] = $this->createScaleBarcodeFixture();
        $settings = $business->weighing_scale_setting;
        $settings['product_sku_prefix'] = 'ITM';
        $business->update(['weighing_scale_setting' => $settings]);
        $line->product->update(['sku' => 'ITM10011', 'bc_barcode' => '2110011000253']);
        Variation::findOrFail($line->variation_id)->update(['sub_sku' => 'ITM10011']);
        AdminSetting::first()->update([
            'business_central_enabled' => true, 'business_central_item_barcodes_enabled' => true,
        ]);
        foreach (['2110011000253' => 25, '2110011000406' => 40] as $barcode => $quantity) {
            $this->getJson(str_replace('2110011000253', $barcode, $url).'&bc_barcode_lookup=1')->assertOk()
                ->assertJsonPath('found', true)->assertJsonPath('item.variation_id', $line->variation_id)
                ->assertJsonPath('item.sub_sku', 'ITM10011')->assertJsonPath('quantity', $quantity);
        }
        $this->assertSame('ITM10011', $line->product->fresh()->sku);
    }

    public function test_ean13_scale_scans_validate_checksum_layout_product_type_and_location(): void
    {
        [$business, $sale, $line, $url] = $this->createScaleBarcodeFixture();
        $this->getJson(str_replace('2110011000253', '2110011000254', $url))->assertStatus(422)
            ->assertJsonPath('message', __('lang_v1.weighing_ean13_checksum_invalid'));
        $line->product->update(['barcode_type' => 'C128']);
        $this->getJson($url)->assertStatus(422)->assertJsonPath('message', __('lang_v1.sku_not_match', ['sku' => '10011']));
        $line->product->update(['barcode_type' => 'EAN-13']);
        $line->product->product_locations()->detach($sale->location_id);
        $this->getJson($url)->assertStatus(422)->assertJsonPath('message', __('lang_v1.weighing_scan_unavailable'));
        $line->product->product_locations()->attach($sale->location_id);
        $settings = $business->weighing_scale_setting;
        $settings['qty_length_decimal'] = 0;
        $business->update(['weighing_scale_setting' => $settings]);
        $this->getJson($url)->assertStatus(422)->assertJsonPath('message', __('lang_v1.weighing_ean13_layout_invalid'));
        $owner = User::findOrFail($business->owner_id);
        $owner->revokePermissionTo('access_all_locations');
        $this->actingAs($owner);
        $this->getJson($url)->assertStatus(403);
    }

    public function test_scale_total_quantity_digits_follow_the_base_unit_and_allow_custom_lengths(): void
    {
        [$business, $sale, $line, $url] = $this->createScaleBarcodeFixture();
        $settings = array_replace($business->weighing_scale_setting, [
            'quantity_length_includes_decimals' => 1, 'qty_length_decimal' => 2, 'product_sku_prefix' => 'ITM',
        ]);
        $business->update(['weighing_scale_setting' => $settings]);
        $line->product->update(['sku' => 'ITM10011']);
        Variation::findOrFail($line->variation_id)->update(['sub_sku' => 'ITM10011']);
        $line->product->unit->update(['allow_decimal' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('quantity', 25);

        $line->product->update(['sku' => 'ITM10010']);
        Variation::findOrFail($line->variation_id)->update(['sub_sku' => 'ITM10010']);
        $line->product->unit->update(['allow_decimal' => true]);
        foreach (['2110010002104' => 0.210, '2110010008502' => 0.850] as $barcode => $quantity) {
            $this->getJson(str_replace('2110011000253', $barcode, $url))->assertOk()
                ->assertJsonPath('item.variation_id', $line->variation_id)->assertJsonPath('quantity', $quantity);
        }

        $settings['product_sku_length'] = 5;
        $business->update(['weighing_scale_setting' => $settings]);
        $line->product->update(['sku' => 'ITM010010']);
        Variation::findOrFail($line->variation_id)->update(['sub_sku' => 'ITM010010']);
        $this->getJson(str_replace('2110011000253', '21010010008500', $url))->assertOk()
            ->assertJsonPath('item.variation_id', $line->variation_id)->assertJsonPath('quantity', 0.850);
    }

    public function test_ean13_scale_row_preserves_measured_quantity_and_base_unit_not_sale_default(): void
    {
        [$business, $sale, $line] = $this->createScaleBarcodeFixture();
        $settings = $business->weighing_scale_setting;
        $settings['product_sku_prefix'] = 'ITM';
        $business->update(['weighing_scale_setting' => $settings]);
        $line->product->update(['sku' => 'ITM10011']);
        Variation::findOrFail($line->variation_id)->update(['sub_sku' => 'ITM10011']);
        $product = $line->product;
        $caseUnit = Unit::create([
            'business_id' => $business->id, 'actual_name' => 'Case', 'short_name' => 'CASE',
            'allow_decimal' => false, 'created_by' => $business->owner_id,
        ]);
        ProductUnitConversion::create([
            'business_id' => $business->id, 'product_id' => $product->id, 'unit_id' => $caseUnit->id,
            'qty_per_base' => 12, 'is_sale_default' => true,
        ]);
        $util = $this->partialMock(ProductUtil::class);
        $util->shouldReceive('getDetailsFromVariation')->andReturnUsing(fn () => (object) [
            'product_id' => $product->id, 'variation_id' => $line->variation_id, 'unit_id' => $product->unit_id,
            'unit' => $product->unit->short_name, 'unit_allow_decimal' => true,
            'product_name' => $product->name, 'sub_sku' => $product->sku, 'product_type' => 'single',
            'enable_stock' => false, 'enable_sr_no' => false, 'qty_available' => 1000,
            'default_sell_price' => 15, 'sell_price_inc_tax' => 15, 'tax_id' => null, 'warranty_id' => null,
        ]);
        $util->shouldReceive('getProductDiscount')->andReturn(null);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-scale-row/{variation_id}/{location_id}',
            [\App\Http\Controllers\SellPosController::class, 'getProductRow']
        );
        $url = 'http://localhost/test-scale-row/'.$line->variation_id.'/'.$sale->location_id
            .'?product_row=0&weighing_scale_barcode=2110011000253&quantity=1';
        $row = $this->getJson($url)->assertOk()->assertJsonPath('success', true)->json('html_content');
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*value="25(?:\.0+)?"/s', $row);
        $this->assertMatchesRegularExpression('/<option value="'.$product->unit_id.'"[^>]*selected/', $row);
        $this->assertMatchesRegularExpression('/class="base_unit_multiplier"[^>]*value="1(?:\.0+)?"/', $row);

        $settings = $business->weighing_scale_setting;
        $settings['qty_length'] = 1;
        $settings['qty_length_decimal'] = 2;
        $business->update(['weighing_scale_setting' => $settings]);
        // Same label under the explicitly changed layout is 0.025, never 25.3.
        $decimalRow = $this->getJson($url)->assertOk()->assertJsonPath('success', true)->json('html_content');
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*value="0\.025"/s', $decimalRow);
        $this->getJson(str_replace('2110011000253', '2110011000254', $url))->assertOk()
            ->assertJsonPath('success', false)->assertJsonPath('msg', __('lang_v1.weighing_ean13_checksum_invalid'));

        $settings['quantity_length_includes_decimals'] = 1;
        $settings['qty_length'] = 4;
        $business->update(['weighing_scale_setting' => $settings]);
        $product->unit->update(['allow_decimal' => true]);
        $weightRow = $this->getJson($url)->assertOk()->assertJsonPath('success', true)->json('html_content');
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*value="0\.025"/s', $weightRow);
        $product->unit->update(['allow_decimal' => false]);
        $pieceRow = $this->getJson($url)->assertOk()->assertJsonPath('success', true)->json('html_content');
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*value="25(?:\.0+)?"/s', $pieceRow);

        $settings['label_prefix'] = '021';
        $business->update(['weighing_scale_setting' => $settings]);
        $customRow = $this->getJson(str_replace('2110011000253', '02110011000253', $url))
            ->assertOk()->assertJsonPath('success', true)->json('html_content');
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*value="25(?:\.0+)?"/s', $customRow);
    }

    public function test_sale_pages_prefer_available_units_and_keep_the_base_price(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('TEST-UOM');
        $line = $sale->sell_lines()->firstOrFail();
        $product = $line->product;
        $baseUnit = $product->unit;
        $wholesaleUnit = Unit::create([
            'business_id' => $business->id,
            'actual_name' => 'Wholesale',
            'short_name' => 'WHL',
            'allow_decimal' => false,
            'created_by' => $business->owner_id,
        ]);
        ProductUnitConversion::create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'unit_id' => $wholesaleUnit->id,
            'qty_per_base' => 100,
            'is_sale_default' => true,
        ]);
        $business->update(['common_settings' => [
            'default_direct_sale_unit_id' => $wholesaleUnit->id,
            'default_pos_sale_unit_id' => $baseUnit->id,
        ]]);

        $productUtil = $this->partialMock(ProductUtil::class);
        $details = (object) [
            'product_id' => $product->id,
            'variation_id' => $line->variation_id,
            'unit_id' => $baseUnit->id,
            'unit' => $baseUnit->short_name,
            'unit_allow_decimal' => $baseUnit->allow_decimal,
            'product_name' => $product->name,
            'sub_sku' => $product->sku,
            'product_type' => 'single',
            'enable_stock' => false,
            'enable_sr_no' => false,
            'qty_available' => 1000,
            'default_sell_price' => 15,
            'sell_price_inc_tax' => 15,
            'tax_id' => null,
            'warranty_id' => null,
        ];
        $productUtil->shouldReceive('getDetailsFromVariation')->andReturn($details);
        $productUtil->shouldReceive('getProductDiscount')->andReturn(null);

        \Log::shouldReceive('emergency')->andReturnUsing(function ($message) {
            throw new \RuntimeException($message);
        });
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-sale-unit-row/{variation_id}/{location_id}',
            [\App\Http\Controllers\SellPosController::class, 'getProductRow']
        );
        $this->withoutExceptionHandling()->actingAs(User::findOrFail($business->owner_id));
        $this->withSession([
            'user.business_id' => $business->id,
            'business' => ['common_settings' => [], 'quantity_precision' => 2],
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ]);
        $url = 'http://localhost/test-sale-unit-row/'.$line->variation_id.'/'.$sale->location_id;

        $direct = $this->getJson($url.'?'.http_build_query([
            'product_row' => 0,
            'is_direct_sell' => 'true',
            'default_sale_unit_page' => 'direct',
        ]))->assertOk()->json('html_content');
        $this->assertMatchesRegularExpression('/<option value="'.$wholesaleUnit->id.'"[^>]*selected/', $direct);
        $this->assertMatchesRegularExpression('/class="hidden_base_unit_sell_price" value="15(?:\.0+)?"/', $direct);
        $this->assertMatchesRegularExpression('/class="base_unit_multiplier"[^>]*value="100(?:\.0+)?"/', $direct);
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*data-decimal=0[^>]*data-rule-abs_digit="true"/s', $direct);

        $pos = $this->getJson($url.'?'.http_build_query([
            'product_row' => 0,
            'is_direct_sell' => 'false',
            'default_sale_unit_page' => 'pos',
        ]))->assertOk()->json('html_content');
        $this->assertMatchesRegularExpression('/<option value="'.$baseUnit->id.'"[^>]*selected/', $pos);
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*data-decimal=1/s', $pos);
        $this->assertDoesNotMatchRegularExpression('/class="form-control pos_quantity[^>]*data-rule-abs_digit/s', $pos);

        ProductUnitConversion::where('product_id', $product->id)->update(['is_sale_default' => false]);
        $baseConversion = ProductUnitConversion::create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'unit_id' => $baseUnit->id,
            'qty_per_base' => 1,
            'is_sale_default' => true,
        ]);
        $draft = $this->getJson($url.'?'.http_build_query([
            'product_row' => 0,
            'is_direct_sell' => 'true',
            'is_draft' => 'true',
            'default_sale_unit_page' => 'direct',
        ]))->assertOk()->json('html_content');
        $this->assertMatchesRegularExpression('/<option value="'.$baseUnit->id.'"[^>]*selected/', $draft);

        $baseConversion->update(['is_sale_default' => false]);
        ProductUnitConversion::where('product_id', $product->id)->where('unit_id', $wholesaleUnit->id)
            ->update(['is_sale_default' => true]);
        $existing = $this->getJson($url.'?'.http_build_query([
            'product_row' => 0,
            'is_direct_sell' => 'false',
        ]))->assertOk()->json('html_content');
        $this->assertMatchesRegularExpression('/<option value="'.$wholesaleUnit->id.'"[^>]*selected/', $existing);

        $product->unit_conversions()->where('unit_id', $wholesaleUnit->id)->delete();
        $fallback = $this->getJson($url.'?'.http_build_query([
            'product_row' => 0,
            'is_direct_sell' => 'true',
            'default_sale_unit_page' => 'direct',
        ]))->assertOk()->json('html_content');
        $this->assertStringNotContainsString('value="'.$wholesaleUnit->id.'"', $fallback);
        $this->assertStringContainsString('value="'.$baseUnit->id.'"', $fallback);

        $baseConversion->delete();
        $product->update(['sub_unit_ids' => [$wholesaleUnit->id]]);
        $withoutSelector = $this->getJson($url.'?product_row=0')->assertOk()->json('html_content');
        $this->assertStringNotContainsString('class="form-control input-sm sub_unit"', $withoutSelector);
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*data-decimal=1/s', $withoutSelector);
        $details->unit_allow_decimal = false;
        $wholeFallback = $this->getJson($url.'?product_row=0')->assertOk()->json('html_content');
        $this->assertMatchesRegularExpression('/class="form-control pos_quantity[^>]*data-decimal=0[^>]*data-rule-abs_digit="true"/s', $wholeFallback);
    }

    public function test_pos_product_row_reports_zero_stock_without_masking_missing_products(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('STOCK-FIXTURE');
        $line = $sale->sell_lines()->firstOrFail();
        $owner = User::findOrFail($business->owner_id);
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-pos-stock-row/{variation_id}/{location_id}',
            [\App\Http\Controllers\SellPosController::class, 'getProductRow']
        );
        $this->actingAs($owner)->withSession([
            'user.business_id' => $business->id,
            'business' => ['common_settings' => [], 'quantity_precision' => 2],
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ]);
        $url = 'http://localhost/test-pos-stock-row/'.$line->variation_id.'/'.$sale->location_id;
        $message = __('lang_v1.item_out_of_stock').'. '
            .__('validation.custom-messages.quantity_not_available', ['qty' => '0.00', 'unit' => 'PCS']);

        $this->getJson($url.'?product_row=0')
            ->assertOk()->assertJson(['success' => false, 'msg' => $message]);

        $stock = \App\VariationLocationDetails::create([
            'product_id' => $line->product_id,
            'product_variation_id' => $line->variations->product_variation_id,
            'variation_id' => $line->variation_id,
            'location_id' => $sale->location_id,
            'qty_available' => 0,
        ]);
        $this->getJson($url.'?product_row=0')
            ->assertOk()->assertJson(['success' => false, 'msg' => $message]);

        $main = DB::table('business_locations')->where('id', $sale->location_id)->first();
        $otherId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id, 'name' => 'Other branch', 'country' => 'Kenya',
            'state' => 'Nairobi', 'city' => 'Nairobi', 'zip_code' => '00100',
            'invoice_scheme_id' => $main->invoice_scheme_id, 'invoice_layout_id' => $main->invoice_layout_id,
            'is_active' => true,
        ]);
        \App\VariationLocationDetails::create([
            'product_id' => $line->product_id,
            'product_variation_id' => $line->variations->product_variation_id,
            'variation_id' => $line->variation_id,
            'location_id' => $otherId,
            'qty_available' => 5,
        ]);
        $this->getJson($url.'?product_row=0')
            ->assertOk()->assertJson(['success' => false, 'msg' => $message]);
        $this->getJson('http://localhost/test-pos-stock-row/'.$line->variation_id.'/'.$otherId.'?product_row=0')
            ->assertOk()->assertJson(['success' => true]);

        $stock->update(['qty_available' => -2]);
        $this->getJson($url.'?product_row=0')->assertOk()->assertJson([
            'success' => false,
            'msg' => __('lang_v1.item_out_of_stock').'. '
                .__('validation.custom-messages.quantity_not_available', ['qty' => '-2.00', 'unit' => 'PCS']),
        ]);
        $stock->update(['qty_available' => 0]);

        $this->getJson('http://localhost/test-pos-stock-row/999999/'.$sale->location_id.'?product_row=0')
            ->assertOk()->assertJson(['success' => false, 'msg' => __('lang_v1.some_error_in_input_field')]);
        $this->getJson('http://localhost/test-pos-stock-row/'.$line->variation_id.'/999999?product_row=0')
            ->assertOk()->assertJson(['success' => false, 'msg' => __('lang_v1.some_error_in_input_field')]);

        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->getJson($url.'?product_row=0')
            ->assertOk()->assertJson(['success' => false, 'msg' => $message]);
        $this->getJson($url.'?product_row=0&is_draft=true')
            ->assertOk()->assertJson(['success' => true]);
        $business->update(['pos_settings' => json_encode(['allow_overselling' => 1])]);
        $this->getJson($url.'?product_row=0')
            ->assertOk()->assertJson(['success' => true]);
    }

    public function test_unit_settings_save_page_defaults_and_reject_units_from_another_business(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('TEST-UNIT-SETTINGS');
        $baseUnit = $sale->sell_lines()->firstOrFail()->product->unit;
        $wholesaleUnit = Unit::create([
            'business_id' => $business->id,
            'actual_name' => 'Wholesale',
            'short_name' => 'WHL',
            'allow_decimal' => false,
            'created_by' => $business->owner_id,
        ]);
        $otherBusiness = Business::create([
            'name' => 'Other business',
            'currency_id' => $business->currency_id,
            'owner_id' => $business->owner_id,
            'tax_number_1' => 'P000000000B',
            'tax_label_1' => 'PIN',
            'stop_selling_before' => 0,
            'weighing_scale_setting' => '{}',
        ]);
        $otherUnit = Unit::create([
            'business_id' => $otherBusiness->id,
            'actual_name' => 'Other business unit',
            'short_name' => 'OTHER',
            'allow_decimal' => false,
            'created_by' => $business->owner_id,
        ]);
        $business->update(['common_settings' => ['enable_product_warranty' => 1]]);

        \Illuminate\Support\Facades\Gate::before(function () {
            return true;
        });
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-unit-defaults',
            [\App\Http\Controllers\UnitController::class, 'updateDefaultProductUnits']
        );
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-business-settings',
            [\App\Http\Controllers\BusinessController::class, 'postBusinessSettings']
        );
        $this->actingAs(User::findOrFail($business->owner_id))
            ->withSession(['user.business_id' => $business->id]);

        $this->post('http://localhost/test-unit-defaults', [
            'default_direct_sale_unit_id' => $wholesaleUnit->id,
            'default_pos_sale_unit_id' => $baseUnit->id,
        ])->assertSessionHas('status.success', 1);
        $settings = $business->fresh()->common_settings;
        $this->assertSame($wholesaleUnit->id, $settings['default_direct_sale_unit_id']);
        $this->assertSame($baseUnit->id, $settings['default_pos_sale_unit_id']);
        $this->assertSame(1, $settings['enable_product_warranty']);

        $this->post('http://localhost/test-business-settings', [
            'on_product_expiry' => 'stop_selling',
            'stop_selling_before' => 0,
            'pos_settings' => ['require_pos_supervisor' => 1],
            'custom_labels' => [],
            'common_settings' => ['enable_product_warranty' => 1],
        ])->assertSessionHas('status.success', 1);
        $this->assertTrue($business->fresh()->requiresPosSupervisor());
        $this->post('http://localhost/test-business-settings', [
            'on_product_expiry' => 'stop_selling',
            'stop_selling_before' => 0,
            'pos_settings' => [],
            'custom_labels' => [],
            'common_settings' => ['enable_product_warranty' => 1],
        ])->assertSessionHas('status.success', 1);
        $this->assertFalse($business->fresh()->requiresPosSupervisor());
        $settings = $business->fresh()->common_settings;
        $this->assertSame($wholesaleUnit->id, $settings['default_direct_sale_unit_id']);
        $this->assertSame($baseUnit->id, $settings['default_pos_sale_unit_id']);

        $this->post('http://localhost/test-unit-defaults', [
            'default_direct_sale_unit_id' => $otherUnit->id,
            'default_pos_sale_unit_id' => $baseUnit->id,
        ])->assertSessionHasErrors('default_direct_sale_unit_id');
        $this->assertSame($wholesaleUnit->id, $business->fresh()->common_settings['default_direct_sale_unit_id']);

        $this->post('http://localhost/test-unit-defaults', [
            'default_direct_sale_unit_id' => '',
            'default_pos_sale_unit_id' => '',
        ])->assertSessionHas('status.success', 1);
        $this->assertNull($business->fresh()->common_settings['default_direct_sale_unit_id']);
        $this->assertNull($business->fresh()->common_settings['default_pos_sale_unit_id']);
    }

    public function test_receipt_uses_posted_bc_invoice_layout_only_for_synced_sales(): void
    {
        $business = $this->configureIntegration();

        $controller = app(\App\Http\Controllers\SellPosController::class);
        $resolveUrl = new \ReflectionMethod($controller, 'businessCentralInvoiceUrl');
        $resolveUrl->setAccessible(true);

        // No synced BC invoice yet: printing must keep the POS receipt.
        $this->assertNull($resolveUrl->invoke($controller, $business->id, 4242));

        BusinessCentralMapping::create([
            'business_id' => $business->id,
            'entity_type' => 'sale',
            'local_id' => 4242,
            'bc_id' => 'posted-invoice-guid',
            'bc_number' => 'PSI-0001',
            'status' => 'synced',
        ]);

        $this->assertSame(
            route('sell.printBusinessCentralInvoice', ['transaction_id' => 4242]),
            $resolveUrl->invoke($controller, $business->id, 4242)
        );

        $initial_print_url = $resolveUrl->invoke($controller, $business->id, 4242, true);
        $initial_print_request = \Illuminate\Http\Request::create($initial_print_url);
        $this->assertTrue(\Illuminate\Support\Facades\URL::hasValidSignature($initial_print_request));
        $this->assertSame('1', $initial_print_request->query('initial_print'));
        $this->assertSame('html', $initial_print_request->query('format'));

        // Disabled integration must never route printing through BC.
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->assertNull($resolveUrl->invoke($controller, $business->id, 4242));
    }

    public function test_invoice_report_pdf_renders_through_the_sales_codeunit(): void
    {
        $this->configureIntegration();
        $settings = AdminSetting::first();
        $settings->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
        ]);

        $resultJson = json_encode([
            'success' => true,
            'id' => '956a7092-ece0-f111-a3fc-f403435b034b',
            'number' => 'PSI-0001',
            'pdfBase64' => base64_encode('%PDF-1.7 fake-bc-report'),
        ]);
        Http::fake([
            'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<Soap:Envelope xmlns:Soap="http://schemas.xmlsoap.org/soap/envelope/"><Soap:Body>'
                .'<GetPostedInvoicePdf_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>'.htmlspecialchars($resultJson, ENT_XML1).'</return_value>'
                .'</GetPostedInvoicePdf_Result></Soap:Body></Soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml; charset=utf-8']
            ),
        ]);

        $pdf = (new \App\Services\BusinessCentralClient($settings->fresh()))
            ->salesInvoiceReportPdf('{956A7092-ECE0-F111-A3FC-F403435B034B}');

        $this->assertSame('%PDF-1.7 fake-bc-report', $pdf);

        Http::assertSent(function ($request) {
            return str_contains($request->body(), ':GetPostedInvoicePdf')
                && str_contains($request->body(), '<invoiceId>{956A7092-ECE0-F111-A3FC-F403435B034B}</invoiceId>')
                && $request->header('SOAPAction')[0] === 'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:GetPostedInvoicePdf';
        });

        //A configured report id must render that exact BC report via V2.
        $settings->fresh()->update(['business_central_invoice_report_id' => 50100]);
        (new \App\Services\BusinessCentralClient(AdminSetting::first()))
            ->salesInvoiceReportPdf('{956A7092-ECE0-F111-A3FC-F403435B034B}');

        Http::assertSent(function ($request) {
            return str_contains($request->body(), ':GetPostedInvoicePdfV2')
                && str_contains($request->body(), '<reportId>50100</reportId>')
                && $request->header('SOAPAction')[0] === 'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:GetPostedInvoicePdfV2';
        });

        //With an unregistered report id, BC chooses per customer via V3.
        AdminSetting::first()->update(['business_central_unregistered_invoice_report_id' => 50101]);
        (new \App\Services\BusinessCentralClient(AdminSetting::first()))
            ->salesInvoiceReportPdf('{956A7092-ECE0-F111-A3FC-F403435B034B}');

        Http::assertSent(function ($request) {
            return str_contains($request->body(), ':GetPostedInvoicePdfV3')
                && str_contains($request->body(), '<registeredReportId>50100</registeredReportId>')
                && str_contains($request->body(), '<unregisteredReportId>50101</unregisteredReportId>')
                && $request->header('SOAPAction')[0] === 'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:GetPostedInvoicePdfV3';
        });
    }

    public function test_thermal_receipt_keeps_80mm_width_and_rejects_content_outside_the_roll(): void
    {
        $controller = app(\App\Http\Controllers\SellPosController::class);
        $render = new \ReflectionMethod($controller, 'businessCentralThermalReceiptHtml');
        $render->setAccessible(true);
        $page = tempnam(sys_get_temp_dir(), 'bc-receipt-test');
        try {
            $image = imagecreatetruecolor(1241, 1754);
            $white = imagecolorallocate($image, 255, 255, 255);
            $black = imagecolorallocate($image, 0, 0, 0);
            imagefill($image, 0, 0, $white);
            imagefilledrectangle($image, 24, 120, 400, 699, $black);
            imagepng($image, $page);
            imagedestroy($image);

            $html = $render->invoke($controller, [$page], 150);
            $this->assertStringContainsString('@page { size: auto; margin: 0; }', $html);
            $this->assertStringNotContainsString('@page bc-thermal-receipt', $html);
            preg_match_all('/data:image\\/png;base64,([^"]+)/', $html, $matches);
            $height = 0;
            foreach ($matches[1] as $encoded) {
                $strip = imagecreatefromstring(base64_decode($encoded));
                $this->assertSame(471, imagesx($strip));
                $this->assertLessThanOrEqual(59, imagesy($strip));
                $height += imagesy($strip);
                imagedestroy($strip);
            }
            $this->assertGreaterThan(1, count($matches[1]));
            $this->assertSame(712, $height);

            $image = imagecreatetruecolor(1241, 1754);
            $white = imagecolorallocate($image, 255, 255, 255);
            $black = imagecolorallocate($image, 0, 0, 0);
            imagefill($image, 0, 0, $white);
            imagesetpixel($image, 471, 100, $black);
            imagepng($image, $page);
            imagedestroy($image);
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('content outside 80 mm');
            $render->invoke($controller, [$page], 150);
        } finally {
            unlink($page);
        }
    }

    public function test_bc_identifies_the_report_used_for_receipt_printing(): void
    {
        $this->configureIntegration();
        $settings = AdminSetting::first();
        $settings->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
            'business_central_invoice_report_id' => 50100,
            'business_central_unregistered_invoice_report_id' => 50163,
        ]);
        $reportId = 50163;
        Http::fake(function () use (&$reportId) {
            $result = json_encode([
                'success' => true, 'reportId' => $reportId,
                'pdfBase64' => base64_encode('%PDF-1.7 fake-bc-report'),
            ]);

            return Http::response(
                '<Soap:Envelope xmlns:Soap="http://schemas.xmlsoap.org/soap/envelope/"><Soap:Body>'
                .'<GetPostedInvoicePdfV3_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>'.htmlspecialchars($result, ENT_XML1).'</return_value>'
                .'</GetPostedInvoicePdfV3_Result></Soap:Body></Soap:Envelope>',
                200, ['Content-Type' => 'text/xml']
            );
        });
        $client = new \App\Services\BusinessCentralClient($settings->fresh());
        $selected = null;
        $client->salesInvoiceReportPdf('invoice-id', $selected);
        $this->assertSame(50163, $selected);
        $reportId = 50100;
        $client->salesInvoiceReportPdf('invoice-id', $selected);
        $this->assertSame(50100, $selected);
        $reportId = 12345;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid invoice report ID');
        $client->salesInvoiceReportPdf('invoice-id', $selected);
    }

    public function test_bc_thermal_pdf_conversion_preserves_contrast_at_high_resolution(): void
    {
        $document = new \Dompdf\Dompdf();
        $document->setPaper('A4');
        $document->loadHtml('<style>@page { margin: 0; } body { margin: 0; }</style>'
            .'<div style="width: 20mm; height: 6mm; background: #000"></div>'
            .'<div style="width: 20mm; height: 6mm; background: #808080"></div>');
        $document->render();
        $render = new \ReflectionMethod(\App\Http\Controllers\SellPosController::class, 'businessCentralPdfToPrintableHtml');
        $html = $render->invoke(app(\App\Http\Controllers\SellPosController::class), $document->output(), true);

        preg_match_all('/data:image\\/png;base64,([^"]+)" style="display:block;width:([0-9.]+)mm/', $html, $matches, PREG_SET_ORDER);
        $this->assertNotEmpty($matches);
        $colors = ['black' => 0, 'gray' => 0, 'white' => 0];
        $height = 0;
        foreach ($matches as $match) {
            $strip = imagecreatefromstring(base64_decode($match[1], true));
            $this->assertNotFalse($strip);
            $this->assertGreaterThanOrEqual(290, imagesx($strip) / (float) $match[2] * 25.4);
            $this->assertLessThanOrEqual(80, (float) $match[2]);
            $height += imagesy($strip);
            for ($y = 0; $y < imagesy($strip); $y++) {
                for ($x = 0; $x < imagesx($strip); $x++) {
                    $pixel = imagecolorat($strip, $x, $y) & 0xFFFFFF;
                    if ($pixel === 0x000000) {
                        $colors['black']++;
                    } elseif ($pixel === 0x808080) {
                        $colors['gray']++;
                    } elseif ($pixel === 0xFFFFFF) {
                        $colors['white']++;
                    }
                }
            }
            imagedestroy($strip);
        }
        $this->assertGreaterThan(500, $colors['black']);
        $this->assertGreaterThan(500, $colors['gray']);
        $this->assertGreaterThan(500, $colors['white']);
        $this->assertGreaterThan(12, $height * 25.4 / 300);
        $this->assertLessThan(15, $height * 25.4 / 300);
    }

    public function test_high_resolution_bc_receipt_rejects_content_outside_the_roll(): void
    {
        $page = tempnam(sys_get_temp_dir(), 'bc-receipt-test');
        try {
            $image = imagecreatetruecolor(1000, 100);
            imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
            imagesetpixel($image, 943, 50, imagecolorallocate($image, 255, 255, 254));
            imagepng($image, $page);
            imagedestroy($image);

            $controller = app(\App\Http\Controllers\SellPosController::class);
            $render = new \ReflectionMethod($controller, 'businessCentralThermalReceiptHtml');
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('content outside 80 mm');
            $render->invoke($controller, [$page], 300);
        } finally {
            unlink($page);
        }
    }

    public function test_bc_receipt_bounds_preserve_corner_and_near_white_ink(): void
    {
        $page = tempnam(sys_get_temp_dir(), 'bc-receipt-test');
        try {
            $image = imagecreatetruecolor(1000, 100);
            imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
            imagesetpixel($image, 0, 0, imagecolorallocate($image, 0, 0, 0));
            imagesetpixel($image, 942, 50, imagecolorallocate($image, 255, 255, 254));
            imagepng($image, $page);
            imagedestroy($image);

            $controller = app(\App\Http\Controllers\SellPosController::class);
            $render = new \ReflectionMethod($controller, 'businessCentralThermalReceiptHtml');
            $html = $render->invoke($controller, [$page], 300);
            preg_match('/data:image\\/png;base64,([^"]+)/', $html, $match);
            $strip = imagecreatefromstring(base64_decode($match[1], true));
            $this->assertSame(943, imagesx($strip));
            $this->assertSame(75, imagesy($strip));
            $this->assertSame(0x000000, imagecolorat($strip, 0, 0) & 0xFFFFFF);
            $this->assertSame(0xFFFFFE, imagecolorat($strip, 942, 50) & 0xFFFFFF);
            imagedestroy($strip);

            $blank = imagecreatetruecolor(1000, 100);
            imagefill($blank, 0, 0, imagecolorallocate($blank, 255, 255, 255));
            imagepng($blank, $page);
            imagedestroy($blank);
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('receipt is blank');
            $render->invoke($controller, [$page], 300);
        } finally {
            unlink($page);
        }
    }

    public function test_bc_print_applies_receipt_sizing_only_to_report_50163(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('RECEIPT-TEST');
        BusinessCentralMapping::updateOrCreate(
            ['business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id],
            ['bc_id' => 'posted-invoice-id', 'bc_number' => 'INV-1', 'status' => 'synced']
        );
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
            'business_central_invoice_report_id' => 50100,
            'business_central_unregistered_invoice_report_id' => 50163,
        ]);
        $document = new \Dompdf\Dompdf();
        $document->setPaper('A4');
        $document->loadHtml('<html><body><p>Receipt test</p></body></html>');
        $document->render();
        $pdf = $document->output();
        $selectedReport = 50163;
        Http::fake(function ($request) use (&$selectedReport, $pdf) {
            $authorize = str_contains($request->body(), ':AuthorizePostedInvoiceReprint');
            $operation = $authorize ? 'AuthorizePostedInvoiceReprint' : 'GetPostedInvoicePdfV3';
            $result = ['success' => true];
            if (! $authorize) {
                $result['pdfBase64'] = base64_encode($pdf);
                if ($selectedReport !== null) {
                    $result['reportId'] = $selectedReport;
                }
            }

            return Http::response(
                '<Soap:Envelope xmlns:Soap="http://schemas.xmlsoap.org/soap/envelope/"><Soap:Body>'
                .'<'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>'.htmlspecialchars(json_encode($result), ENT_XML1).'</return_value>'
                .'</'.$operation.'_Result></Soap:Body></Soap:Envelope>',
                200, ['Content-Type' => 'text/xml']
            );
        });
        $owner = User::findOrFail($business->owner_id);
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('print_invoice'));
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-bc-receipt/{transaction_id}',
            [\App\Http\Controllers\SellPosController::class, 'printBusinessCentralInvoice']
        );
        $this->actingAs($owner)->withSession(['user.business_id' => $business->id]);
        $url = 'http://localhost/test-bc-receipt/'.$sale->id.'?format=html';

        $receipt = $this->getJson($url)->assertOk()->assertJsonPath('success', 1)
            ->assertJsonPath('thermal_receipt', true)->json('html');
        $this->assertStringContainsString('@page { size: auto; margin: 0; }', $receipt);
        $selectedReport = 50100;
        $invoice = $this->getJson($url)->assertOk()->assertJsonPath('success', 1)
            ->assertJsonPath('thermal_receipt', false)->json('html');
        $this->assertStringNotContainsString('bc-thermal-receipt', $invoice);
        $selectedReport = null;
        $this->getJson($url)->assertOk()->assertJsonPath('success', 0)
            ->assertJsonPath('msg', 'Update the BreMac POS BC extension before printing: BC did not identify the selected invoice report.');
    }

    public function test_invoice_reprint_is_authorized_before_a_fresh_report_is_rendered(): void
    {
        $this->configureIntegration();
        $settings = AdminSetting::first();
        $settings->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
        ]);

        $operations = [];
        Http::fake(function ($request) use (&$operations) {
            if (str_contains($request->body(), ':AuthorizePostedInvoiceReprint')) {
                $operations[] = 'authorize';
                $result = json_encode(['success' => true, 'noPrinted' => 2]);
                $operation = 'AuthorizePostedInvoiceReprint';
            } else {
                $operations[] = 'render';
                $result = json_encode([
                    'success' => true,
                    'pdfBase64' => base64_encode('%PDF-1.7 copy-2'),
                ]);
                $operation = 'GetPostedInvoicePdf';
            }

            return Http::response(
                '<Soap:Envelope xmlns:Soap="http://schemas.xmlsoap.org/soap/envelope/"><Soap:Body>'
                .'<'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>'.htmlspecialchars($result, ENT_XML1).'</return_value>'
                .'</'.$operation.'_Result></Soap:Body></Soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml; charset=utf-8']
            );
        });

        $pdf = (new \App\Services\BusinessCentralClient($settings->fresh()))
            ->reprintSalesInvoiceReportPdf('{956A7092-ECE0-F111-A3FC-F403435B034B}');

        $this->assertSame(['authorize', 'render'], $operations);
        $this->assertSame('%PDF-1.7 copy-2', $pdf);
    }

    public function test_sale_location_follows_the_customers_bc_location_mapping(): void
    {
        $business = $this->configureIntegration();

        $contact = Contact::create([
            'business_id' => $business->id,
            'type' => 'customer',
            'name' => 'Branch Customer',
            'mobile' => '-',
            'created_by' => $business->owner_id,
            'contact_status' => 'active',
            'contact_id' => 'CUS003018',
            'custom_field1' => 'CUS003018',
            'bc_location_code' => 'hq',
        ]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id,
            'pos_location_id' => 77,
            'bc_location_code' => 'HQ',
            'enabled' => true,
        ]);

        //Case-insensitive match against the enabled mapping wins.
        $this->assertSame(77, app(BusinessCentralSyncService::class)
            ->posLocationIdForContact($business->id, $contact->id));

        //Customers without a BC location keep the POS-selected location.
        $contact->update(['bc_location_code' => null]);
        $this->assertNull(app(BusinessCentralSyncService::class)
            ->posLocationIdForContact($business->id, $contact->id));

        //A disabled integration never overrides the sale location.
        $contact->update(['bc_location_code' => 'HQ']);
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->assertNull(app(BusinessCentralSyncService::class)
            ->posLocationIdForContact($business->id, $contact->id));
    }

    public function test_opt_in_branch_routing_checks_customer_mapping_permissions_and_stale_codes(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ROUTE-1');
        $mainId = $sale->location_id;
        $main = DB::table('business_locations')->where('id', $mainId)->first();
        $otherId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id,
            'name' => 'Other branch',
            'country' => 'Kenya',
            'state' => 'Nairobi',
            'city' => 'Nairobi',
            'zip_code' => '00100',
            'invoice_scheme_id' => $main->invoice_scheme_id,
            'invoice_layout_id' => $main->invoice_layout_id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id,
            'pos_location_id' => $otherId,
            'bc_location_code' => 'STORE',
            'enabled' => true,
        ]);
        $sale->contact->update(['bc_location_code' => 'store']);
        $this->assertFalse(app(BusinessCentralSyncService::class)->routesCustomerLocationsFor($business->id));
        AdminSetting::first()->update(['business_central_branch_routing_enabled' => true]);
        $service = app(BusinessCentralSyncService::class);
        $this->assertTrue($service->routesCustomerLocationsFor($business->id));
        $options = $service->saleLocationOptions($business->id, [$mainId]);
        $this->assertTrue($options['HQ']['allowed']);
        $this->assertFalse($options['STORE']['allowed']);
        $this->assertNotNull($service->saleLocationError($business->id, $sale->contact_id, $mainId, 'all', 'HQ'));
        $this->assertNotNull($service->saleLocationError($business->id, $sale->contact_id, $otherId, [$mainId], 'STORE'));
        $this->assertNotNull($service->saleLocationError($business->id, $sale->contact_id, $otherId, 'all', 'OLD'));
        $this->assertNull($service->saleLocationError($business->id, $sale->contact_id, $otherId, 'all', 'store'));

        $sale->contact->update(['bc_location_code' => 'UNMAPPED']);
        $this->assertNull($service->saleLocationError($business->id, $sale->contact_id, $mainId, 'all', 'HQ'));
        DB::table('business_locations')->where('id', $otherId)->update(['is_active' => false]);
        $sale->contact->update(['bc_location_code' => 'STORE']);
        $this->assertNull($service->saleLocationError($business->id, $sale->contact_id, $mainId, 'all', 'HQ'));
        DB::table('business_locations')->where('id', $otherId)->update(['is_active' => true]);
        BusinessCentralLocationMapping::where('pos_location_id', $otherId)->update(['bc_location_code' => 'hq']);
        $this->assertStringContainsString(
            'more than one POS branch',
            $service->saleLocationError($business->id, $sale->contact_id, $mainId, 'all', 'HQ')
        );
    }

    public function test_branch_routed_sale_uses_its_saved_location_even_after_mapping_changes(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ROUTE-2');
        $sale->bc_sale_location_code = 'ORIGINAL';
        $sale->save();
        BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)
            ->update(['bc_location_code' => 'CHANGED', 'enabled' => false]);
        AdminSetting::first()->update([
            'business_central_branch_routing_enabled' => false,
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
        ]);
        Http::fake([
            'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<PostSaleV5_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"id":"posted-id","number":"INV-1"}</return_value>'
                .'</PostSaleV5_Result></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSent(fn ($request) => $request->hasHeader(
            'SOAPAction',
            'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:PostSaleV5'
        ) && str_contains($request->body(), '"locationCode":"ORIGINAL"'));
    }

    public function test_branch_routed_sale_never_falls_back_to_the_standard_invoice_api(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ROUTE-3');
        $sale->bc_sale_location_code = 'HQ';
        $sale->save();
        Http::fake();

        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('A sale requiring branch routing must fail without the sales codeunit.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('requires the updated BreMac POS sales codeunit', $exception->getMessage());
        }
        Http::assertNothingSent();
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale',
            'local_id' => $sale->id,
            'status' => 'failed',
        ]);
    }

    public function test_cross_branch_sale_payment_stays_in_the_open_register(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ROUTE-4');
        $main = DB::table('business_locations')->where('id', $sale->location_id)->first();
        $registerLocationId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id,
            'name' => 'Register branch',
            'country' => 'Kenya',
            'state' => 'Nairobi',
            'city' => 'Nairobi',
            'zip_code' => '00100',
            'invoice_scheme_id' => $main->invoice_scheme_id,
            'invoice_layout_id' => $main->invoice_layout_id,
            'is_active' => true,
        ]);
        $register = \App\CashRegister::create([
            'business_id' => $business->id,
            'user_id' => $business->owner_id,
            'location_id' => $registerLocationId,
            'status' => 'open',
        ]);
        $this->actingAs(User::findOrFail($business->owner_id));
        $this->withSession(['currency' => ['decimal_separator' => '.', 'thousand_separator' => ',']]);

        app(\App\Utils\CashRegisterUtil::class)->addSellPayments($sale, [
            ['amount' => 15, 'method' => 'cash', 'is_return' => 0],
        ]);

        $this->assertDatabaseHas('cash_register_transactions', [
            'cash_register_id' => $register->id,
            'transaction_id' => $sale->id,
            'amount' => 15,
        ]);
    }

    public function test_pos_and_direct_sale_reject_items_entered_at_the_wrong_customer_branch(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ROUTE-6');
        $main = DB::table('business_locations')->where('id', $sale->location_id)->first();
        $otherId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id, 'name' => 'Other branch', 'country' => 'Kenya',
            'state' => 'Nairobi', 'city' => 'Nairobi', 'zip_code' => '00100',
            'invoice_scheme_id' => $main->invoice_scheme_id, 'invoice_layout_id' => $main->invoice_layout_id,
            'is_active' => true,
        ]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id, 'pos_location_id' => $otherId,
            'bc_location_code' => 'STORE', 'enabled' => true,
        ]);
        $sale->contact->update(['bc_location_code' => 'STORE']);
        AdminSetting::first()->update(['business_central_branch_routing_enabled' => true]);
        $owner = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'direct_sell.access', 'access_all_locations'] as $name) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name));
        }
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $owner->id,
            'location_id' => $sale->location_id, 'status' => 'open',
        ]);
        $transactionUtil = \Mockery::mock(\App\Utils\TransactionUtil::class);
        $transactionUtil->shouldReceive('isCustomerCreditLimitExeeded')->andReturn(false);
        $this->app->instance(\App\Utils\TransactionUtil::class, $transactionUtil);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('isSubscribed')->andReturn(true);
        $module->shouldReceive('isQuotaAvailable')->andReturn(true);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-branch-sale',
            [\App\Http\Controllers\SellPosController::class, 'store']
        );
        $input = [
            'status' => 'final', 'contact_id' => $sale->contact_id,
            'location_id' => $sale->location_id, 'bc_routing_location_code' => 'HQ',
            'products' => [['variation_id' => $sale->sell_lines->first()->variation_id]],
        ];
        $session = ['user.business_id' => $business->id, 'user.id' => $owner->id];
        $count = Transaction::count();
        $this->actingAs($owner)->withSession($session)
            ->postJson('http://localhost/test-branch-sale', $input)
            ->assertOk()->assertJson(['success' => 0, 'integration' => 'business_central'])
            ->assertJsonFragment(['msg' => 'The customer’s mapped sale location changed. Reload the sale and select the customer again before adding items.']);
        $input['is_direct_sale'] = 1;
        $this->actingAs($owner)->withSession($session)
            ->post('http://localhost/test-branch-sale', $input)
            ->assertRedirect()->assertSessionHas('status.success', 0);
        $this->assertSame($count, Transaction::count());
    }

    public function test_duplicate_bc_location_setup_shows_a_useful_error_on_both_sale_pages(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('BAD-SETUP');
        $main = DB::table('business_locations')->where('id', $sale->location_id)->first();
        $otherId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id, 'name' => 'Other branch', 'country' => 'Kenya',
            'state' => 'Nairobi', 'city' => 'Nairobi', 'zip_code' => '00100',
            'invoice_scheme_id' => $main->invoice_scheme_id, 'invoice_layout_id' => $main->invoice_layout_id,
            'is_active' => true,
        ]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id, 'pos_location_id' => $otherId,
            'bc_location_code' => 'hq', 'enabled' => true,
        ]);
        AdminSetting::first()->update(['business_central_branch_routing_enabled' => true]);
        $owner = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'direct_sell.access', 'access_all_locations'] as $name) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name));
        }
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $owner->id,
            'location_id' => $sale->location_id, 'status' => 'open',
        ]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isSubscribed', 'isQuotaAvailable')->andReturn(true);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(false);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-bc-setup-pos', [\App\Http\Controllers\SellPosController::class, 'create']
        )->name('pos.test-bc-setup');
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-bc-setup-sale', [\App\Http\Controllers\SellController::class, 'create']
        );
        $session = ['user.business_id' => $business->id, 'user.id' => $owner->id];
        foreach (['test-bc-setup-pos', 'test-bc-setup-sale'] as $path) {
            $this->actingAs($owner)->withSession($session)->get('http://localhost/'.$path)
                ->assertStatus(422)->assertViewIs('business_central.setup_error')
                ->assertSee('Business Central location HQ is mapped to more than one POS branch.');
        }
    }

    public function test_bc_missing_branch_dimension_is_reported_and_strict_sales_are_rolled_back(): void
    {
        $message = 'Customer C001 and location BUNGOMA do not have a default branch dimension.'
            .str_repeat(' Check the BC dimension setup before posting. ', 30)."\nField <Dimension Code> must be set.";
        Http::fake([
            'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<soap:Fault><faultstring>'.htmlspecialchars($message, ENT_XML1).'</faultstring></soap:Fault>'
                .'</soap:Body></soap:Envelope>', 500, ['Content-Type' => 'text/xml']
            ),
        ]);
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $fixture = $makeSale('BRANCH-FIXTURE');
        $line = $fixture->sell_lines->first();
        $line->product->update(['enable_stock' => false]);
        AdminSetting::first()->update([
            'business_central_require_sale_sync' => true,
            'business_central_branch_routing_enabled' => true,
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
        ]);
        $owner = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'direct_sell.access', 'access_all_locations'] as $name) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name));
        }
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $owner->id,
            'location_id' => $fixture->location_id, 'status' => 'open',
        ]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isSubscribed', 'isQuotaAvailable')->andReturn(true);
        $module->shouldReceive('isModuleEnabled')->andReturn(false);
        $module->shouldReceive('getModuleData')->andReturn([]);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        $notification = \Mockery::mock(\App\Utils\NotificationUtil::class);
        $notification->shouldReceive('autoSendNotification')->andReturn(null);
        $this->app->instance(\App\Utils\NotificationUtil::class, $notification);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-bc-branch-error', [\App\Http\Controllers\SellPosController::class, 'store']
        );
        $session = [
            'user.business_id' => $business->id, 'user.id' => $owner->id,
            'business.accounting_method' => 'fifo',
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ];
        $input = [
            'status' => 'final', 'invoice_no' => 'BRANCH-ERROR',
            'contact_id' => $fixture->contact_id, 'location_id' => $fixture->location_id,
            'bc_routing_location_code' => 'HQ',
            'discount_type' => 'fixed', 'discount_amount' => 0, 'tax_rate_id' => null,
            'final_total' => 15, 'payment' => [['amount' => 15, 'cash_tendered' => 15, 'method' => 'cash']],
            'products' => [[
                'product_id' => $line->product_id, 'variation_id' => $line->variation_id,
                'quantity' => 1, 'unit_price' => 15, 'unit_price_inc_tax' => 15,
                'line_discount_type' => 'fixed', 'line_discount_amount' => 0,
                'item_tax' => 0, 'tax_id' => null, 'enable_stock' => 0,
                'product_type' => 'single', 'product_unit_id' => $line->product->unit_id,
            ]],
        ];
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-bc-branch-error', $input)
            ->assertOk()->assertJson(['success' => 0, 'integration' => 'business_central'])
            ->assertJsonFragment(['msg' => $message, 'business_central_notice' => 'Sale was not saved in POS.']);
        $input['is_direct_sale'] = 1;
        $input['is_save_and_print'] = 1;
        $this->actingAs($owner)->withSession($session)->post('http://localhost/test-bc-branch-error', $input)
            ->assertRedirect()->assertSessionHas('status.integration', 'business_central')
            ->assertSessionHas('status.success', 0)
            ->assertSessionHas('status.msg', $message)
            ->assertSessionHas('status.business_central_notice', 'Sale was not saved in POS.');
        $this->assertDatabaseMissing('transactions', ['invoice_no' => 'BRANCH-ERROR']);
        Http::assertSentCount(2);

        AdminSetting::first()->update(['business_central_require_sale_sync' => false]);
        $audit = \Mockery::mock(\App\Services\SellPostingAuditService::class);
        $audit->shouldReceive('reconcileTransaction')->andReturn([]);
        $this->app->instance(\App\Services\SellPostingAuditService::class, $audit);
        $input['staff_note'] = 'BRANCH-RETRY';
        $this->actingAs($owner)->withSession($session)->post('http://localhost/test-bc-branch-error', $input)
            ->assertRedirect(action([\App\Http\Controllers\SellController::class, 'index']))
            ->assertSessionHas('status.integration', 'business_central')
            ->assertSessionHas('status.toast_type', 'warning')
            ->assertSessionHas('status.msg', $message)
            ->assertSessionHas('status.business_central_notice', 'Sale saved in POS. Business Central synchronization will retry automatically.');
        $this->assertDatabaseHas('transactions', ['staff_note' => 'BRANCH-RETRY']);

        $bcRequests = Http::recorded(fn ($request) => str_contains($request->url(), 'bc.test'))->count();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $input['staff_note'] = 'NO-BC-PRINT';
        $response = $this->actingAs($owner)->withSession($session)
            ->post('http://localhost/test-bc-branch-error', $input);
        $response->assertRedirect();
        $this->assertStringContainsString('print_on_load=true', $response->headers->get('Location'));
        $this->assertDatabaseHas('transactions', ['staff_note' => 'NO-BC-PRINT']);
        $this->assertSame($bcRequests, Http::recorded(fn ($request) => str_contains($request->url(), 'bc.test'))->count());
    }

    public function test_pos_and_add_sale_reject_locations_not_assigned_to_the_user(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ACCESS-1');
        $main = DB::table('business_locations')->where('id', $sale->location_id)->first();
        $otherId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id, 'name' => 'Other branch', 'country' => 'Kenya',
            'state' => 'Nairobi', 'city' => 'Nairobi', 'zip_code' => '00100',
            'invoice_scheme_id' => $main->invoice_scheme_id, 'invoice_layout_id' => $main->invoice_layout_id,
            'is_active' => true,
        ]);
        $owner = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'direct_sell.access', 'location.'.$sale->location_id] as $name) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name));
        }
        $owner->update(['location_access_restricted' => true]);
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $owner->id,
            'location_id' => $sale->location_id, 'status' => 'open',
        ]);
        $transactionUtil = \Mockery::mock(\App\Utils\TransactionUtil::class);
        $transactionUtil->shouldReceive('isCustomerCreditLimitExeeded')->andReturn(false);
        $this->app->instance(\App\Utils\TransactionUtil::class, $transactionUtil);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('isSubscribed')->andReturn(true);
        $module->shouldReceive('isQuotaAvailable')->andReturn(true);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-location-sale',
            [\App\Http\Controllers\SellPosController::class, 'store']
        );
        $input = [
            'status' => 'final', 'contact_id' => $sale->contact_id, 'location_id' => $otherId,
            'products' => [['variation_id' => $sale->sell_lines->first()->variation_id]],
        ];
        $session = ['user.business_id' => $business->id, 'user.id' => $owner->id];
        $count = Transaction::count();
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-location-sale', $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('lang_v1.no_location_access_found')]);
        $input['is_direct_sale'] = 1;
        $this->actingAs($owner)->withSession($session)->post('http://localhost/test-location-sale', $input)
            ->assertRedirect()->assertSessionHas('status.success', 0);
        $this->assertSame($count, Transaction::count());
    }

    public function test_pos_create_uses_customer_card_default_and_allows_it_to_be_cleared(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('DEFAULT-CUSTOMER');
        $owner = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'access_all_locations'] as $name) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name));
        }
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $owner->id,
            'location_id' => $sale->location_id, 'status' => 'open',
        ]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isSubscribed', 'isQuotaAvailable')->andReturn(true);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(false);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-pos-default-create', [\App\Http\Controllers\SellPosController::class, 'create']
        )->name('pos.test-default-create');
        $session = [
            'user.business_id' => $business->id, 'user.id' => $owner->id,
            'business.pos_settings' => json_encode(['enable_cash_denomination_on' => 'disabled']),
            'business.enabled_modules' => [],
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ];
        $business->update(['pos_default_customer_configured' => true, 'pos_default_customer_id' => $sale->contact_id]);
        $response = $this->actingAs($owner)->withSession($session)->get('http://localhost/test-pos-default-create')->assertOk();
        $this->assertSame($sale->contact_id, $response->viewData('walk_in_customer')['id']);
        $branchCustomer = Contact::create([
            'business_id' => $business->id, 'type' => 'customer', 'name' => 'Branch Default',
            'mobile' => '-', 'contact_status' => 'active', 'created_by' => $owner->id,
        ]);
        DB::table('pos_location_customer_defaults')->insert([
            'business_id' => $business->id, 'location_id' => $sale->location_id, 'contact_id' => $branchCustomer->id,
        ]);
        $response = $this->actingAs($owner)->withSession($session)->get('http://localhost/test-pos-default-create')->assertOk();
        $this->assertSame($branchCustomer->id, $response->viewData('walk_in_customer')['id']);
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->assertFalse(app(BusinessCentralSyncService::class)->syncAll()['enabled']);
        $response = $this->actingAs($owner)->withSession($session)->get('http://localhost/test-pos-default-create')->assertOk();
        $this->assertSame($branchCustomer->id, $response->viewData('walk_in_customer')['id']);
        $branchCustomer->update(['contact_status' => 'inactive']);
        $response = $this->actingAs($owner)->withSession($session)->get('http://localhost/test-pos-default-create')->assertOk();
        $this->assertNull($response->viewData('walk_in_customer'));
        $this->assertTrue($response->viewData('pos_default_customer_unavailable'));
        DB::table('pos_location_customer_defaults')->where('location_id', $sale->location_id)->delete();
        $business->update(['pos_default_customer_id' => null]);
        $this->actingAs($owner)->withSession($session)->get('http://localhost/test-pos-default-create')
            ->assertOk()->assertViewHas('walk_in_customer', null);

        $settings = app(\App\Utils\BusinessUtil::class)->defaultPosSettings();
        foreach ([1 => true, 0 => false] as $disabled => $expected) {
            $settings['disable_card'] = $disabled;
            $business->update(['pos_settings' => json_encode($settings)]);
            $response = $this->actingAs($owner)->withSession($session)
                ->get('http://localhost/test-pos-default-create')->assertOk()
                ->assertViewHas('pos_card_disabled', $expected);
            $document = new \DOMDocument;
            @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
            $xpath = new \DOMXPath($document);
            $button = $xpath->query('//button[@data-pay_method="card"]')->item(0);
            $this->assertNotNull($button);
            $this->assertSame($expected, in_array('hide', preg_split('/\s+/', trim($button->getAttribute('class')))));
            $this->assertSame(! $expected, $xpath->query('//select[contains(@class, "payment_types_dropdown") and not(@id="change_return_method")]/option[@value="card"]')->length > 0);
        }
    }

    public function test_pos_offers_to_close_a_register_at_a_revoked_location(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ACCESS-2');
        $owner = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'close_cash_register'] as $name) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name));
        }
        $owner->update(['location_access_restricted' => true]);
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $owner->id,
            'location_id' => $sale->location_id, 'status' => 'open',
        ]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isSubscribed')->andReturn(true);
        $module->shouldReceive('isQuotaAvailable')->andReturn(true);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(false);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-location-pos',
            [\App\Http\Controllers\SellPosController::class, 'create']
        )->name('pos.test-location');

        $this->actingAs($owner)->withSession(['user.business_id' => $business->id, 'user.id' => $owner->id])
            ->get('http://localhost/test-location-pos')
            ->assertStatus(403)->assertViewIs('cash_register.location_access')
            ->assertSee(__('cash_register.close_register'));
    }

    public function test_bc_location_creation_reuses_the_pos_branch_form_and_rejects_duplicates(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ROUTE-5');
        $existing = DB::table('business_locations')->where('id', $sale->location_id)->first();
        $owner = User::findOrFail($business->owner_id);
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('business_settings.access');
        $owner->givePermissionTo($permission);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('isSubscribed')->andReturn(true);
        $module->shouldReceive('isQuotaAvailable')->andReturn(true);
        $module->shouldReceive('setAndGetReferenceCount')->andReturn(1);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        $util = \Mockery::mock(\App\Utils\Util::class);
        $util->shouldReceive('payment_types')->andReturn(['cash' => 'Cash']);
        $this->app->instance(\App\Utils\Util::class, $util);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-bc-location-create',
            [\App\Http\Controllers\BusinessLocationController::class, 'store']
        );
        Http::fake([
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posLocations*' => Http::response([
                'value' => [['id' => 'bc-store-id', 'code' => 'STORE', 'name' => 'Store', 'branchCode' => 'NAIROBI']],
            ]),
        ]);
        $input = [
            'bc_location_code' => 'store',
            'name' => 'Store',
            'location_id' => 'POS-STORE',
            'country' => 'Kenya',
            'state' => 'Nairobi',
            'city' => 'Nairobi',
            'zip_code' => '00100',
            'invoice_scheme_id' => $existing->invoice_scheme_id,
            'invoice_layout_id' => $existing->invoice_layout_id,
        ];
        $unauthorized = User::factory()->create(['business_id' => $business->id]);
        $this->actingAs($unauthorized)->withSession(['user.business_id' => $business->id])
            ->postJson('http://localhost/test-bc-location-create', $input)->assertForbidden();
        $this->actingAs($owner)->withSession(['user.business_id' => $business->id + 100])
            ->postJson('http://localhost/test-bc-location-create', $input)->assertOk()->assertJson(['success' => false]);
        Http::assertNothingSent();
        $this->withoutExceptionHandling()->actingAs($owner)->withSession(['user.business_id' => $business->id])
            ->postJson('http://localhost/test-bc-location-create', $input)->assertOk()->assertJson(['success' => true]);
        $locationId = DB::table('business_locations')->where('location_id', 'POS-STORE')->value('id');
        $this->assertDatabaseHas('business_central_location_mappings', [
            'business_id' => $business->id,
            'pos_location_id' => $locationId,
            'bc_location_code' => 'STORE',
            'bc_location_id' => 'bc-store-id',
        ]);
        $this->actingAs($owner)->withSession(['user.business_id' => $business->id])
            ->postJson('http://localhost/test-bc-location-create', $input)->assertOk()->assertJson(['success' => false]);
        $this->assertSame(1, DB::table('business_locations')->where('location_id', 'POS-STORE')->count());
    }

    public function test_admin_can_enable_pricing_sync_and_checkout_only_with_prerequisites(): void
    {
        \Illuminate\Support\Facades\Schema::create('bc_sale_submission_guards', function ($table) {
            $table->string('posting_key')->primary();
        });
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('PRICE-SETTINGS');
        \Illuminate\Support\Facades\Gate::define('admin', fn () => true);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-bc-price-settings',
            [\App\Http\Controllers\AdminController::class, 'updateSettings']
        );
        $settings = AdminSetting::first();
        $input = [
            'monthly_price' => 0, 'quarterly_price' => 0, 'yearly_price' => 0,
            'grace_period_days' => 0, 'recent_limit' => 1,
            'business_central_enabled' => 1,
            'business_central_business_id' => $business->id,
            'business_central_api_url' => $settings->business_central_api_url,
            'business_central_inventory_url' => 'https://bc.test/inventory',
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_company_id' => $settings->business_central_company_id,
            'business_central_auth_type' => $settings->business_central_auth_type,
            'business_central_username' => $settings->business_central_username,
            'business_central_vat_enabled' => 1, 'business_central_vat_catalog_group' => 'LOCAL',
            'business_central_location_mappings' => [
                $sale->location_id => ['enabled' => 1, 'bc_location_code' => 'HQ'],
            ],
            'business_central_price_snapshot_sync_enabled' => 0,
            'business_central_pricing_checkout_enabled' => 1,
        ];
        $this->actingAs(User::findOrFail($business->owner_id));
        $this->postJson('http://localhost/test-bc-price-settings', $input)
            ->assertUnprocessable()->assertJsonValidationErrors('business_central_pricing_checkout_enabled');
        $input['business_central_price_snapshot_sync_enabled'] = 1;
        $this->postJson('http://localhost/test-bc-price-settings', $input)
            ->assertUnprocessable()->assertJsonValidationErrors('business_central_pricing_checkout_enabled');
        $input['business_central_pricing_checkout_enabled'] = 0;
        $this->postJson('http://localhost/test-bc-price-settings', $input)->assertOk()->assertJson(['success' => true]);
        $this->assertTrue(AdminSetting::first()->business_central_price_snapshot_sync_enabled);
        $this->assertFalse(AdminSetting::first()->business_central_pricing_checkout_enabled);
        $snapshot = \Mockery::mock(\App\Services\BusinessCentralPriceSnapshotService::class);
        $snapshot->shouldReceive('current')->twice()->andReturn(
            ['promotions' => ['giftRules' => [['unsupportedType' => 'itemGift', 'itemNumber' => 'OTHER']]]],
            ['promotions' => ['giftRules' => []]]
        );
        $this->app->instance(\App\Services\BusinessCentralPriceSnapshotService::class, $snapshot);
        $input['business_central_pricing_checkout_enabled'] = 1;
        $this->postJson('http://localhost/test-bc-price-settings', $input)->assertOk()->assertJson(['success' => true]);
        $this->assertTrue(AdminSetting::first()->business_central_pricing_checkout_enabled);
        $this->postJson('http://localhost/test-bc-price-settings', $input)->assertOk()->assertJson(['success' => true]);
        $template = file_get_contents(resource_path('views/admin/dashboard.blade.php'));
        foreach (['business_central_price_snapshot_sync_enabled', 'business_central_pricing_checkout_enabled'] as $name) {
            $this->assertSame(1, preg_match('/<input class="bc-toggle-input" type="checkbox" name="'.$name.'".*?}}\\s*>/s', $template, $switch));
            $this->assertStringContainsString('checked', \Illuminate\Support\Facades\Blade::render($switch[0], ['settings' => AdminSetting::first()], true));
        }
        $input['business_central_price_snapshot_sync_enabled'] = 0;
        $this->postJson('http://localhost/test-bc-price-settings', $input)
            ->assertUnprocessable()->assertJsonValidationErrors('business_central_pricing_checkout_enabled');
        $input['business_central_pricing_checkout_enabled'] = 0;
        $this->postJson('http://localhost/test-bc-price-settings', $input)->assertOk()->assertJson(['success' => true]);
        $this->assertFalse(AdminSetting::first()->business_central_price_snapshot_sync_enabled);
        $this->assertFalse(AdminSetting::first()->business_central_pricing_checkout_enabled);
    }

    public function test_stale_admin_form_preserves_new_branch_mapping_and_rejects_its_duplicate(): void
    {
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('ROUTE-7');
        $main = DB::table('business_locations')->where('id', $sale->location_id)->first();
        $otherId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id, 'name' => 'New branch', 'country' => 'Kenya',
            'state' => 'Nairobi', 'city' => 'Nairobi', 'zip_code' => '00100',
            'invoice_scheme_id' => $main->invoice_scheme_id, 'invoice_layout_id' => $main->invoice_layout_id,
            'is_active' => true,
        ]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id, 'pos_location_id' => $otherId,
            'bc_location_code' => 'STORE', 'enabled' => true,
        ]);
        \Illuminate\Support\Facades\Gate::define('admin', fn () => true);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-bc-settings',
            [\App\Http\Controllers\AdminController::class, 'updateSettings']
        );
        $settings = AdminSetting::first();
        $input = [
            'monthly_price' => 0, 'quarterly_price' => 0, 'yearly_price' => 0,
            'grace_period_days' => 0, 'recent_limit' => 1,
            'business_central_enabled' => 1, 'business_central_branch_routing_enabled' => 1,
            'business_central_business_id' => $business->id,
            'business_central_api_url' => $settings->business_central_api_url,
            'business_central_inventory_url' => 'https://bc.test/inventory',
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_company_id' => $settings->business_central_company_id,
            'business_central_mpesa_payment_method' => 'MPESA',
            'business_central_payment_methods' => ['cash' => 'CASH', 'card' => 'CARD', 'custom_pay_1' => 'MOBILE'],
            'business_central_change_methods' => [
                'mpesa' => ['enabled' => 0],
            ],
            'business_central_mpesa_auto_post_enabled' => 1,
            'business_central_pos_balance_sync_enabled' => 1,
            'business_central_recover_held_sales' => 1,
            'business_central_vat_enabled' => 1,
            'business_central_vat_catalog_group' => 'LOCAL',
            'business_central_auth_type' => $settings->business_central_auth_type,
            'business_central_username' => $settings->business_central_username,
            'business_central_location_mappings' => [
                $sale->location_id => ['enabled' => 1, 'bc_location_code' => 'HQ'],
            ],
        ];
        $owner = User::findOrFail($business->owner_id);
        $this->actingAs($owner)->postJson('http://localhost/test-bc-settings', $input)
            ->assertOk()->assertJson(['success' => true]);
        $this->assertSame('MPESA', AdminSetting::first()->business_central_mpesa_payment_method);
        $this->assertSame(['cash' => 'CASH', 'card' => 'CARD', 'custom_pay_1' => 'MOBILE'], AdminSetting::first()->business_central_payment_methods);
        $this->assertEquals($input['business_central_change_methods'], AdminSetting::first()->business_central_change_methods);
        $business->update(['custom_labels' => json_encode(['payments' => ['custom_pay_1' => 'Mobile wallet']])]);
        $template = file_get_contents(resource_path('views/admin/dashboard.blade.php'));
        $this->assertSame(1, preg_match('/@foreach \(\$businessCentralPaymentTypes.*?@endforeach/s', $template, $fields));
        $html = \Illuminate\Support\Facades\Blade::render($fields[0], [
            'settings' => AdminSetting::first(),
            'businessCentralPaymentTypes' => (new \App\Utils\Util())->payment_types(null, false, $business->id),
        ], true);
        $this->assertStringContainsString('Cash Payment Method Code', $html);
        $this->assertStringContainsString('Mobile wallet Payment Method Code', $html);
        $this->assertStringContainsString('name="business_central_payment_methods[cash]" value="CASH"', $html);
        $this->assertStringContainsString('name="business_central_payment_methods[custom_pay_1]" value="MOBILE"', $html);
        $this->assertStringNotContainsString('business_central_payment_methods[advance]', $html);
        $this->assertStringNotContainsString('business_central_payment_methods[mpesa]', $html);
        $this->assertStringContainsString('name="business_central_change_methods[mpesa][enabled]"', $template);
        $this->assertStringNotContainsString('id="bc_change_code_', $template);
        $this->assertStringNotContainsString('id="bc_change_enabled_{{', $template);
        $this->assertTrue(AdminSetting::first()->business_central_mpesa_auto_post_enabled);
        $this->assertTrue(AdminSetting::first()->business_central_pos_balance_sync_enabled);
        $this->assertTrue(AdminSetting::first()->business_central_recover_held_sales);
        $this->assertStringContainsString('name="business_central_recover_held_sales"', $template);
        $this->assertStringContainsString('name="business_central_pos_balance_sync_enabled"', $template);
        $this->assertStringContainsString('id="businessCentralPosBalanceSync"', $template);
        $this->assertSame(1, preg_match('/<input class="bc-toggle-input" type="checkbox" name="business_central_pos_balance_sync_enabled".*?}}\s*>/s', $template, $posBalanceSwitch));
        $this->assertStringContainsString('checked', \Illuminate\Support\Facades\Blade::render($posBalanceSwitch[0], ['settings' => AdminSetting::first()], true));
        $this->assertTrue(AdminSetting::first()->business_central_vat_enabled);
        $this->assertSame('LOCAL', AdminSetting::first()->business_central_vat_catalog_group);
        $input['business_central_mpesa_auto_post_enabled'] = 0;
        $input['business_central_pos_balance_sync_enabled'] = 0;
        $input['business_central_recover_held_sales'] = 0;
        $this->actingAs($owner)->postJson('http://localhost/test-bc-settings', $input)
            ->assertOk()->assertJson(['success' => true]);
        $this->assertFalse(AdminSetting::first()->business_central_mpesa_auto_post_enabled);
        $this->assertFalse(AdminSetting::first()->business_central_pos_balance_sync_enabled);
        $this->assertFalse(AdminSetting::first()->business_central_recover_held_sales);
        $invalidRecovery = array_replace($input, ['business_central_recover_held_sales' => 'invalid']);
        $this->actingAs($owner)->postJson('http://localhost/test-bc-settings', $invalidRecovery)
            ->assertUnprocessable()->assertJsonValidationErrors('business_central_recover_held_sales');
        $this->assertStringNotContainsString('checked', \Illuminate\Support\Facades\Blade::render($posBalanceSwitch[0], ['settings' => AdminSetting::first()], true));
        $invalidBalanceSync = array_replace($input, ['business_central_pos_balance_sync_enabled' => 'invalid']);
        $this->actingAs($owner)->postJson('http://localhost/test-bc-settings', $invalidBalanceSync)
            ->assertUnprocessable()->assertJsonValidationErrors('business_central_pos_balance_sync_enabled');
        $this->assertSame('MPESA', AdminSetting::first()->business_central_mpesa_payment_method);
        $this->assertSame('CASH', AdminSetting::first()->business_central_payment_methods['cash']);
        foreach ([
            ['cash' => 'TOO-LONG-CODE'],
            ['cash' => ['invalid']],
            ['advance' => 'CASH'],
            ['unknown' => 'CASH'],
        ] as $invalidMethods) {
            $invalid = array_replace($input, ['business_central_payment_methods' => $invalidMethods]);
            $this->actingAs($owner)->postJson('http://localhost/test-bc-settings', $invalid)
                ->assertUnprocessable();
        }
        $this->assertSame('CASH', AdminSetting::first()->business_central_payment_methods['cash']);
        $invalidPaymentInput = $input;
        $invalidPaymentInput['business_central_mpesa_payment_method'] = 'TOO-LONG-CODE';
        $this->actingAs($owner)->postJson('http://localhost/test-bc-settings', $invalidPaymentInput)
            ->assertUnprocessable()->assertJsonValidationErrors('business_central_mpesa_payment_method');
        $invalid = array_replace($input, ['business_central_change_methods' => ['cash' => ['enabled' => 1, 'code' => 'TOO-LONG-CODE']]]);
        $this->actingAs($owner)->postJson('http://localhost/test-bc-settings', $invalid)->assertUnprocessable();
        foreach ([
            ['cash' => ['enabled' => 1]],
            ['card' => ['enabled' => 1]],
            ['mpesa' => ['enabled' => 1, 'code' => 'OLDCHANGE']],
        ] as $invalidChange) {
            $this->actingAs($owner)->postJson('http://localhost/test-bc-settings',
                array_replace($input, ['business_central_change_methods' => $invalidChange])
            )->assertUnprocessable();
        }
        $this->assertDatabaseHas('business_central_location_mappings', [
            'pos_location_id' => $otherId, 'bc_location_code' => 'STORE',
        ]);
        $input['business_central_location_mappings'][$sale->location_id]['bc_location_code'] = 'store';
        $this->actingAs($owner)->postJson('http://localhost/test-bc-settings', $input)
            ->assertUnprocessable()->assertJsonValidationErrors('business_central_location_mappings');
        $this->assertDatabaseHas('business_central_location_mappings', [
            'pos_location_id' => $sale->location_id, 'bc_location_code' => 'HQ',
        ]);
    }

    public function test_sale_posting_requests_tracking_allocation_only_when_the_toggle_is_on(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
            'business_central_item_tracking_enabled' => true,
        ]);
        Http::fake([
            'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<?xml version="1.0" encoding="utf-8"?>'
                .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
                .'<soap:Body><PostSaleV4_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"id":"posted-id","number":"INV-1"}</return_value>'
                .'</PostSaleV4_Result></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $makeSale = $this->createSaleFixture($business);

        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($makeSale('SNV0100')));
        Http::assertSent(fn ($request) => str_contains($request->body(), '&quot;allocateItemTracking&quot;:true')
            || str_contains($request->body(), '"allocateItemTracking":true'));

        // Toggle off: the payload must say false so BC posts exactly as before.
        AdminSetting::first()->update(['business_central_item_tracking_enabled' => false]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($makeSale('SNV0101')));
        $bodies = [];
        Http::assertSent(function ($request) use (&$bodies) {
            $bodies[] = $request->body();

            return true;
        });
        $lastBody = end($bodies);
        $this->assertTrue(
            str_contains($lastBody, '&quot;allocateItemTracking&quot;:false')
            || str_contains($lastBody, '"allocateItemTracking":false'),
            'The sale payload must request no tracking allocation when the toggle is off.'
        );
    }

    public function test_bc_priced_line_is_not_posted_via_an_unguarded_api(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('PRICED-NO-GUARD');
        $sale->sell_lines()->firstOrFail()->update([
            'bc_unit_multiplier' => 1,
            'bc_bonus_quantity' => 0,
            'bonus_quantity' => 0,
        ]);
        Http::fake();

        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('A BC priced sale must not use unguarded posting.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('priced sales require guarded posting', $exception->getMessage());
        }

        Http::assertNothingSent();
        $this->assertDatabaseHas('business_central_mappings', [
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'failed',
        ]);
    }

    public function test_sync_fetches_only_changes_after_a_successful_sync(): void
    {
        $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_last_sync_at' => now()->subDay(),
        ]);
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => Http::response(['value' => []]),
            'https://bc.test/BC240/api/v2.0/companies(company-id)/customers*' => Http::response(['value' => []]),
        ]);

        $service = app(BusinessCentralSyncService::class);
        $this->assertSame(0, $service->syncItems());
        $this->assertSame(0, $service->syncCustomers());

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'companies(company-id)/items')
                && str_contains(urldecode($request->url()), 'lastModifiedDateTime gt ');
        });
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'companies(company-id)/customers')
                && str_contains(urldecode($request->url()), 'lastModifiedDateTime gt ');
        });
    }

    public function test_first_sync_and_changed_branch_mappings_fetch_everything(): void
    {
        $business = $this->configureIntegration();
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => Http::response(['value' => []]),
        ]);

        // No prior successful sync: no delta filter.
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncItems());
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'companies(company-id)/items')
                && ! str_contains(urldecode($request->url()), 'lastModifiedDateTime gt ');
        });

        // A branch mapping changed after the last sync: items re-run in full
        // so every product attaches to the new location set.
        AdminSetting::first()->update(['business_central_last_sync_at' => now()->subDay()]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id,
            'pos_location_id' => 99,
            'bc_location_code' => 'HQ',
            'enabled' => true,
        ]);
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => function ($request) {
                $this->assertStringNotContainsString('lastModifiedDateTime gt ', urldecode($request->url()));

                return Http::response(['value' => []]);
            },
        ]);
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncItems());
    }

    public function test_sale_posting_reports_live_status_and_recovers_from_lost_connections(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
        ]);
        $makeSale = $this->createSaleFixture($business);

        // The cashier-facing status token records the phases and the result.
        Http::fake([
            'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<?xml version="1.0" encoding="utf-8"?>'
                .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
                .'<soap:Body><PostSaleV4_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"id":"posted-id","number":"INV-1"}</return_value>'
                .'</PostSaleV4_Result></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);
        BusinessCentralSyncService::$salePostStatusToken = 'statustoken1';
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($makeSale('SNV0200')));
        // The cashier's name rides along so BC links the document to them.
        Http::assertSent(fn ($request) => str_contains($request->body(), 'posUserName'));
        $status = BusinessCentralSyncService::salePostStatus('statustoken1');
        $this->assertSame('done', $status['state']);
        $this->assertSame(1, $status['line_count']);
        $this->assertSame('INV-1', $status['invoice_number']);

        // A dropped connection must never cancel a sale BC actually posted:
        // the sync verifies the posted invoice and marks the sale synced.
        Http::fake([
            'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
            },
            'https://bc.test/BC240/api/v2.0/companies(company-id)/salesInvoices*' => Http::response([
                'value' => [[
                    'id' => 'recovered-id',
                    'number' => 'INV-2',
                    'externalDocumentNumber' => 'SNV0201',
                    'status' => 'Paid',
                    'totalAmountIncludingTax' => 15,
                ]],
            ]),
        ]);
        BusinessCentralSyncService::$salePostStatusToken = null;
        $sale = $makeSale('SNV0201');
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $mapping = BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->first();
        $this->assertSame('synced', $mapping->status);
        $this->assertSame('INV-2', $mapping->bc_number);
    }

    public function test_pos_cash_checkout_requires_tender_and_saves_the_calculated_change(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        Http::fake();
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $fixture = ($this->createSaleFixture($business))('CASH-FIXTURE');
        $line = $fixture->sell_lines->first();
        $line->product->update(['enable_stock' => false]);
        $owner = User::findOrFail($business->owner_id);
        foreach (['sell.create', 'access_all_locations'] as $name) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name));
        }
        \App\CashRegister::create([
            'business_id' => $business->id, 'user_id' => $owner->id,
            'location_id' => $fixture->location_id, 'status' => 'open',
        ]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isSubscribed', 'isQuotaAvailable')->andReturn(true);
        $module->shouldReceive('isModuleEnabled')->andReturn(false);
        $module->shouldReceive('getModuleData')->andReturn([]);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        $notification = \Mockery::mock(\App\Utils\NotificationUtil::class);
        $notification->shouldReceive('autoSendNotification')->andReturn(null);
        $this->app->instance(\App\Utils\NotificationUtil::class, $notification);
        $audit = \Mockery::mock(\App\Services\SellPostingAuditService::class);
        $audit->shouldReceive('reconcileTransaction')->andReturn([]);
        $this->app->instance(\App\Services\SellPostingAuditService::class, $audit);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-pos-cash-checkout', [\App\Http\Controllers\SellPosController::class, 'store']
        );
        $session = [
            'user.business_id' => $business->id, 'user.id' => $owner->id,
            'business.accounting_method' => 'fifo',
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ];
        $input = [
            'status' => 'final', 'staff_note' => 'CASH-CHECKOUT',
            'contact_id' => $fixture->contact_id, 'location_id' => $fixture->location_id,
            'discount_type' => 'fixed', 'discount_amount' => 0, 'tax_rate_id' => null,
            'final_total' => 15, 'payment_status' => 'paid', 'change_return' => 99,
            'payment' => [['amount' => '', 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
            'products' => [[
                'product_id' => $line->product_id, 'variation_id' => $line->variation_id,
                'quantity' => 1, 'unit_price' => 15, 'unit_price_inc_tax' => 15,
                'line_discount_type' => 'fixed', 'line_discount_amount' => 0,
                'item_tax' => 0, 'tax_id' => null, 'enable_stock' => 0,
                'product_type' => 'single', 'product_unit_id' => $line->product->unit_id,
            ]],
        ];
        foreach (['' => 'payment.cash_amount_required', '14' => 'payment.cash_balance_required'] as $amount => $message) {
            $input['payment'][0]['amount'] = $amount;
            $input['payment'][0]['cash_tendered'] = $amount;
            $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
                ->assertOk()->assertJson(['success' => 0, 'msg' => __($message)]);
            $this->assertDatabaseMissing('transactions', ['staff_note' => 'CASH-CHECKOUT']);
        }
        $input['payment'][0]['amount'] = '15';
        unset($input['payment'][0]['cash_tendered']);
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('payment.cash_amount_required')]);
        $this->assertDatabaseMissing('transactions', ['staff_note' => 'CASH-CHECKOUT']);
        $input['payment'][0]['amount'] = '20';
        $input['payment'][0]['cash_tendered'] = '20';
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $sale = Transaction::where('staff_note', 'CASH-CHECKOUT')->firstOrFail();
        $this->assertEquals(20, $sale->payment_lines()->where('is_return', 0)->firstOrFail()->amount);
        $this->assertEquals(5, $sale->payment_lines()->where('is_return', 1)->firstOrFail()->amount);
        $this->assertSame('paid', $sale->payment_status);

        $originalPosSettings = $business->pos_settings;
        $business->update(['pos_settings' => json_encode(['disable_card' => 1])]);
        $input['staff_note'] = 'CARD-DISABLED-CHECKOUT';
        $input['change_return'] = 0;
        foreach ([
            [['amount' => 15, 'method' => 'card']],
            [['amount' => 10, 'cash_tendered' => 10, 'method' => 'cash'], ['amount' => 5, 'method' => 'card']],
        ] as $payments) {
            $input['payment'] = $payments + ['change_return' => ['method' => 'cash']];
            $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
                ->assertOk()->assertJson(['success' => 0, 'msg' => __('payment.pos_card_disabled')]);
            $this->assertDatabaseMissing('transactions', ['staff_note' => 'CARD-DISABLED-CHECKOUT']);
        }
        $business->update(['pos_settings' => $originalPosSettings]);
        $input['staff_note'] = 'CARD-ENABLED-CHECKOUT';
        $input['payment'] = [['amount' => 15, 'method' => 'card'], 'change_return' => ['method' => 'cash']];
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $this->assertSame('card', Transaction::where('staff_note', 'CARD-ENABLED-CHECKOUT')->firstOrFail()
            ->payment_lines()->where('is_return', 0)->firstOrFail()->method);
        $input['payment'] = [['amount' => '20', 'cash_tendered' => '20', 'method' => 'cash'], 'change_return' => ['method' => 'cash']];

        $changeAccount = \App\Account::create([
            'name' => 'Change payouts', 'business_id' => $business->id,
            'account_number' => 'CHANGE', 'created_by' => $owner->id,
        ]);
        $business->update(['common_settings' => [
            'change_return_method' => 'card',
            'default_account_mappings' => ['change_return' => $changeAccount->id],
        ]]);
        $input['staff_note'] = 'CONFIGURED-CHANGE-CHECKOUT';
        unset($input['payment']['change_return']);
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $configured = Transaction::where('staff_note', $input['staff_note'])->firstOrFail();
        $configuredReturn = $configured->payment_lines()->where('is_return', 1)->firstOrFail();
        $this->assertSame('cash', $configuredReturn->method);
        $this->assertEquals($changeAccount->id, $configuredReturn->account_id);
        $changeAccount->update(['is_closed' => 1]);
        $input['staff_note'] = 'INVALID-CHANGE-CHECKOUT';
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('business.change_return_account_invalid')]);
        $this->assertDatabaseMissing('transactions', ['staff_note' => $input['staff_note']]);
        $business->update(['common_settings' => []]);

        $input['staff_note'] = 'SPLIT-CASH-CHECKOUT';
        $input['payment'] = [
            ['amount' => '5', 'method' => 'card'],
            ['amount' => '20', 'method' => 'cash', 'cash_tendered' => '20'],
            'change_return' => ['method' => 'cash'],
        ];
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $split = Transaction::where('staff_note', 'SPLIT-CASH-CHECKOUT')->firstOrFail();
        $this->assertEquals(5, $split->payment_lines()->where('method', 'card')->firstOrFail()->amount);
        $this->assertEquals(20, $split->payment_lines()->where('method', 'cash')->where('is_return', 0)->firstOrFail()->amount);
        $this->assertEquals(10, $split->payment_lines()->where('is_return', 1)->firstOrFail()->amount);
        $this->assertSame('paid', $split->payment_status);

        $input['staff_note'] = 'CARD-ONLY-CHECKOUT';
        $input['change_return'] = 0;
        $input['payment'] = [['amount' => '15', 'method' => 'card'], 'change_return' => ['method' => 'cash']];
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $card = Transaction::where('staff_note', 'CARD-ONLY-CHECKOUT')->firstOrFail();
        $this->assertEquals(15, $card->payment_lines()->where('method', 'card')->firstOrFail()->amount);

        $receipt = \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $fixture->location_id,
            'phone_number' => '254712345678', 'amount' => 20, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'CHECKOUTCHANGE',
            'c2b_receipt_id' => 'CHECKOUTCHANGE', 'account_reference' => 'CHECKOUTCHANGE',
        ]);
        $manualLine = [
            'method' => 'mpesa', 'amount' => '20', 'mpesa_payment_id' => $receipt->id,
            'mpesa_receipt_number' => $receipt->mpesa_receipt_number,
            'mpesa_phone' => $receipt->phone_number, 'mpesa_status' => 'paid',
        ];
        $input['staff_note'] = 'MANUAL-MPESA-CHECKOUT';
        $input['payment'] = [$manualLine, 'change_return' => ['method' => 'cash']];
        $input['change_return'] = 5;
        $input['mpesa_change_given'] = 1;
        $input['mpesa_change_approval'] = str_repeat('x', 64);
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('payment.c2b_change_approval_required')]);
        $this->assertDatabaseMissing('transactions', ['staff_note' => 'MANUAL-MPESA-CHECKOUT']);
        $this->assertNull($receipt->fresh()->consumed_by_transaction_id);
        $supervisor = User::factory()->create([
            'business_id' => $business->id, 'is_pos_supervisor' => true, 'status' => 'active', 'allow_login' => 1,
            'pos_supervisor_pin' => bcrypt('654321'),
        ]);
        $supervisor->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('location.'.$fixture->location_id));
        $input['mpesa_change_approval'] = $this->requestManualMpesaApproval(
            $fixture, [$manualLine, ['method' => 'cash', 'amount' => 5, 'is_return' => 1]], '654321'
        )->assertOk()->json('token');
        DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
                ->assertOk()->assertJson(['success' => 1]);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $manual = Transaction::where('staff_note', 'MANUAL-MPESA-CHECKOUT')->firstOrFail();
        $this->assertEquals($manual->id, $receipt->fresh()->consumed_by_transaction_id);
        $this->assertEquals(20, $manual->payment_lines()->where('method', 'mpesa')->firstOrFail()->amount);
        $this->assertEquals(5, $manual->payment_lines()->where('is_return', 1)->firstOrFail()->amount);
        $this->assertNull(session('pos_mpesa_approvals.'.$input['mpesa_change_approval']));

        AdminSetting::first()->update([
            'business_central_enabled' => true, 'business_central_mpesa_auto_post_enabled' => true,
            'business_central_change_methods' => ['mpesa' => ['enabled' => false]],
        ]);
        $retainedReceipt = $receipt->replicate();
        $retainedReceipt->fill([
            'mpesa_receipt_number' => 'CHECKOUTRETAINED', 'c2b_receipt_id' => 'CHECKOUTRETAINED',
            'account_reference' => 'CHECKOUTRETAINED', 'consumed_by_transaction_id' => null, 'consumed_at' => null,
        ])->save();
        $manualLine['mpesa_payment_id'] = $retainedReceipt->id;
        $manualLine['mpesa_receipt_number'] = $retainedReceipt->mpesa_receipt_number;
        $input['staff_note'] = 'MANUAL-MPESA-RETAINED';
        $input['payment'] = [$manualLine, 'change_return' => ['method' => 'cash']];
        $input['change_return'] = 99;
        unset($input['mpesa_change_given']);
        $input['mpesa_excess_retained'] = 1;
        $input['mpesa_change_approval'] = $this->requestManualMpesaApproval(
            $fixture, [$manualLine, ['method' => 'cash', 'amount' => 0, 'is_return' => 1]], '654321'
        )->assertOk()->json('token');
        $balance = Contact::findOrFail($fixture->contact_id)->balance;
        DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
                ->assertOk()->assertJson(['success' => 1]);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $retained = Transaction::where('staff_note', 'MANUAL-MPESA-RETAINED')->firstOrFail();
        $this->assertEquals($retained->id, $retainedReceipt->fresh()->consumed_by_transaction_id);
        $this->assertEquals(20, $retained->payment_lines()->where('method', 'mpesa')->firstOrFail()->amount);
        $this->assertFalse($retained->payment_lines()->where('is_return', 1)->exists());
        $this->assertDatabaseMissing('cash_register_transactions', ['transaction_id' => $retained->id, 'pay_method' => 'cash']);
        $this->assertEquals($balance, Contact::findOrFail($fixture->contact_id)->balance);
        $this->assertSame('paid', $retained->payment_status);

        $details = app(\App\Utils\TransactionUtil::class)->getReceiptDetails(
            $retained->id, $retained->location_id, InvoiceLayout::where('business_id', $business->id)->firstOrFail(),
            app(\App\Utils\BusinessUtil::class)->getDetails($business->id), \App\BusinessLocation::findOrFail($retained->location_id), 'browser'
        );
        $this->assertSame(__('payment.c2b_retained_excess'), $details->total_due_label);
        $this->assertStringContainsString('5.00', $details->total_due);

        AdminSetting::first()->update(['business_central_enabled' => false]);
        $input['staff_note'] = 'POS-CREDIT-DISABLED';
        $input['is_credit_sale'] = 1;
        $input['payment'] = [];
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('payment.pos_credit_sale_disabled')]);
        $this->assertDatabaseMissing('transactions', ['staff_note' => 'POS-CREDIT-DISABLED']);
        $business->update(['pos_settings' => json_encode(['disable_credit_sale_button' => 0])]);
        $input['staff_note'] = 'POS-CREDIT-ENABLED';
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $credit = Transaction::where('staff_note', 'POS-CREDIT-ENABLED')->firstOrFail();
        $this->assertSame('due', $credit->payment_status);
        $this->assertFalse($credit->payment_lines()->exists());
        $business->update(['pos_settings' => json_encode(['disable_credit_sale_button' => 1])]);
        $input['staff_note'] = 'POS-CREDIT-REDISABLED';
        $this->actingAs($owner)->withSession($session)->postJson('http://localhost/test-pos-cash-checkout', $input)
            ->assertOk()->assertJson(['success' => 0, 'msg' => __('payment.pos_credit_sale_disabled')]);
        $this->assertDatabaseMissing('transactions', ['staff_note' => 'POS-CREDIT-REDISABLED']);
    }

    public function test_pos_credit_setting_hides_the_button_and_blocks_underpaid_payment_only_edits_by_default(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('POS-CREDIT-SETTING');
        $this->actingAs(User::findOrFail($business->owner_id));
        $template = strstr(file_get_contents(resource_path('views/sale_pos/partials/pos_form_actions.blade.php')), '<script>', true);
        $defaults = app(\App\Utils\BusinessUtil::class)->defaultPosSettings();
        unset($defaults['disable_credit_sale_button']);
        foreach ([null, 1, 0] as $disabled) {
            $settings = $defaults;
            if ($disabled !== null) $settings['disable_credit_sale_button'] = $disabled;
            $business->update(['pos_settings' => json_encode($settings)]);
            $html = \Illuminate\Support\Facades\Blade::render($template, ['pos_settings' => $settings, 'payment_types' => ['cash' => 'Cash']], true);
            if ($disabled === 0) {
                $this->assertStringContainsString('data-pay_method="credit_sale"', $html);
            } else {
                $this->assertStringNotContainsString('data-pay_method="credit_sale"', $html);
            }
            $checkout = app(\App\Services\PosCashCheckout::class);
            foreach ([
                [[], true],
                [[['method' => 'card', 'amount' => 14]], false],
                [[['method' => 'card', 'amount' => 15], ['method' => 'cash', 'amount' => 1, 'is_return' => 1]], false],
            ] as [$payments, $isCredit]) {
                if ($disabled === 0) {
                    $checkout->validateCreditSale($sale, $payments, $isCredit, false);
                } else {
                    try {
                        $checkout->validateCreditSale($sale, $payments, $isCredit, false);
                        $this->fail('Disabled POS credit must reject short payment and forged credit flags.');
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        $this->assertSame(__('payment.pos_credit_sale_disabled'), $e->errors()['payment'][0]);
                    }
                }
            }
            $checkout->validateCreditSale($sale, [['method' => 'card', 'amount' => 15]], false, false);
            $direct = clone $sale;
            $direct->is_direct_sale = 1;
            $checkout->validateCreditSale($direct, [], true, false);
            $suspended = clone $sale;
            $suspended->is_suspend = 1;
            $checkout->validateCreditSale($suspended, [], true, false);
        }
        $business->update(['pos_settings' => '{}']);
        $onlyUpdate = new \ReflectionMethod(\App\Http\Controllers\SellPosController::class, 'onlyUpdatePayment');
        foreach ([
            ['status' => 'final', 'is_credit_sale' => 1],
            ['status' => 'final', 'payment' => [['method' => 'card', 'amount' => 14]]],
        ] as $input) {
            try {
                $onlyUpdate->invoke(app(\App\Http\Controllers\SellPosController::class), $sale, $input);
                $this->fail('Payment-only POS edits must enforce the credit-sale setting.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertSame(__('payment.pos_credit_sale_disabled'), $e->errors()['payment'][0]);
            }
        }
    }

    public function test_bc_add_sale_posts_without_a_local_payment_even_if_a_hidden_payment_was_submitted(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        Http::fake();
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $fixture = $makeSale('PAYMENT-FIXTURE');
        $line = $fixture->sell_lines->first();
        $line->product->update(['enable_stock' => false]);
        $owner = User::findOrFail($business->owner_id);
        foreach (['direct_sell.access', 'access_all_locations'] as $name) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name));
        }
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('isSubscribed', 'isQuotaAvailable')->andReturn(true);
        $module->shouldReceive('isModuleEnabled')->andReturn(false);
        $module->shouldReceive('getModuleData')->andReturn([]);
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        $notification = \Mockery::mock(\App\Utils\NotificationUtil::class);
        $notification->shouldReceive('autoSendNotification')->andReturn(null);
        $this->app->instance(\App\Utils\NotificationUtil::class, $notification);
        $audit = \Mockery::mock(\App\Services\SellPostingAuditService::class);
        $audit->shouldReceive('reconcileTransaction')->andReturn([]);
        $this->app->instance(\App\Services\SellPostingAuditService::class, $audit);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-bc-unpaid-sale',
            [\App\Http\Controllers\SellPosController::class, 'store']
        );
        $this->actingAs($owner)->withSession([
            'user.business_id' => $business->id, 'user.id' => $owner->id,
            'business.accounting_method' => 'fifo',
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ])->post('http://localhost/test-bc-unpaid-sale', [
            'is_direct_sale' => 1, 'status' => 'final', 'staff_note' => 'UNPAID-ADD-SALE',
            'contact_id' => $fixture->contact_id, 'location_id' => $fixture->location_id,
            'discount_type' => 'fixed', 'discount_amount' => 0, 'tax_rate_id' => null,
            'final_total' => 15, 'payment_status' => 'paid',
            'payment' => [['amount' => 15, 'method' => 'cash']],
            'products' => [[
                'product_id' => $line->product_id, 'variation_id' => $line->variation_id,
                'quantity' => 1, 'unit_price' => 15, 'unit_price_inc_tax' => 15,
                'line_discount_type' => 'fixed', 'line_discount_amount' => 0,
                'item_tax' => 0, 'tax_id' => null, 'enable_stock' => 0,
                'product_type' => 'single', 'product_unit_id' => $line->product->unit_id,
            ]],
        ])->assertRedirect()->assertSessionHas('status.success', 1);
        $sale = Transaction::where('staff_note', 'UNPAID-ADD-SALE')->firstOrFail();
        $this->assertSame('due', $sale->payment_status);
        $this->assertSame(0, $sale->payment_lines()->count());
    }

    public function test_direct_sale_payment_status_tracks_bc_partial_closed_and_reopened_invoices_without_cash_receipts(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('LEDGER-1');
        $sale->update(['is_direct_sale' => true, 'payment_status' => 'due']);
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'bc_number' => 'BC-INV-1', 'status' => 'synced',
        ]);
        $posSale = $makeSale('COUNTER-1');
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $posSale->id,
            'bc_number' => 'BC-POS-1', 'status' => 'synced',
        ]);
        $remaining = 15;
        $open = true;
        Http::fake([
            '*posCustomerInvoiceLedgers*' => function () use (&$remaining, &$open) {
                return Http::response(['value' => [[
                    'customerNumber' => 'CUS003018', 'documentNumber' => 'BC-INV-1',
                    'amount' => 15, 'remainingAmount' => $remaining, 'open' => $open,
                ]]]);
            },
        ]);
        $util = app(\App\Utils\TransactionUtil::class);
        foreach ([
            [15, true, 'due', 0],
            [6, true, 'partial', 9],
            [0, true, 'partial', 15],
            [0, false, 'paid', 15],
            [15, true, 'due', 0],
        ] as [$remaining, $open, $status, $paid]) {
            $this->assertSame(1, app(BusinessCentralSyncService::class)->syncInvoicePayments());
            $this->assertSame($status, $sale->fresh()->payment_status);
            $this->assertSame($status, $util->calculatePaymentStatus($sale->id));
            $this->assertEquals($paid, $util->getTotalPaid($sale->id));
            $this->assertEquals(15 + $remaining, $util->getSellTotals($business->id)['invoice_due']);
        }
        $this->assertSame('paid', $posSale->fresh()->payment_status);
        $this->assertSame(0, \App\TransactionPayment::count());
        $this->assertSame(0, \App\CashRegisterTransaction::count());
        Http::assertSent(fn ($request) => str_contains(
            urldecode($request->url()),
            "customerNumber eq 'CUS003018' and documentNumber eq 'BC-INV-1'"
        ));
        Http::assertNotSent(fn ($request) => str_contains(urldecode($request->url()), 'BC-POS-1'));
    }

    public function test_invalid_bc_ledger_data_never_marks_a_direct_sale_paid(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('LEDGER-2');
        $sale->update(['is_direct_sale' => true, 'payment_status' => 'due']);
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'bc_number' => 'BC-INV-2', 'status' => 'synced',
        ]);
        foreach ([
            [['customerNumber' => 'OTHER', 'documentNumber' => 'BC-INV-2', 'amount' => 15, 'remainingAmount' => 0, 'open' => false]],
            [['customerNumber' => 'CUS003018', 'documentNumber' => 'BC-INV-2', 'amount' => 15, 'open' => false]],
            [['customerNumber' => 'CUS003018', 'documentNumber' => 'BC-INV-2', 'amount' => 15, 'remainingAmount' => 6, 'open' => false]],
        ] as $rows) {
            Http::fake(['*posCustomerInvoiceLedgers*' => Http::response(['value' => $rows])]);
            try {
                app(BusinessCentralSyncService::class)->syncInvoicePayments();
                $this->fail('Invalid ledger data must be reported.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('BC', $exception->getMessage());
            }
            $this->assertSame('due', $sale->fresh()->payment_status);
            $this->assertNull($sale->fresh()->bc_invoice_payment_synced_at);
        }
    }

    public function test_due_pos_sales_follow_bc_balances_without_creating_or_double_counting_payments(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_pos_balance_sync_enabled' => true]);
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('POS-CREDIT');
        $sale->update(['payment_status' => 'partial']);
        $sale->payment_lines()->create([
            'business_id' => $business->id, 'amount' => 5, 'method' => 'cash',
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        $paidCounterSale = $makeSale('POS-PAID');
        foreach ([[$sale, 'BC-CREDIT'], [$paidCounterSale, 'BC-PAID']] as [$transaction, $number]) {
            BusinessCentralMapping::create([
                'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $transaction->id,
                'bc_number' => $number, 'status' => 'synced',
            ]);
        }
        $remaining = 15;
        $open = true;
        Http::fake([
            '*posCustomerInvoiceLedgers*' => function () use (&$remaining, &$open) {
                return Http::response(['value' => [[
                    'customerNumber' => 'CUS003018', 'documentNumber' => 'BC-CREDIT',
                    'amount' => 15, 'remainingAmount' => $remaining, 'open' => $open,
                ]]]);
            },
        ]);
        $util = app(\App\Utils\TransactionUtil::class);
        foreach ([
            [15, true, 'due', 0],
            [6, true, 'partial', 9],
            [0, false, 'paid', 15],
            [15, true, 'due', 0],
        ] as [$remaining, $open, $status, $paid]) {
            $this->assertSame(1, app(BusinessCentralSyncService::class)->syncInvoicePayments());
            $this->assertSame($status, $sale->fresh()->payment_status);
            $this->assertSame($status, $util->calculatePaymentStatus($sale->id));
            $this->assertEquals($paid, $util->getTotalPaid($sale->id));
        }
        $this->assertSame(1, $sale->payment_lines()->count());
        $this->assertSame(0, \App\CashRegisterTransaction::count());
        $this->assertNull($paidCounterSale->fresh()->bc_invoice_payment_synced_at);
        $newDueSale = $makeSale('POS-NEW-DUE');
        $newDueSale->update(['payment_status' => 'due']);
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $newDueSale->id,
            'bc_number' => 'BC-NEW-DUE', 'status' => 'synced',
        ]);
        AdminSetting::first()->update(['business_central_pos_balance_sync_enabled' => false]);
        $remaining = 0;
        $open = false;
        $this->assertSame(1, app(BusinessCentralSyncService::class)->syncInvoicePayments());
        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertNull($newDueSale->fresh()->bc_invoice_payment_synced_at);
        Http::assertNotSent(fn ($request) => str_contains(urldecode($request->url()), 'BC-NEW-DUE'));
        Http::assertNotSent(fn ($request) => str_contains(urldecode($request->url()), 'BC-PAID'));
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        try {
            $sale->fresh()->payment_lines()->create([
                'business_id' => $business->id, 'amount' => 10, 'method' => 'cash',
                'paid_on' => now(), 'created_by' => $business->owner_id,
            ]);
            $this->fail('A BC-managed POS invoice cannot be settled locally.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->assertFalse($sale->fresh()->usesBusinessCentralPayments());
        $this->assertEquals(5, $util->getTotalPaid($sale->id));
    }

    public function test_missing_bc_ledger_preserves_unverified_pos_payment_status(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_pos_balance_sync_enabled' => true]);
        $sale = ($this->createSaleFixture($business))('POS-MISSING');
        $sale->update(['payment_status' => 'partial']);
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'bc_number' => 'BC-MISSING-POS', 'status' => 'synced',
        ]);
        Http::fake(['*posCustomerInvoiceLedgers*' => Http::response(['value' => []])]);
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncInvoicePayments());
        $this->assertSame('partial', $sale->fresh()->payment_status);
        $this->assertNull($sale->fresh()->bc_invoice_payment_synced_at);
        $this->assertFalse($sale->fresh()->usesBusinessCentralPayments());
        $this->assertStringContainsString('unresolved', $sale->fresh()->businessCentralSaleMapping->last_error);
    }

    public function test_pos_balance_sync_is_opt_in(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_pos_balance_sync_enabled' => false]);
        $this->assertFalse(AdminSetting::first()->business_central_pos_balance_sync_enabled);
        $sale = ($this->createSaleFixture($business))('POS-OPT-IN');
        $sale->update(['payment_status' => 'due']);
        BusinessCentralMapping::create([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'bc_number' => 'BC-OPT-IN', 'status' => 'synced',
        ]);
        Http::fake();
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncInvoicePayments());
        $this->assertNull($sale->fresh()->bc_invoice_payment_synced_at);
        Http::assertNothingSent();
    }

    public function test_sales_due_dashboard_uses_bc_balances_without_offering_local_settlement(): void
    {
        $business = $this->configureIntegration();
        $owner = User::findOrFail($business->owner_id);
        foreach (['access_all_locations', 'sell.create'] as $permission) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }
        $base = [
            'business_id' => $business->id, 'type' => 'sell', 'sub_type' => null,
            'customer' => 'Customer', 'supplier_business_name' => null,
            'final_total' => 15, 'total_paid' => 5, 'is_direct_sale' => 0,
            'bc_invoice_remaining_amount' => null, 'bc_invoice_payment_synced_at' => null,
        ];
        $rows = collect([
            array_replace($base, ['id' => 1, 'invoice_no' => 'POS-BC',
                'bc_invoice_remaining_amount' => 6, 'bc_invoice_payment_synced_at' => now()->toDateTimeString()]),
            array_replace($base, ['id' => 2, 'invoice_no' => 'POS-LOCAL']),
            array_replace($base, ['id' => 3, 'invoice_no' => 'ADD-SALE', 'is_direct_sale' => 1]),
        ])->map(function ($attributes) {
            $transaction = new Transaction();
            $transaction->setRawAttributes($attributes, true);

            return $transaction;
        });
        $table = new \Yajra\DataTables\CollectionDataTable($rows);
        \Yajra\DataTables\Facades\DataTables::shouldReceive('of')->once()->andReturnUsing(function ($query) use ($table) {
            $this->assertStringContainsString('"transactions"."payment_status" != ?', $query->toSql());
            $this->assertStringContainsString('"transactions"."status" = ?', $query->toSql());
            $this->assertStringContainsString('"transactions"."is_suspend" = ?', $query->toSql());
            $this->assertContains('final', $query->getBindings());
            $this->assertContains(false, $query->getBindings());
            $this->assertContains('paid', $query->getBindings());

            return $table;
        });
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-sales-payment-dues', [\App\Http\Controllers\HomeController::class, 'getSalesPaymentDues']
        );
        $response = $this->actingAs($owner)->withSession(['user.business_id' => $business->id])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get('http://localhost/test-sales-payment-dues')->assertOk();
        $data = $response->json('data');
        $this->assertCount(3, $data);
        foreach ($data as $row) {
            $this->assertCount(4, $row);
        }
        $this->assertStringContainsString('>6</span>', $data[0][2]);
        $this->assertSame('', $data[0][3]);
        $this->assertStringContainsString('>10</span>', $data[1][2]);
        $this->assertStringContainsString('add_payment_modal', $data[1][3]);
        $this->assertStringContainsString('>15</span>', $data[2][2]);
        $this->assertSame('', $data[2][3]);
    }

    public function test_sales_totals_use_bc_remaining_for_managed_invoices(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $paidPos = $makeSale('POS-TOTAL-PAID');
        $paidPos->update([
            'payment_status' => 'paid', 'bc_invoice_remaining_amount' => 0,
            'bc_invoice_payment_synced_at' => now(),
        ]);
        $partialPos = $makeSale('POS-TOTAL-PARTIAL');
        $partialPos->update([
            'payment_status' => 'partial', 'bc_invoice_remaining_amount' => 6,
            'bc_invoice_payment_synced_at' => now(),
        ]);
        $localPos = $makeSale('POS-TOTAL-LOCAL');
        $localPos->payment_lines()->create([
            'business_id' => $business->id, 'amount' => 5, 'method' => 'cash',
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        $direct = $makeSale('ADD-SALE-TOTAL');
        $direct->payment_lines()->create([
            'business_id' => $business->id, 'amount' => 5, 'method' => 'cash',
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        $direct->update([
            'is_direct_sale' => true, 'bc_invoice_remaining_amount' => 0,
            'bc_invoice_payment_synced_at' => now(),
        ]);
        $util = app(\App\Utils\TransactionUtil::class);
        $totals = $util->getSellTotals($business->id, now()->toDateString(), now()->toDateString(), $paidPos->location_id);
        $this->assertEquals(60, $totals['total_sell_inc_tax']);
        $this->assertEquals(16, $totals['invoice_due']);
        $direct->update(['bc_invoice_remaining_amount' => 4]);
        $this->assertEquals(20, $util->getSellTotals($business->id)['invoice_due']);
        $direct->update(['bc_invoice_payment_synced_at' => null]);
        $this->assertEquals(31, $util->getSellTotals($business->id)['invoice_due']);
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->assertEquals(50, $util->getSellTotals($business->id)['invoice_due']);
    }

    public function test_pos_balance_sync_migration_preserves_legacy_setting(): void
    {
        $this->configureIntegration();
        $migration = require database_path('migrations/2026_12_10_000001_add_bc_pos_balance_sync_setting.php');
        foreach ([true, false] as $legacySetting) {
            config(['services.business_central_pos_balance_sync' => $legacySetting]);
            $migration->down();
            $migration->up();
            $this->assertSame($legacySetting, AdminSetting::first()->business_central_pos_balance_sync_enabled);
        }
    }

    public function test_bc_managed_pos_sales_reject_edits_and_preserve_local_payment_history(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('POS-CREDIT-EDIT');
        $payment = $sale->payment_lines()->create([
            'business_id' => $business->id, 'amount' => 5, 'method' => 'cash',
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        $sale->update([
            'payment_status' => 'partial', 'bc_invoice_amount' => 15,
            'bc_invoice_remaining_amount' => 10, 'bc_invoice_open' => true,
            'bc_invoice_payment_synced_at' => now(),
        ]);
        $owner = User::findOrFail($business->owner_id);
        foreach (['sell.update', 'edit_sell_payment', 'delete_sell_payment'] as $permission) {
            $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }
        \Illuminate\Support\Facades\Route::middleware('web')->put(
            '/test-bc-pos-edit/{id}', [\App\Http\Controllers\SellPosController::class, 'update']
        );
        \Illuminate\Support\Facades\Route::middleware('web')->delete(
            '/test-bc-pos-payment/{id}', [\App\Http\Controllers\TransactionPaymentController::class, 'destroy']
        );
        $this->actingAs($owner)->withSession(['user.business_id' => $business->id])
            ->put('http://localhost/test-bc-pos-edit/'.$sale->id, [])
            ->assertJson(['success' => 0]);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->delete('http://localhost/test-bc-pos-payment/'.$payment->id)
            ->assertJson(['success' => false])
            ->assertJsonFragment(['msg' => 'This invoice is settled in Business Central. Its local payment history cannot be deleted.']);
        $this->assertDatabaseHas('transaction_payments', ['id' => $payment->id, 'amount' => 5]);
    }

    public function test_add_sale_historical_payment_deletion_remains_available(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('ADD-SALE-HISTORY');
        $payment = $sale->payment_lines()->create([
            'business_id' => $business->id, 'amount' => 5, 'method' => 'cash',
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        $sale->update(['is_direct_sale' => true]);
        $owner = User::findOrFail($business->owner_id);
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('delete_sell_payment'));
        \Illuminate\Support\Facades\Route::middleware('web')->delete(
            '/test-add-sale-history/{id}', [\App\Http\Controllers\TransactionPaymentController::class, 'destroy']
        );
        $this->actingAs($owner)->withSession(['user.business_id' => $business->id])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->delete('http://localhost/test-add-sale-history/'.$payment->id)
            ->assertJson(['success' => true]);
        $this->assertDatabaseMissing('transaction_payments', ['id' => $payment->id]);
    }

    public function test_missing_bc_invoices_remain_unresolved_without_blocking_other_balances_or_reposting(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $missing = $makeSale('OLD-INVOICE');
        $valid = $makeSale('CURRENT-INVOICE');
        $previouslyVerified = $makeSale('PREVIOUSLY-VERIFIED');
        foreach ([
            [$missing, 'BC-MISSING'], [$valid, 'BC-CURRENT'], [$previouslyVerified, 'BC-VERIFIED'],
        ] as [$sale, $number]) {
            $sale->update(['is_direct_sale' => true]);
            BusinessCentralMapping::create([
                'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
                'bc_number' => $number, 'status' => 'synced',
            ]);
        }
        $previouslyVerified->update([
            'bc_invoice_amount' => 15, 'bc_invoice_remaining_amount' => 0,
            'bc_invoice_open' => false, 'bc_invoice_payment_synced_at' => now()->subDay(),
        ]);
        $previousCheck = $previouslyVerified->fresh()->bc_invoice_payment_synced_at;
        $missingEntriesRestored = false;
        Http::fake([
            '*posCustomerInvoiceLedgers*' => function ($request) use (&$missingEntriesRestored) {
                $query = [];
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                preg_match("/documentNumber eq '([^']+)'/", $query['$filter'], $match);
                if (! $missingEntriesRestored && $match[1] !== 'BC-CURRENT') {
                    return Http::response(['value' => []]);
                }

                return Http::response(['value' => [[
                    'customerNumber' => 'CUS003018', 'documentNumber' => $match[1],
                    'amount' => 15, 'remainingAmount' => 6, 'open' => true,
                ]]]);
            },
        ]);
        $service = \Mockery::mock(BusinessCentralSyncService::class, [app(ProductUtil::class)])->makePartial();
        $service->shouldReceive('syncItems', 'syncCustomers', 'syncVendors', 'syncPurchaseInvoices',
            'syncSalespeople', 'syncInventory', 'syncPendingSales')->andReturn(0);
        $result = $service->syncAll();
        $this->assertSame(1, $result['invoice_payments']);
        $this->assertSame(2, $result['invoice_payments_unresolved']);
        $this->assertSame('warning', BusinessCentralSyncService::syncStatus()['state']);
        $this->assertStringContainsString('BC-MISSING', AdminSetting::first()->business_central_last_error);
        $this->assertSame('due', $missing->fresh()->payment_status);
        $this->assertNull($missing->fresh()->bc_invoice_payment_synced_at);
        $this->assertSame('partial', $valid->fresh()->payment_status);
        $this->assertEquals(6, $valid->fresh()->bc_invoice_remaining_amount);
        $this->assertSame('paid', $previouslyVerified->fresh()->payment_status);
        $this->assertEquals($previousCheck, $previouslyVerified->fresh()->bc_invoice_payment_synced_at);
        $mapping = BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $missing->id)->firstOrFail();
        $this->assertSame('synced', $mapping->status);
        $this->assertStringContainsString('unresolved', $mapping->last_error);
        $this->assertTrue($service->syncSale($missing->fresh()));
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');

        $missingEntriesRestored = true;
        $result = $service->syncAll();
        $this->assertSame(3, $result['invoice_payments']);
        $this->assertSame(0, $result['invoice_payments_unresolved']);
        $this->assertSame('succeeded', BusinessCentralSyncService::syncStatus()['state']);
        $this->assertNull(AdminSetting::first()->business_central_last_error);
        $this->assertNull($mapping->fresh()->last_error);
        $this->assertSame(0, \App\TransactionPayment::count());
    }

    public function test_direct_sale_rejects_local_payments_but_pos_and_disabled_bc_keep_their_payment_behavior(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\SellCreatedOrModified::class]);
        $business = $this->configureIntegration();
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('LEDGER-3');
        $sale->update(['is_direct_sale' => true]);
        $util = app(\App\Utils\TransactionUtil::class);
        $this->assertSame('due', $util->updatePaymentStatus($sale->id));
        $payment = [
            'business_id' => $business->id, 'amount' => 15, 'method' => 'cash',
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ];
        try {
            $sale->payment_lines()->create($payment);
            $this->fail('Local payments must not settle BC Add Sale invoices.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }
        try {
            $util->payAtOnce(new \App\TransactionPayment([
                'payment_for' => $sale->contact_id, 'amount' => 15, 'business_id' => $business->id,
            ]), 'sell');
            $this->fail('Bulk customer payments must not bypass the BC invoice payment rule.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }
        $pos = $makeSale('COUNTER-2');
        $pos->payment_lines()->create($payment);
        $this->assertSame('paid', $util->updatePaymentStatus($pos->id));
        $this->assertEquals(15, $util->getTotalPaid($pos->id));
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $sale->payment_lines()->create($payment);
        $this->assertSame('paid', $util->updatePaymentStatus($sale->id));
        Http::fake();
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncInvoicePayments());
        Http::assertNothingSent();
    }

    public function test_confirmed_mpesa_is_applied_after_invoice_posting_and_retried_without_deleting_invoice(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_payment_method' => 'MPESA',
            'business_central_mpesa_auto_post_enabled' => true,
        ]);
        $sale = ($this->createSaleFixture($business))('MPESA-BC');
        $sale->update(['is_direct_sale' => false]);
        $payment = \App\MpesaPayment::create([
            'business_id' => $business->id, 'phone_number' => '254712345678',
            'amount' => 15, 'payment_type' => 'sell', 'transaction_status' => 'paid',
            'mpesa_receipt_number' => 'TESTRECEIPT1', 'checkout_request_id' => 'TESTCHECKOUT1',
            'account_reference' => 'MPESA-BC', 'consumed_by_transaction_id' => $sale->id,
        ]);
        $operations = [];
        $failPayment = true;
        Http::fake(function ($request) use (&$operations, &$failPayment) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            $operations[] = $operation;
            if ($operation === 'ApplyConfirmedMpesaPayment' && $failPayment) {
                return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><soap:Fault><faultstring>Payment posting unavailable</faultstring></soap:Fault></soap:Body></soap:Envelope>', 500);
            }
            return Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration"><return_value>{"success":true,"id":"posted-mpesa-id","number":"BC-MPESA"}</return_value></'.$operation.'_Result></soap:Body></soap:Envelope>',
                200, ['Content-Type' => 'text/xml']
            );
        });
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('The BC payment error must be surfaced.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Payment posting unavailable', $e->getMessage());
        }
        $this->assertSame(['PostSaleV4', 'ApplyConfirmedMpesaPayment'], $operations);
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'failed', 'bc_id' => 'posted-mpesa-id',
        ]);
        $failPayment = false;
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSent(function ($request) {
            if (! str_contains($request->header('SOAPAction')[0], ':ApplyConfirmedMpesaPayment')) {
                return false;
            }
            $xml = simplexml_load_string($request->body());
            $payload = json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true);
            return $payload['invoiceId'] === 'posted-mpesa-id'
                && $payload['receiptNumber'] === 'TESTRECEIPT1'
                && $payload['amount'] === 15
                && $payload['paymentMethodCode'] === 'MPESA';
        });
        $before = count($operations);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertSame(['ApplyConfirmedMpesaPayment'], array_slice($operations, $before));
        AdminSetting::first()->update(['business_central_mpesa_auto_post_enabled' => false]);
        $before = count($operations);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertCount($before, $operations);
        $this->assertSame('MPESA', AdminSetting::first()->business_central_mpesa_payment_method);
        AdminSetting::first()->update(['business_central_mpesa_auto_post_enabled' => true]);
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $before = count($operations);
        $this->assertFalse(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertCount($before, $operations);
        $this->assertSame('paid', $payment->fresh()->transaction_status);
    }

    public function test_manually_selected_mpesa_receipt_is_applied_to_bc_with_its_transaction_code(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_payment_method' => 'MPESA',
            'business_central_mpesa_auto_post_enabled' => true,
        ]);
        $sale = ($this->createSaleFixture($business))('MANUAL-MPESA-BC');
        $sale->update(['is_direct_sale' => false]);
        $receipt = \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $sale->location_id,
            'phone_number' => '254712345678', 'amount' => 15, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'MANUAL12345',
            'c2b_receipt_id' => 'MANUAL12345', 'account_reference' => 'C2B-MANUAL12345',
            'consumed_by_transaction_id' => $sale->id, 'consumed_at' => now(),
        ]);
        $operations = [];
        Http::fake(function ($request) use (&$operations) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            $operations[] = $operation;

            return Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration"><return_value>{"success":true,"id":"manual-invoice-id","number":"BC-MANUAL"}</return_value></'.$operation.'_Result></soap:Body></soap:Envelope>',
                200, ['Content-Type' => 'text/xml']
            );
        });

        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertSame(['PostSaleV4', 'ApplyConfirmedMpesaPayment'], $operations);
        Http::assertSent(function ($request) {
            if (! str_contains($request->header('SOAPAction')[0], ':ApplyConfirmedMpesaPayment')) {
                return false;
            }
            $xml = simplexml_load_string($request->body());
            $payload = json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true);

            return $payload['invoiceId'] === 'manual-invoice-id'
                && $payload['receiptNumber'] === 'MANUAL12345'
                && $payload['amount'] === 15
                && $payload['paymentMethodCode'] === 'MPESA';
        });
        $this->assertSame($sale->id, $receipt->fresh()->consumed_by_transaction_id);
    }

    public function test_pending_mpesa_is_not_applied_and_confirmed_payment_requires_bc_settings(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true,
        ]);
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('PENDING-MPESA-BC');
        $sale->update(['is_direct_sale' => false]);
        $payment = \App\MpesaPayment::create([
            'business_id' => $business->id, 'phone_number' => '254712345678', 'amount' => 15,
            'payment_type' => 'sell', 'transaction_status' => 'pending',
            'mpesa_receipt_number' => 'TESTRECEIPT2', 'account_reference' => 'PENDING-MPESA-BC',
            'consumed_by_transaction_id' => $sale->id,
        ]);
        Http::fake(['https://bc.test/soap' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><PostSaleV4_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration"><return_value>{"success":true,"id":"pending-invoice-id","number":"BC-PENDING"}</return_value></PostSaleV4_Result></soap:Body></soap:Envelope>',
            200, ['Content-Type' => 'text/xml']
        ), '*' => Http::response(['value' => []])]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSentCount(1);
        $payment->update(['transaction_status' => 'paid']);
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('Confirmed payments must not silently skip missing BC settings.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('BC Payment Settings', $e->getMessage());
        }
        Http::assertSentCount(1);
        $sale->update(['is_direct_sale' => true]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertNotSent(fn ($request) => str_contains($request->header('SOAPAction')[0] ?? '', ':ApplyConfirmedMpesaPayment'));

        $newSale = $makeSale('MISSING-BC-PAYMENT');
        $newSale->update(['is_direct_sale' => false]);
        $payment->update(['consumed_by_transaction_id' => $newSale->id]);
        BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $newSale->id)->delete();
        $requestCount = Http::recorded()->count();
        foreach (['method', 'codeunit'] as $missingSetting) {
            if ($missingSetting === 'codeunit') {
                AdminSetting::first()->update([
                    'business_central_mpesa_payment_method' => 'MPESA',
                    'business_central_sales_codeunit_url' => null,
                ]);
            }
            try {
                app(BusinessCentralSyncService::class)->syncSale($newSale);
                $this->fail('Missing BC payment configuration must block invoice posting.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('BC Payment Settings', $e->getMessage());
            }
        }
        Http::assertSentCount($requestCount);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_mpesa_auto_post_defaults_off_without_blocking_bc_invoice_posting(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_sales_codeunit_url' => 'https://bc.test/soap']);
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><PostSaleV4_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>{"success":true,"id":"toggle-off-id","number":"BC-TOGGLE-OFF"}</return_value></PostSaleV4_Result></soap:Body></soap:Envelope>',
            200, ['Content-Type' => 'text/xml']
        )]);
        $sale = ($this->createSaleFixture($business))('MPESA-TOGGLE-OFF');
        $sale->update(['is_direct_sale' => false]);
        \App\MpesaPayment::create([
            'business_id' => $business->id, 'phone_number' => '254712345678',
            'amount' => 15, 'payment_type' => 'sell', 'transaction_status' => 'paid',
            'mpesa_receipt_number' => 'TOGGLEOFF1', 'account_reference' => 'MPESA-TOGGLE-OFF',
            'consumed_by_transaction_id' => $sale->id,
        ]);
        BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->delete();
        $this->assertFalse(AdminSetting::first()->business_central_mpesa_auto_post_enabled);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSent(fn ($request) => str_contains($request->header('SOAPAction')[0] ?? '', ':PostSaleV4'));
        Http::assertNotSent(fn ($request) => str_contains($request->header('SOAPAction')[0] ?? '', ':ApplyConfirmedMpesaPayment'));
        $before = Http::recorded()->count();
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSentCount($before);
    }

    public function test_stk_receipt_cannot_be_used_twice_on_one_sale(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $sale = ($this->createSaleFixture($business))('STK-DUPLICATE-LINES');
        $sale->update(['is_direct_sale' => false]);
        $receipt = \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $sale->location_id,
            'phone_number' => '254712345678', 'amount' => 15, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'STKONCE001',
            'checkout_request_id' => 'stk-checkout-once', 'account_reference' => 'STK-ONCE',
        ]);
        DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            $existing = $sale->payment_lines()->create([
                'business_id' => $business->id, 'method' => 'mpesa', 'amount' => 15,
                'transaction_no' => 'STKONCE001', 'paid_on' => now(), 'created_by' => $business->owner_id,
            ]);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $receiptLine = ['method' => 'mpesa', 'amount' => 15, 'mpesa_receipt_number' => 'STKONCE001'];
        $checkoutLine = ['method' => 'mpesa', 'amount' => 15, 'checkout_request_id' => 'stk-checkout-once'];
        $idLine = ['method' => 'mpesa', 'amount' => 15, 'mpesa_payment_id' => $receipt->id];
        $existingLine = ['method' => 'mpesa', 'amount' => 15, 'payment_id' => $existing->id];
        $service = app(\App\Services\PosMpesaReceiptService::class);
        $service->validateUniquePayments($sale, [$receiptLine]);
        $other = $receipt->replicate();
        $other->fill([
            'mpesa_receipt_number' => 'STKOTHER01', 'checkout_request_id' => 'stk-checkout-other',
            'account_reference' => 'STK-OTHER',
        ])->save();
        $service->validateUniquePayments($sale, [$receiptLine, [
            'method' => 'mpesa', 'amount' => 15, 'mpesa_receipt_number' => 'STKOTHER01',
        ]]);
        foreach ([
            [$receiptLine, $receiptLine], [$receiptLine, $checkoutLine],
            [$existingLine, $checkoutLine], [$idLine, $receiptLine],
        ] as $lines) {
            try {
                DB::transaction(fn () => app(\App\Utils\TransactionUtil::class)->createOrUpdatePaymentLines(
                    $sale, $lines, $business->id, $business->owner_id, false
                ));
                $this->fail('The same M-Pesa payment must not fund multiple payment lines.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertSame(__('payment.mpesa_already_used'), $exception->errors()['payment'][0]);
            }
        }
        $this->assertNull($receipt->fresh()->consumed_by_transaction_id);
        $this->assertSame(1, $sale->payment_lines()->count());
    }

    public function test_direct_receipts_use_trusted_amounts_and_are_consumed_once_with_split_payments_and_change(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('C2B-SINGLE-USE');
        $receipt = \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $sale->location_id,
            'phone_number' => '254712345678', 'amount' => 20, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'DIRECT0001',
            'c2b_receipt_id' => 'DIRECT0001', 'account_reference' => 'DIRECT0001',
        ]);
        $line = [
            'method' => 'mpesa', 'amount' => 20, 'mpesa_payment_id' => $receipt->id,
            'mpesa_receipt_number' => 'DIRECT0001', 'mpesa_phone' => $receipt->phone_number,
        ];
        $service = app(\App\Services\PosMpesaReceiptService::class);
        $validate = fn ($transaction, $lines) => DB::transaction(fn () => $service->validateAndConsume($transaction, $lines, false));
        foreach ([
            [$line],
            [array_replace($line, ['amount' => 15])],
            [$line, $line, ['method' => 'cash', 'amount' => 25, 'is_return' => 1]],
            [$line, ['method' => 'mpesa', 'amount' => 5, 'is_return' => 1]],
            [array_replace($line, ['amount' => 10]), ['method' => 'cash', 'amount' => -5, 'is_return' => 1]],
        ] as $invalid) {
            try {
                $validate($sale, $invalid);
                $this->fail('Invalid direct receipt allocation must be rejected.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertNotEmpty($e->errors()['payment']);
            }
        }
        $this->assertNull($receipt->fresh()->consumed_by_transaction_id);
        $wrongBranchSale = $makeSale('C2B-WRONG-BRANCH');
        $wrongBranchSale->location_id += 100;
        try {
            $validate($wrongBranchSale, [$line, ['method' => 'cash', 'amount' => 5, 'is_return' => 1]]);
            $this->fail('Receipt finalization must reject the wrong branch.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.pos_mpesa_wrong_branch'), $e->getMessage());
        }
        DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            $supervisor = User::factory()->create([
                'business_id' => $business->id, 'is_pos_supervisor' => true,
                'password' => bcrypt('manual-change-password'), 'status' => 'active', 'allow_login' => 1,
            ]);
            $supervisor->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('location.'.$sale->location_id));
            $approvedPayments = [$line, ['method' => 'cash', 'amount' => 5, 'is_return' => 1]];
            $token = $this->requestManualMpesaApproval($sale, $approvedPayments, 'manual-change-password')->assertOk()->json('token');
            request()->merge(['mpesa_change_given' => 1, 'mpesa_change_approval' => $token]);
            DB::transaction(fn () => app(\App\Utils\TransactionUtil::class)->createOrUpdatePaymentLines(
                $sale, $approvedPayments,
                $business->id, $business->owner_id, false
            ));
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $this->assertEquals($sale->id, $receipt->fresh()->consumed_by_transaction_id);
        $this->assertDatabaseHas('transaction_payments', [
            'transaction_id' => $sale->id, 'transaction_no' => 'DIRECT0001', 'amount' => 20, 'method' => 'mpesa',
        ]);
        try {
            $validate($makeSale('C2B-REUSE'), [$line, ['method' => 'cash', 'amount' => 5, 'is_return' => 1]]);
            $this->fail('A receipt cannot be used on another sale.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.mpesa_already_used'), $e->getMessage());
        }
        $partial = $receipt->replicate();
        $partial->fill([
            'amount' => 10, 'c2b_receipt_id' => 'DIRECT0002', 'mpesa_receipt_number' => 'DIRECT0002',
            'account_reference' => 'DIRECT0002', 'consumed_by_transaction_id' => null, 'consumed_at' => null,
        ])->save();
        $splitSale = $makeSale('C2B-SPLIT');
        $splitLine = array_replace($line, ['amount' => 10, 'mpesa_payment_id' => $partial->id, 'mpesa_receipt_number' => 'DIRECT0002']);
        $validate($splitSale, [$splitLine, ['method' => 'cash', 'amount' => 5]]);
        $this->assertEquals($splitSale->id, $partial->fresh()->consumed_by_transaction_id);
    }

    public function test_shared_c2b_receipt_is_claimed_by_the_finalized_sale_only_once(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $makeSale = $this->createSaleFixture($business);
        $sale = $makeSale('C2B-SHARED-CLAIM');
        $cashier = User::findOrFail($business->owner_id);
        $this->actingAs($cashier);
        $receipt = \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => null, 'c2b_shared' => true,
            'phone_number' => '254712345678', 'amount' => 15, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'SHAREDSALE1',
            'c2b_receipt_id' => 'SHAREDSALE1', 'account_reference' => 'SHAREDSALE1',
        ]);
        $line = [
            'method' => 'mpesa', 'amount' => 15, 'mpesa_payment_id' => $receipt->id,
            'mpesa_receipt_number' => 'SHAREDSALE1',
        ];
        $service = app(\App\Services\PosMpesaReceiptService::class);
        try {
            DB::transaction(fn () => $service->validateAndConsume($sale, [$line], false));
            $this->fail('A cashier without branch access cannot claim a shared receipt.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.pos_mpesa_wrong_branch'), $e->getMessage());
        }
        $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('location.'.$sale->location_id));
        $this->actingAs($cashier->fresh());
        try {
            DB::transaction(function () use ($service, $sale, $line) {
                $service->validateAndConsume($sale, [$line], false);
                throw new \RuntimeException('Simulated sale failure');
            });
            $this->fail('The simulated failure should roll back the claim.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated sale failure', $e->getMessage());
        }
        $this->assertNull($receipt->fresh()->pos_location_id);
        $this->assertNull($receipt->fresh()->consumed_by_transaction_id);
        DB::transaction(fn () => $service->validateAndConsume($sale, [$line], false));
        $this->assertEquals($sale->location_id, $receipt->fresh()->pos_location_id);
        $this->assertEquals($sale->id, $receipt->fresh()->consumed_by_transaction_id);
        try {
            DB::transaction(fn () => $service->validateAndConsume($makeSale('C2B-SHARED-REUSE'), [$line], false));
            $this->fail('A claimed receipt cannot be reused.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.mpesa_already_used'), $e->getMessage());
        }
    }

    public function test_manual_mpesa_change_requires_password_or_pin_approval_even_when_other_supervisor_checks_are_off(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $business->update(['pos_settings' => json_encode(['require_pos_supervisor' => 0])]);
        $sale = ($this->createSaleFixture($business))('MANUAL-CHANGE-APPROVAL');
        $receipt = \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $sale->location_id,
            'phone_number' => '254712345678', 'amount' => 20, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'APPROVECHANGE1',
            'c2b_receipt_id' => 'APPROVECHANGE1', 'account_reference' => 'APPROVECHANGE1',
        ]);
        $payments = [
            ['method' => 'mpesa', 'amount' => 20, 'mpesa_payment_id' => $receipt->id, 'mpesa_receipt_number' => $receipt->mpesa_receipt_number],
            ['method' => 'cash', 'amount' => 5, 'is_return' => 1],
        ];
        $service = app(\App\Services\PosMpesaReceiptService::class);
        $check = fn () => DB::transaction(fn () => $service->validateAndConsume($sale, $payments, false));
        try {
            $check();
            $this->fail('An unapproved overpaid manual receipt must not be consumed.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.c2b_change_approval_required'), $e->getMessage());
        }
        $referenceOnly = $payments;
        unset($referenceOnly[0]['mpesa_payment_id']);
        try {
            DB::transaction(fn () => $service->validateAndConsume($sale, $referenceOnly, false));
            $this->fail('Omitting the fetched receipt ID must not bypass manual receipt approval.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.c2b_change_approval_required'), $e->getMessage());
        }
        $supervisor = User::factory()->create([
            'business_id' => $business->id, 'is_pos_supervisor' => true, 'status' => 'active', 'allow_login' => 1,
            'password' => bcrypt('manual-change-password'), 'pos_supervisor_pin' => bcrypt('654321'),
        ]);
        $locationPermission = \Spatie\Permission\Models\Permission::findOrCreate('location.'.$sale->location_id);
        $supervisor->givePermissionTo($locationPermission);
        $this->requestManualMpesaApproval($sale, $payments, 'wrong-password')->assertUnprocessable();
        $supervisor->update(['is_pos_supervisor' => false]);
        $this->requestManualMpesaApproval($sale, $payments, 'manual-change-password')->assertUnprocessable();
        $supervisor->update(['is_pos_supervisor' => true]);
        $supervisor->revokePermissionTo($locationPermission);
        $this->requestManualMpesaApproval($sale, $payments, 'manual-change-password')->assertUnprocessable();
        $supervisor->givePermissionTo($locationPermission);
        $token = $this->requestManualMpesaApproval($sale, $payments, 'manual-change-password')->assertOk()->json('token');
        $this->assertNull($receipt->fresh()->consumed_by_transaction_id);
        request()->merge(['mpesa_change_given' => 0, 'mpesa_change_approval' => $token]);
        try {
            $check();
            $this->fail('Approval does not replace the cashier confirmation of giving change.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.c2b_change_approval_required'), $e->getMessage());
        }
        $token = $this->requestManualMpesaApproval($sale, $payments, '654321')->assertOk()->json('token');
        request()->merge(['mpesa_change_given' => 1, 'mpesa_change_approval' => $token]);
        $check();
        $this->assertEquals($sale->id, $receipt->fresh()->consumed_by_transaction_id);
        $this->assertNull(session('pos_mpesa_approvals.'.$token));
        try {
            $check();
            $this->fail('The approval token must be single use.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.c2b_change_approval_required'), $e->getMessage());
        }
        $template = file_get_contents(resource_path('views/sale_pos/partials/supervisor_approval.blade.php'));
        $html = \Illuminate\Support\Facades\Blade::render($template, ['asset_v' => 'test', 'pos_settings' => ['require_pos_supervisor' => 0]], true);
        $this->assertStringContainsString('id="pos_mpesa_supervisor_approval"', $html);
        $this->assertStringNotContainsString('id="pos_supervisor_approval"', $html);
    }

    public function test_manual_mpesa_approval_rejects_changed_expired_and_revoked_contexts_and_rolls_back_receipts(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $sale = ($this->createSaleFixture($business))('MANUAL-CHANGE-BOUND');
        $receipt = \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $sale->location_id,
            'phone_number' => '254712345678', 'amount' => 20, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'BOUNDCHANGE1',
            'c2b_receipt_id' => 'BOUNDCHANGE1', 'account_reference' => 'BOUNDCHANGE1',
        ]);
        $replacement = $receipt->replicate();
        $replacement->fill(['mpesa_receipt_number' => 'BOUNDCHANGE2', 'c2b_receipt_id' => 'BOUNDCHANGE2', 'account_reference' => 'BOUNDCHANGE2'])->save();
        $payments = [
            ['method' => 'mpesa', 'amount' => 20, 'mpesa_payment_id' => $receipt->id, 'mpesa_receipt_number' => $receipt->mpesa_receipt_number],
            ['method' => 'cash', 'amount' => 5, 'is_return' => 1],
        ];
        $supervisor = User::factory()->create([
            'business_id' => $business->id, 'is_pos_supervisor' => true, 'status' => 'active', 'allow_login' => 1,
            'password' => bcrypt('manual-change-password'),
        ]);
        $supervisor->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('location.'.$sale->location_id));
        $service = app(\App\Services\PosMpesaReceiptService::class);
        foreach (['customer', 'total', 'payment', 'receipt', 'expired', 'cashier', 'revoked'] as $case) {
            $token = $this->requestManualMpesaApproval($sale, $payments, 'manual-change-password')->assertOk()->json('token');
            request()->merge(['mpesa_change_given' => 1, 'mpesa_change_approval' => $token]);
            $changedSale = clone $sale;
            $changedPayments = $payments;
            if ($case === 'customer') $changedSale->contact_id++;
            if ($case === 'total') {
                $changedSale->final_total = 16;
                $changedPayments[1]['amount'] = 4;
            }
            if ($case === 'payment') {
                $changedPayments[] = ['method' => 'card', 'amount' => 1];
                $changedPayments[1]['amount'] = 6;
            }
            if ($case === 'receipt') {
                $changedPayments[0]['mpesa_payment_id'] = $replacement->id;
                $changedPayments[0]['mpesa_receipt_number'] = $replacement->mpesa_receipt_number;
            }
            if ($case === 'expired') session()->put('pos_mpesa_approvals.'.$token.'.expires_at', now()->subMinute()->timestamp);
            if ($case === 'cashier') $this->actingAs($supervisor);
            if ($case === 'revoked') $supervisor->update(['is_pos_supervisor' => false]);
            try {
                DB::transaction(fn () => $service->validateAndConsume($changedSale, $changedPayments, false));
                $this->fail('Invalid approval context must fail: '.$case);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertStringContainsString(__('payment.c2b_change_approval_required'), $e->getMessage());
            }
            $this->assertNull($receipt->fresh()->consumed_by_transaction_id);
            $this->assertNull($replacement->fresh()->consumed_by_transaction_id);
            $supervisor->update(['is_pos_supervisor' => true]);
        }
        $token = $this->requestManualMpesaApproval($sale, $payments, 'manual-change-password')->assertOk()->json('token');
        request()->merge(['mpesa_change_given' => 1, 'mpesa_change_approval' => $token]);
        try {
            DB::transaction(function () use ($service, $sale, $payments) {
                $service->validateAndConsume($sale, $payments, false);
                throw new \RuntimeException('Simulated sale failure after approval.');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated sale failure after approval.', $e->getMessage());
        }
        $this->assertNull($receipt->fresh()->consumed_by_transaction_id);
        $this->assertNull(session('pos_mpesa_approvals.'.$token));
        $token = $this->requestManualMpesaApproval($sale, $payments, 'manual-change-password')->assertOk()->json('token');
        request()->merge(['mpesa_change_given' => 1, 'mpesa_change_approval' => $token]);
        DB::transaction(fn () => $service->validateAndConsume($sale, array_reverse($payments), false));
        $this->assertEquals($sale->id, $receipt->fresh()->consumed_by_transaction_id);
    }

    public function test_manual_mpesa_retained_excess_requires_approval_and_binds_the_change_disposition(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_change_methods' => ['mpesa' => ['enabled' => false]],
        ]);
        $sale = ($this->createSaleFixture($business))('MANUAL-RETAINED-APPROVAL');
        $sale->update(['final_total' => 25]);
        $receipt = \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $sale->location_id,
            'phone_number' => '254712345678', 'amount' => 20, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'RETAINAPPROVAL',
            'c2b_receipt_id' => 'RETAINAPPROVAL', 'account_reference' => 'RETAINAPPROVAL',
        ]);
        $payments = [
            ['method' => 'mpesa', 'amount' => 20, 'mpesa_payment_id' => $receipt->id, 'mpesa_receipt_number' => $receipt->mpesa_receipt_number],
            ['method' => 'card', 'amount' => 10],
            ['method' => 'cash', 'amount' => 0, 'is_return' => 1],
        ];
        $supervisor = User::factory()->create([
            'business_id' => $business->id, 'is_pos_supervisor' => true, 'status' => 'active', 'allow_login' => 1,
            'pos_supervisor_pin' => bcrypt('654321'),
        ]);
        $supervisor->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('location.'.$sale->location_id));
        $service = app(\App\Services\PosMpesaReceiptService::class);
        $this->actingAs(User::findOrFail($business->owner_id));
        try {
            DB::transaction(fn () => $service->validateAndConsume($sale, $payments, false));
            $this->fail('A receipt below the full sale total but above the remaining balance needs approval.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(__('payment.c2b_change_approval_required'), $e->getMessage());
        }
        foreach (['cash_given', 'switch_changed'] as $case) {
            $token = $this->requestManualMpesaApproval($sale, $payments, '654321')->assertOk()->json('token');
            request()->merge(['mpesa_change_approval' => $token, 'mpesa_excess_retained' => 1, 'mpesa_change_given' => 1]);
            $changed = $payments;
            if ($case === 'switch_changed') {
                AdminSetting::first()->update([
                    'business_central_change_methods' => ['mpesa' => ['enabled' => true]],
                    'business_central_payment_methods' => ['cash' => 'CASH'],
                ]);
                request()->merge(['mpesa_excess_retained' => 0]);
                $changed[2]['amount'] = 5;
            }
            try {
                DB::transaction(fn () => $service->validateAndConsume($sale, $changed, false));
                $this->fail('An approval must not permit a cash payout and retained credit or a changed disposition.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertStringContainsString(__('payment.c2b_change_approval_required'), $e->getMessage());
            }
            $this->assertNull($receipt->fresh()->consumed_by_transaction_id);
            AdminSetting::first()->update(['business_central_change_methods' => ['mpesa' => ['enabled' => false]]]);
        }
        $token = $this->requestManualMpesaApproval($sale, $payments, '654321')->assertOk()->json('token');
        request()->merge(['mpesa_change_approval' => $token, 'mpesa_excess_retained' => 1, 'mpesa_change_given' => 0]);
        DB::transaction(fn () => $service->validateAndConsume($sale, $payments, false));
        $this->assertEquals($sale->id, $receipt->fresh()->consumed_by_transaction_id);
        $this->assertNull(session('pos_mpesa_approvals.'.$token));
    }

    public function test_new_manual_mpesa_excess_is_unapplied_and_preserved_on_retry(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true, 'business_central_mpesa_payment_method' => 'MPESA',
            'business_central_payment_methods' => ['card' => 'CARD'],
            'business_central_change_methods' => ['mpesa' => ['enabled' => false]],
        ]);
        $sale = ($this->createSaleFixture($business))('NEW-RETAINED-MPESA');
        $sale->update(['final_total' => 25]);
        $sale->sell_lines()->firstOrFail()->update(['unit_price' => 25, 'unit_price_inc_tax' => 25]);
        $sale->payment_lines()->create([
            'business_id' => $business->id, 'method' => 'card', 'amount' => 10,
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $sale->location_id,
            'phone_number' => '254712345678', 'amount' => 20, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'NEWRETAINED',
            'c2b_receipt_id' => 'NEWRETAINED', 'account_reference' => 'NEWRETAINED',
            'consumed_by_transaction_id' => $sale->id,
        ]);
        $supported = false;
        $payloads = [];
        $invoicePosts = 0;
        Http::fake(function ($request) use (&$payloads, &$invoicePosts, &$supported) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            if ($operation === 'GetPosPaymentCapabilities') {
                return Http::response($this->vatSoapResponse($operation, ['unappliedPayments' => $supported]));
            }
            if ($operation === 'PostSaleV4') {
                $invoicePosts++;
            } else {
                $xml = simplexml_load_string($request->body());
                $payloads[] = [$operation, json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true)];
            }
            return Http::response($this->vatSoapResponse($operation, ['id' => 'retained-id', 'number' => 'BC-RETAINED']));
        });
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('An unsupported BC codeunit must fail before posting the invoice.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Publish the updated Business Central sales codeunit', $e->getMessage());
        }
        Http::assertSentCount(1);
        $this->assertSame(0, $invoicePosts);
        $supported = true;
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $mpesa = array_values(array_filter($payloads, fn ($payload) => $payload[0] === 'ApplyConfirmedMpesaPaymentV3'));
        $this->assertCount(1, $mpesa);
        $this->assertEquals(20, $mpesa[0][1]['amount']);
        $this->assertEquals(5, $mpesa[0][1]['unappliedAmount']);
        $this->assertArrayNotHasKey('changeAmount', $mpesa[0][1]);
        $this->assertArrayNotHasKey('changePaymentMethodCode', $mpesa[0][1]);
        AdminSetting::first()->update([
            'business_central_change_methods' => ['mpesa' => ['enabled' => true]],
            'business_central_mpesa_payment_method' => 'NEWMPESA',
        ]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale->fresh()));
        $mpesaRetry = array_values(array_filter($payloads, fn ($payload) => $payload[0] === 'ApplyConfirmedMpesaPaymentV3'));
        $this->assertCount(2, $mpesaRetry);
        $this->assertSame($mpesaRetry[0], $mpesaRetry[1]);
        $this->assertSame(1, $invoicePosts);
    }

    public function test_bc_mpesa_overpayment_uses_versioned_cash_refund_payload(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_payment_method' => 'MPESA',
            'business_central_mpesa_change_payment_method' => 'CASH',
            'business_central_change_methods' => ['mpesa' => ['enabled' => true, 'code' => 'CASH']],
            'business_central_mpesa_auto_post_enabled' => true,
        ]);
        Http::fake(function ($request) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>{"success":true,"id":"change-invoice-id","number":"BC-CHANGE"}</return_value></'.$operation.'_Result></soap:Body></soap:Envelope>', 200);
        });
        $sale = ($this->createSaleFixture($business))('C2B-CHANGE');
        $sale->payment_lines()->create([
            'business_id' => $business->id, 'method' => 'cash', 'amount' => 5,
            'is_return' => 1, 'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        \App\MpesaPayment::create([
            'business_id' => $business->id, 'pos_location_id' => $sale->location_id,
            'phone_number' => '254712345678', 'amount' => 20, 'payment_type' => 'sell',
            'transaction_status' => 'paid', 'mpesa_receipt_number' => 'REFUND0001',
            'c2b_receipt_id' => 'REFUND0001', 'account_reference' => 'REFUND0001',
            'consumed_by_transaction_id' => $sale->id,
        ]);
        BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->delete();
        AdminSetting::first()->update(['business_central_payment_methods' => ['cash' => null]]);
        $before = Http::recorded()->count();
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('Missing cash change configuration must block invoice posting.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cash Payment Method Code', $e->getMessage());
        }
        Http::assertSentCount($before);
        AdminSetting::first()->update(['business_central_payment_methods' => ['cash' => 'CASH']]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSent(function ($request) {
            if (! str_contains($request->header('SOAPAction')[0], ':ApplyConfirmedMpesaPaymentV2')) return false;
            $xml = simplexml_load_string($request->body());
            $payload = json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true);
            return $payload['amount'] === 20 && $payload['changeAmount'] === 5
                && $payload['changePaymentMethodCode'] === 'CASH';
        });
    }

    public function test_all_pos_payment_modes_use_their_codes_and_allocate_mixed_change_once_on_retry(): void
    {
        $business = $this->configureIntegration();
        $methods = array_diff_key((new \App\Utils\Util())->payment_types(), ['mpesa' => true]);
        $codes = [];
        foreach (array_keys($methods) as $index => $method) {
            $codes[$method] = 'PAY'.$index;
        }
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_mpesa_payment_method' => 'MPESA',
            'business_central_mpesa_change_payment_method' => 'CASH',
            'business_central_change_methods' => [
                'cash' => ['enabled' => true, 'code' => 'CASHBACK'],
                'mpesa' => ['enabled' => true, 'code' => 'MCHANGE'],
            ],
            'business_central_payment_methods' => $codes,
        ]);
        $sale = ($this->createSaleFixture($business))('ALL-POS-METHODS');
        DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            foreach (array_keys($methods) as $method) {
                $sale->payment_lines()->create([
                    'business_id' => $business->id, 'method' => $method, 'amount' => 1,
                    'paid_on' => '2026-12-07 12:00:00', 'created_by' => $business->owner_id,
                ]);
            }
            $sale->payment_lines()->create([
                'business_id' => $business->id, 'method' => 'mpesa', 'amount' => 8,
                'paid_on' => now(), 'created_by' => $business->owner_id,
            ]);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $sale->payment_lines()->create([
            'business_id' => $business->id, 'method' => 'cash', 'amount' => 5,
            'is_return' => 1, 'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        \App\MpesaPayment::create([
            'business_id' => $business->id, 'phone_number' => '254712345678', 'amount' => 8,
            'payment_type' => 'sell', 'transaction_status' => 'paid',
            'mpesa_receipt_number' => 'MIXEDRECEIPT1', 'account_reference' => $sale->invoice_no,
            'consumed_by_transaction_id' => $sale->id,
        ]);
        $operations = [];
        $payloads = [];
        $failCard = true;
        Http::fake(function ($request) use (&$operations, &$payloads, &$failCard, $codes) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            $operations[] = $operation;
            if ($operation !== 'PostSaleV4') {
                $xml = simplexml_load_string($request->body());
                $payload = json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true);
                $payloads[] = $payload;
                if ($payload['paymentMethodCode'] === $codes['card'] && $failCard) {
                    return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><soap:Fault><faultstring>Card payment unavailable</faultstring></soap:Fault></soap:Body></soap:Envelope>', 500);
                }
            }
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>{"success":true,"id":"all-methods-id","number":"BC-ALL"}</return_value></'.$operation.'_Result></soap:Body></soap:Envelope>', 200);
        });
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('The card posting error must be reported.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Card payment unavailable', $e->getMessage());
        }
        $this->assertSame(['PostSaleV4', 'ApplyConfirmedMpesaPaymentV2', 'ApplyPosPayment'], $operations);
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'failed', 'bc_id' => 'all-methods-id',
        ]);
        $firstAttempt = $payloads;
        $payloads = [];
        $failCard = false;
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertCount(count($methods), $payloads);
        $this->assertSame(1, count(array_filter($operations, fn ($operation) => $operation === 'PostSaleV4')));
        $this->assertSame($firstAttempt, array_slice($payloads, 0, count($firstAttempt)));
        $this->assertEquals(4, array_sum(array_column($payloads, 'changeAmount')));
        $this->assertSame('MPESA', $payloads[0]['paymentMethodCode']);
        $this->assertSame(4, $payloads[0]['changeAmount']);
        $this->assertSame($codes['cash'], $payloads[0]['changePaymentMethodCode']);
        $this->assertSame('MIXEDRECEIPT1', $payloads[0]['receiptNumber']);
        foreach ($sale->payment_lines()->where('is_return', 0)->whereNotIn('method', ['mpesa', 'cash'])->get() as $line) {
            $matching = array_values(array_filter($payloads, fn ($payload) => $payload['paymentMethodCode'] === $codes[$line->method]));
            $this->assertCount(1, $matching);
            $this->assertSame('POS-'.strtoupper(base_convert((string) $business->id, 10, 36)).'-'.strtoupper(base_convert((string) $line->id, 10, 36)), $matching[0]['receiptNumber']);
            $this->assertSame('2026-12-07', $matching[0]['postingDate']);
            $this->assertSame('all-methods-id', $matching[0]['invoiceId']);
            $this->assertLessThanOrEqual(20, strlen($matching[0]['receiptNumber']));
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_cash_payments_post_with_and_without_change_and_turning_off_preserves_local_flow(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_payment_methods' => ['cash' => 'CASH'],
            'business_central_mpesa_change_payment_method' => 'CHANGE',
            'business_central_change_methods' => ['cash' => ['enabled' => true, 'code' => 'CHANGE']],
        ]);
        $makeSale = $this->createSaleFixture($business);
        $payloads = [];
        Http::fake(function ($request) use (&$payloads) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            if ($operation === 'ApplyPosPayment') {
                $xml = simplexml_load_string($request->body());
                $payloads[] = json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true);
            }
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>{"success":true,"id":"cash-invoice-id","number":"BC-CASH"}</return_value></'.$operation.'_Result></soap:Body></soap:Envelope>', 200);
        });
        foreach ([[15, 0], [20, 5], [10, 0], [5, 5]] as $index => [$amount, $change]) {
            $beforePayment = count($payloads);
            $sale = $makeSale('CASH-'.$index);
            $sale->payment_lines()->create([
                'business_id' => $business->id, 'method' => 'cash', 'amount' => $amount,
                'paid_on' => now(), 'created_by' => $business->owner_id,
            ]);
            if ($change > 0) {
                $sale->payment_lines()->create([
                    'business_id' => $business->id, 'method' => 'cash', 'amount' => $change,
                    'is_return' => 1, 'paid_on' => now(), 'created_by' => $business->owner_id,
                ]);
            }
            $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
            $payload = end($payloads);
            if ($amount === $change) {
                $this->assertCount($beforePayment, $payloads);
                continue;
            }
            $this->assertSame($amount - $change, $payload['amount']);
            $this->assertSame('CASH', $payload['paymentMethodCode']);
            $this->assertArrayNotHasKey('changeAmount', $payload);
        }
        $before = count($payloads);
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => false,
            'business_central_payment_methods' => null,
        ]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertCount($before, $payloads);
        AdminSetting::first()->update(['business_central_mpesa_auto_post_enabled' => true]);
        $sale->update(['is_direct_sale' => true]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertCount($before, $payloads);
    }

    public function test_net_cash_and_legacy_unapplied_payment_plans_are_preserved_on_retry(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_mpesa_payment_method' => 'MPESA',
            'business_central_payment_methods' => ['cash' => 'CASH', 'card' => 'CARD'],
            'business_central_change_methods' => [
                'cash' => ['enabled' => false, 'code' => 'CCHANGE'],
                'mpesa' => ['enabled' => false, 'code' => 'MCHANGE'],
                'card' => ['enabled' => false, 'code' => 'CARDCHANGE'],
            ],
        ]);
        $payloads = [];
        Http::fake(function ($request) use (&$payloads) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            if ($operation === 'GetPosPaymentCapabilities') {
                return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><GetPosPaymentCapabilities_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>{"success":true,"unappliedPayments":true}</return_value></GetPosPaymentCapabilities_Result></soap:Body></soap:Envelope>');
            }
            if ($operation !== 'PostSaleV4') {
                $xml = simplexml_load_string($request->body());
                $payloads[] = [$operation, json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true)];
            }
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>{"success":true,"id":"change-id","number":"BC-CHANGE"}</return_value></'.$operation.'_Result></soap:Body></soap:Envelope>');
        });
        $makeSale = $this->createSaleFixture($business);
        $addChange = function ($sale, $method, $amount = 20) use ($business) {
            $sale->payment_lines()->create(['business_id' => $business->id, 'method' => $method, 'amount' => $amount, 'paid_on' => now(), 'created_by' => $business->owner_id]);
            $sale->payment_lines()->create(['business_id' => $business->id, 'method' => 'cash', 'amount' => 5, 'is_return' => 1, 'paid_on' => now(), 'created_by' => $business->owner_id]);
        };
        $cash = $makeSale('NET-CASH');
        $addChange($cash, 'cash');
        $cash->final_total = (float) $cash->final_total;
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($cash));
        $this->assertSame('ApplyPosPayment', $payloads[0][0]);
        $this->assertEquals(15, $payloads[0][1]['amount']);
        $this->assertArrayNotHasKey('changeAmount', $payloads[0][1]);
        $first = $payloads[0];
        AdminSetting::first()->update(['business_central_change_methods' => ['cash' => ['enabled' => true, 'code' => 'NEWCASH']]]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($cash->fresh()));
        $this->assertEquals($first, $payloads[1]);
        $mapping = BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $cash->id)->firstOrFail();
        $plan = $mapping->payment_plan;
        $signature = new \ReflectionMethod(BusinessCentralSyncService::class, 'paymentPlanSignature');
        $plan['signature'] = $signature->invoke(app(BusinessCentralSyncService::class), $cash->fresh(), true);
        $mapping->update(['payment_plan' => $plan]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($cash->fresh()));
        $cash->payment_lines()->where('is_return', 0)->firstOrFail()->update(['amount' => 21]);
        try {
            app(BusinessCentralSyncService::class)->syncSale($cash);
            $this->fail('Changed payments must require reconciliation.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('payments changed', $e->getMessage());
        }

        $card = $makeSale('CREDIT-CARD');
        $addChange($card, 'card');
        $saveLegacyPlan = function ($sale, $method, $reference, $code) {
            $signature = new \ReflectionMethod(BusinessCentralSyncService::class, 'paymentPlanSignature');
            BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->firstOrFail()->update([
                'business_id' => $sale->business_id, 'entity_type' => 'sale', 'local_id' => $sale->id,
                'bc_id' => 'change-id', 'bc_number' => 'BC-CHANGE', 'status' => 'failed', 'last_synced_at' => now(),
                'payment_plan' => [
                    'signature' => $signature->invoke(app(BusinessCentralSyncService::class), $sale),
                    'payments' => [[
                        'posMethod' => $method, 'receiptNumber' => $reference, 'amount' => 20,
                        'unappliedAmount' => 5, 'paymentMethodCode' => $code, 'postingDate' => '2026-12-08',
                    ]],
                ],
            ]);
        };
        $saveLegacyPlan($card, 'card', 'LEGACY-CARD', 'CARD');
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($card));
        $cardPayload = end($payloads);
        $this->assertSame('ApplyPosPaymentV2', $cardPayload[0]);
        $this->assertEquals(20, $cardPayload[1]['amount']);
        $this->assertEquals(5, $cardPayload[1]['unappliedAmount']);

        $mpesa = $makeSale('CREDIT-MPESA');
        $mpesa->payment_lines()->create(['business_id' => $business->id, 'method' => 'cash', 'amount' => 5, 'is_return' => 1, 'paid_on' => now(), 'created_by' => $business->owner_id]);
        \App\MpesaPayment::create([
            'business_id' => $business->id, 'phone_number' => '254712345678', 'amount' => 20,
            'payment_type' => 'sell', 'transaction_status' => 'paid', 'mpesa_receipt_number' => 'CREDITMPESA',
            'account_reference' => 'CREDITMPESA', 'consumed_by_transaction_id' => $mpesa->id,
        ]);
        $saveLegacyPlan($mpesa, 'mpesa', 'CREDITMPESA', 'MPESA');
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($mpesa));
        $mpesaPayload = end($payloads);
        $this->assertSame('ApplyConfirmedMpesaPaymentV3', $mpesaPayload[0]);
        $this->assertEquals(20, $mpesaPayload[1]['amount']);
        $this->assertEquals(5, $mpesaPayload[1]['unappliedAmount']);
    }

    public function test_manual_change_requires_supported_bc_codeunit_before_invoice_posting(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_payment_methods' => ['card' => 'CARD'],
        ]);
        $sale = ($this->createSaleFixture($business))('OLD-BC-CHANGE');
        $sale->payment_lines()->create(['business_id' => $business->id, 'method' => 'card', 'amount' => 20, 'paid_on' => now(), 'created_by' => $business->owner_id]);
        $sale->payment_lines()->create(['business_id' => $business->id, 'method' => 'cash', 'amount' => 5, 'is_return' => 1, 'paid_on' => now(), 'created_by' => $business->owner_id]);
        $signature = new \ReflectionMethod(BusinessCentralSyncService::class, 'paymentPlanSignature');
        BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->firstOrFail()->update([
            'business_id' => $business->id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'bc_id' => 'old-change-id', 'status' => 'failed', 'last_synced_at' => now(),
            'payment_plan' => [
                'signature' => $signature->invoke(app(BusinessCentralSyncService::class), $sale),
                'payments' => [[
                    'posMethod' => 'card', 'receiptNumber' => 'LEGACY-CARD', 'amount' => 20,
                    'unappliedAmount' => 5, 'paymentMethodCode' => 'CARD', 'postingDate' => '2026-12-08',
                ]],
            ],
        ]);
        Http::fake(fn () => Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><GetPosPaymentCapabilities_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>{"success":true,"unappliedPayments":false}</return_value></GetPosPaymentCapabilities_Result></soap:Body></soap:Envelope>'));
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('An unsupported codeunit must not post the invoice.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Publish the updated Business Central sales codeunit', $e->getMessage());
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->header('SOAPAction')[0], ':GetPosPaymentCapabilities'));
    }

    public function test_only_mpesa_can_fund_non_cash_change_and_requires_the_cash_payment_code(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('CREDIT-GUARD');
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_change_methods' => ['card' => ['enabled' => true, 'code' => 'CARDCHANGE']],
        ]);
        $service = app(BusinessCentralSyncService::class);
        $validate = fn ($payments) => $service->validatePosChangeUntilCreditAvailable($sale, $payments, false);
        $validate([['method' => 'cash', 'amount' => 20]]);
        $validate([['method' => 'mpesa', 'amount' => 15]]);
        $validate([['method' => 'card', 'amount' => 15]]);
        try {
            $validate([['method' => 'card', 'amount' => 20]]);
            $this->fail('Legacy card change settings must not permit new card overpayments.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Use the exact amount', $e->errors()['payment'][0]);
        }
        $validate([['method' => 'mpesa', 'amount' => 15], ['method' => 'cash', 'amount' => 5]]);
        try {
            $validate([['method' => 'mpesa', 'amount' => 20]]);
            $this->fail('Non-cash change must not create spendable BC credit after giving cash.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Only M-Pesa with change posting enabled', $e->errors()['payment'][0]);
        }
        try {
            app(\App\Utils\TransactionUtil::class)->createOrUpdatePaymentLines(
                $sale, [['method' => 'mpesa', 'amount' => 20]], $business->id, $business->owner_id, false
            );
            $this->fail('The payment persistence path must enforce the safeguard.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Only M-Pesa with change posting enabled', $e->errors()['payment'][0]);
        }
        try {
            $validate([['method' => 'mpesa', 'amount' => 20], ['method' => 'cash', 'amount' => 1]]);
            $this->fail('Cash must not hide a remaining non-cash overpayment.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Only M-Pesa with change posting enabled', $e->errors()['payment'][0]);
        }
        AdminSetting::first()->update([
            'business_central_change_methods' => ['mpesa' => ['enabled' => true, 'code' => 'OLDCHANGE']],
            'business_central_payment_methods' => ['cash' => null],
        ]);
        try {
            app(BusinessCentralSyncService::class)->validatePosChangeUntilCreditAvailable($sale, [['method' => 'mpesa', 'amount' => 20]], false);
            $this->fail('A legacy M-Pesa change code must not replace the Cash Payment Method Code.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Cash Payment Method Code', $e->errors()['payment'][0]);
        }
        AdminSetting::first()->update(['business_central_payment_methods' => ['cash' => 'CASH']]);
        app(BusinessCentralSyncService::class)->validatePosChangeUntilCreditAvailable($sale, [['method' => 'mpesa', 'amount' => 20]], false);
        AdminSetting::first()->update(['business_central_mpesa_auto_post_enabled' => false]);
        app(BusinessCentralSyncService::class)->validatePosChangeUntilCreditAvailable($sale, [['method' => 'mpesa', 'amount' => 20]], false);
        $this->assertTrue(true);
    }

    public function test_obsolete_change_settings_cannot_create_new_card_or_disabled_mpesa_credit(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_mpesa_payment_method' => 'MPESA',
            'business_central_payment_methods' => ['card' => 'CARD', 'cash' => 'CASH'],
            'business_central_change_methods' => [
                'card' => ['enabled' => true, 'code' => 'OLDCHANGE'],
                'mpesa' => ['enabled' => false, 'code' => 'OLDCHANGE'],
            ],
        ]);
        $makeSale = $this->createSaleFixture($business);
        $sales = ['card' => $makeSale('BLOCK-CHANGE-card'), 'mpesa' => $makeSale('BLOCK-CHANGE-mpesa')];
        Http::fake();
        foreach ($sales as $method => $sale) {
            $sale->payment_lines()->create([
                'business_id' => $business->id, 'method' => 'cash', 'amount' => 5, 'is_return' => 1,
                'paid_on' => now(), 'created_by' => $business->owner_id,
            ]);
            if ($method === 'mpesa') {
                \App\MpesaPayment::create([
                    'business_id' => $business->id, 'phone_number' => '254712345678', 'amount' => 20,
                    'payment_type' => 'sell', 'transaction_status' => 'paid', 'mpesa_receipt_number' => 'BLOCKCHANGE',
                    'account_reference' => 'BLOCKCHANGE', 'consumed_by_transaction_id' => $sale->id,
                ]);
            } else {
                $sale->payment_lines()->create([
                    'business_id' => $business->id, 'method' => $method, 'amount' => 20,
                    'paid_on' => now(), 'created_by' => $business->owner_id,
                ]);
            }
            try {
                app(BusinessCentralSyncService::class)->syncSale($sale);
                $this->fail('Unsupported change must be rejected before posting a BC invoice.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Only M-Pesa with change posting enabled', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_invalid_pos_payment_allocations_block_new_bc_invoice_posting(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true,
        ]);
        $sale = ($this->createSaleFixture($business))('CASH-PRECHECK');
        $line = $sale->payment_lines()->create([
            'business_id' => $business->id, 'method' => 'cash', 'amount' => 15,
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        Http::fake();
        $checkError = function ($message) use ($sale) {
            try {
                app(BusinessCentralSyncService::class)->syncSale($sale);
                $this->fail('Invalid payment configuration must block posting.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
            Http::assertNothingSent();
        };
        $checkError('cash Payment Method Code');
        AdminSetting::first()->update(['business_central_payment_methods' => ['cash' => 'CASH']]);
        $line->update(['amount' => -1]);
        $checkError('Negative POS payments');
        $line->update(['amount' => 16]);
        $checkError('exceed the invoice total');
        $line->update(['amount' => 15]);
        $change = $sale->payment_lines()->create([
            'business_id' => $business->id, 'method' => 'card', 'amount' => 5,
            'is_return' => 1, 'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        $checkError('cash change only');
        $change->update(['method' => 'cash']);
        $change->update(['amount' => 16]);
        $checkError('Cash change exceeds');
        $change->delete();
        AdminSetting::first()->update(['business_central_sales_codeunit_url' => null]);
        $checkError('updated sales codeunit');
        AdminSetting::first()->update(['business_central_sales_codeunit_url' => 'https://bc.test/soap']);
        DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            $line->update(['method' => 'mpesa']);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $checkError('do not match the confirmed receipts');
    }

    public function test_advance_remains_bc_managed_without_creating_new_money(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_payment_methods' => ['cash' => 'CASH'],
        ]);
        $sale = ($this->createSaleFixture($business))('ADVANCE-AND-CASH');
        DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            $sale->payment_lines()->create([
                'business_id' => $business->id, 'method' => 'advance', 'amount' => 10,
                'paid_on' => now(), 'created_by' => $business->owner_id,
            ]);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $sale->payment_lines()->create([
            'business_id' => $business->id, 'method' => 'cash', 'amount' => 5,
            'paid_on' => now(), 'created_by' => $business->owner_id,
        ]);
        $amounts = [];
        Http::fake(function ($request) use (&$amounts) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            if ($operation === 'ApplyPosPayment') {
                $xml = simplexml_load_string($request->body());
                $amounts[] = json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true)['amount'];
            }
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>{"success":true,"id":"advance-invoice-id","number":"BC-ADVANCE"}</return_value></'.$operation.'_Result></soap:Body></soap:Envelope>', 200);
        });
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertSame([5], $amounts);
    }

    public function test_company_lookup_works_before_selecting_a_company_with_entered_or_saved_secret(): void
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_company_id' => null]);
        \Illuminate\Support\Facades\Gate::define('admin', fn () => true);
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-bc-companies',
            [\App\Http\Controllers\AdminController::class, 'getBusinessCentralCompanies']
        );
        Http::fake(['https://new-bc.test/api/v2.0/companies*' => Http::response([
            'value' => [
                ['id' => 'test-company-id', 'name' => 'TEST', 'displayName' => 'Test company'],
                ['id' => 'main-company-id', 'name' => 'Main', 'displayName' => 'Main'],
            ],
        ])]);
        $owner = User::findOrFail($business->owner_id);
        foreach (['entered-secret', ''] as $secret) {
            $this->actingAs($owner)->postJson('http://localhost/test-bc-companies', [
                'business_central_enabled' => 1,
                'business_central_company_id' => '',
                'business_central_api_url' => 'https://new-bc.test/api/v2.0',
                'business_central_auth_type' => 'basic',
                'business_central_username' => 'new-user',
                'business_central_secret' => $secret,
            ])->assertOk()->assertJson([
                'success' => true,
                'companies' => [
                    ['id' => 'main-company-id', 'label' => 'Main'],
                    ['id' => 'test-company-id', 'label' => 'Test company (TEST)'],
                ],
            ]);
            Http::assertSent(fn ($request) => $request->url() === 'https://new-bc.test/api/v2.0/companies?%24select=id%2Cname%2CdisplayName'
                && $request->header('Authorization')[0] === 'Basic '.base64_encode('new-user:'.($secret ?: 'secret')));
        }
        Http::assertSentCount(2);
        $this->assertNull(AdminSetting::first()->business_central_company_id);
        $this->assertSame('pos-user', AdminSetting::first()->business_central_username);
        $this->assertSame('secret', AdminSetting::first()->business_central_secret);
    }

    public function test_bc_vat_imports_tax_codes_and_gross_catalog_prices_at_16_8_and_zero_percent(): void
    {
        $business = $this->configureIntegration();
        $this->createSaleFixture($business);
        AdminSetting::first()->update([
            'business_central_vat_enabled' => true,
            'business_central_vat_catalog_group' => 'LOCAL',
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
            'business_central_last_sync_at' => now()->subMinute(),
        ]);
        $configuration = $this->vatConfigurationFixture();
        $items = array_map(fn ($item) => [
            'id' => $item['number'].'-id', 'number' => $item['number'], 'displayName' => $item['number'],
            'baseUnitOfMeasureCode' => 'PCS', 'unitPrice' => 100, 'unitCost' => 50, 'blocked' => false,
        ], $configuration['items']);
        Http::fake([
            'https://bc.test/soap' => function () use (&$configuration) {
                return Http::response($this->vatSoapResponse('GetVatConfiguration', $configuration));
            },
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => Http::response(['value' => $items]),
            '*' => Http::response(['value' => []]),
        ]);
        $this->assertSame(3, app(BusinessCentralSyncService::class)->syncItems());
        $taxIds = [];
        foreach (['ITM00038' => ['VAT16', 16, 116], 'ITM8' => ['VAT8', 8, 108], 'ITMZERO' => ['ZERO', 0, 100]] as $sku => [$code, $rate, $gross]) {
            $product = Product::where('business_id', $business->id)->where('sku', $sku)->firstOrFail();
            $tax = \App\TaxRate::findOrFail($product->tax);
            $taxIds[$sku] = $tax->id;
            $this->assertSame($code, $tax->name);
            $this->assertEquals($rate, $tax->amount);
            $this->assertSame('exclusive', $product->tax_type);
            $this->assertEquals(100, $product->variations->first()->default_sell_price);
            $this->assertEquals($gross, $product->variations->first()->sell_price_inc_tax);
        }
        Http::assertSent(fn ($request) => str_contains($request->url(), '/items?') && ! str_contains($request->url(), 'lastModifiedDateTime%20gt'));
        $taxCount = \App\TaxRate::count();
        $this->assertSame(3, app(BusinessCentralSyncService::class)->syncItems());
        $this->assertSame($taxCount, \App\TaxRate::count());
        $this->assertSame($taxIds['ITM00038'], Product::where('sku', 'ITM00038')->first()->tax);
        $configuration['setups'][0]['rate'] = 8;
        $this->assertSame(3, app(BusinessCentralSyncService::class)->syncItems());
        $this->assertEquals(108, Product::where('sku', 'ITM00038')->first()->variations->first()->sell_price_inc_tax);
        $this->assertEquals(8, \App\TaxRate::find($taxIds['ITM00038'])->amount);
    }

    public function test_bc_vat_uses_customer_group_and_posts_only_net_prices_with_expected_gross_total(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-NET-PRICE');
        $vat = $this->importVatFixture($business);
        $local = $vat->taxFor('ITM00038', $sale->contact_id);
        $foreign = Contact::create([
            'business_id' => $business->id, 'type' => 'customer', 'name' => 'Export customer',
            'custom_field1' => 'EXPORT', 'mobile' => '-', 'created_by' => $business->owner_id,
        ]);
        $export = $vat->taxFor('ITM00038', $foreign->id);
        $this->assertSame('LOCAL', $local['businessGroup']);
        $this->assertEquals(16, $local['rate']);
        $this->assertSame('FOREIGN', $export['businessGroup']);
        $this->assertEquals(0, $export['rate']);
        $blankCustomer = Contact::create([
            'business_id' => $business->id, 'type' => 'customer', 'name' => 'Blank VAT group',
            'custom_field1' => 'BLANK', 'mobile' => '-', 'created_by' => $business->owner_id,
        ]);
        $blank = $vat->taxFor('ITM00038', $blankCustomer->id);
        $this->assertSame('', $blank['businessGroup']);
        $this->assertEquals(0, $blank['rate']);
        $sale->sell_lines()->update([
            'unit_price_before_discount' => 100, 'unit_price' => 90,
            'line_discount_type' => 'percentage', 'line_discount_amount' => 10,
            'tax_id' => $local['taxId'], 'item_tax' => 14.4, 'unit_price_inc_tax' => 104.4,
        ]);
        $sale->update(['final_total' => 104.4]);
        $payloads = [];
        Http::fake(function ($request) use (&$payloads) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            $xml = simplexml_load_string($request->body());
            $payloads[] = json_decode((string) $xml->xpath('//*[local-name()="saleJson"]')[0], true);
            return Http::response($this->vatSoapResponse($operation, ['id' => 'vat-invoice', 'number' => 'BC-VAT']));
        });
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSent(fn ($request) => str_ends_with($request->header('SOAPAction')[0], ':PostSaleV6'));
        $this->assertCount(1, $payloads);
        $this->assertTrue($payloads[0]['validateVat']);
        $this->assertFalse($payloads[0]['usePosLocation']);
        $this->assertEquals(104.4, $payloads[0]['expectedTotalIncludingVat']);
        $this->assertSame(100, $payloads[0]['lines'][0]['unitPrice']);
        $this->assertSame(10, $payloads[0]['lines'][0]['discountPercent']);
        $this->assertSame('VAT16', $payloads[0]['lines'][0]['vatProductPostingGroup']);
        $this->assertSame('LOCAL', $payloads[0]['lines'][0]['vatBusinessPostingGroup']);
        $this->assertSame(16, $payloads[0]['lines'][0]['vatPercent']);
        $this->assertArrayNotHasKey('taxAmount', $payloads[0]['lines'][0]);
    }

    public function test_bc_vat_input_validation_rejects_stale_tax_double_tax_and_wrong_inclusive_prices(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-VALIDATION');
        $vat = $this->importVatFixture($business);
        $tax = $vat->taxFor('ITM00038', $sale->contact_id);
        $this->withSession(['currency' => ['decimal_separator' => '.', 'thousand_separator' => ',']]);
        $input = ['contact_id' => $sale->contact_id, 'tax_rate_id' => null, 'products' => [[
            'product_id' => $sale->sell_lines->first()->product_id,
            'unit_price' => 100, 'unit_price_inc_tax' => 116, 'item_tax' => 16,
            'tax_id' => $tax['taxId'], 'line_discount_amount' => 0, 'quantity' => 1, 'bc_line_total' => 116,
        ]]];
        $vat->validateSaleInput($business->id, $input);
        foreach ([
            array_replace_recursive($input, ['products' => [['unit_price_inc_tax' => 100]]]),
            array_replace_recursive($input, ['products' => [['tax_id' => null]]]),
            array_replace($input, ['tax_rate_id' => $tax['taxId']]),
            array_replace($input, ['contact_id' => 99999]),
        ] as $invalid) {
            try {
                $vat->validateSaleInput($business->id, $invalid);
                $this->fail('Invalid VAT must not be accepted.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('products', $e->errors());
            }
        }
        $discounted = array_replace_recursive($input, ['products' => [[
            'unit_price_inc_tax' => 104.4, 'item_tax' => 14.4, 'line_discount_type' => 'fixed', 'line_discount_amount' => 10, 'bc_line_total' => 104.4,
        ]]]);
        $vat->validateSaleInput($business->id, $discounted);
        $sale->sell_lines()->update(['tax_id' => $tax['taxId'], 'unit_price' => 100, 'unit_price_before_discount' => 100, 'unit_price_inc_tax' => 100]);
        Http::fake();
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('Incorrect persisted VAT must block posting.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('VAT does not match', $e->getMessage());
        }
        Http::assertNothingSent();
        AdminSetting::first()->update(['business_central_vat_enabled' => false]);
        \App\Services\BusinessCentralVatService::forCurrentSettings()->validateSaleInput($business->id, $invalid);
        $this->assertFalse(\App\Services\BusinessCentralVatService::forCurrentSettings()->enabledFor($business->id));
    }

    public function test_bc_vat_uses_the_current_customer_mapping_instead_of_a_stale_legacy_number(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-RENUMBER');
        $this->importVatFixture($business);
        $sale->contact->update(['name' => 'Rongai Cash Sale', 'custom_field1' => 'EXPORT']);
        BusinessCentralMapping::where('business_id', $business->id)->where('entity_type', 'customer')
            ->where('local_id', $sale->contact_id)->update(['bc_number' => 'RN']);
        $settings = AdminSetting::first();
        $configuration = $settings->business_central_vat_configuration;
        $configuration['customers'][0]['number'] = 'RN';
        $configuration['customers'][0]['currencyCode'] = 'KSH';
        $settings->update(['business_central_vat_configuration' => $configuration]);
        $vat = new \App\Services\BusinessCentralVatService($settings);
        $this->assertEquals(16, $vat->taxFor('ITM00038', $sale->contact_id)['rate']);
        $this->assertSame('LOCAL', $vat->taxFor('ITM00038', $sale->contact_id)['businessGroup']);
        $this->assertSame('KSH', $vat->rounding($sale->contact_id)->settings['currencyCode']);
    }

    public function test_bc_vat_customer_errors_identify_the_missing_customer_number_or_vat_import(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-CUSTOMER-ERROR');
        $this->importVatFixture($business);
        $sale->contact->update(['name' => 'Rongai Cash Sale', 'custom_field1' => null]);
        $mapping = BusinessCentralMapping::where('business_id', $business->id)->where('entity_type', 'customer')
            ->where('local_id', $sale->contact_id)->firstOrFail();
        $mapping->update(['bc_number' => 'RN']);
        $vat = \App\Services\BusinessCentralVatService::forCurrentSettings();
        try {
            $vat->rounding($sale->contact_id);
            $this->fail('A missing VAT customer must be reported.');
        } catch (\App\Exceptions\BusinessCentralConfigurationException $error) {
            $this->assertSame('Customer Rongai Cash Sale (BC RN) has no imported BC VAT business group. Synchronize BC VAT configuration before selling to this customer.', $error->getMessage());
        }
        $mapping->delete();
        try {
            $vat->rounding($sale->contact_id);
            $this->fail('An unmapped customer must be reported.');
        } catch (\App\Exceptions\BusinessCentralConfigurationException $error) {
            $this->assertSame('Customer Rongai Cash Sale (POS ID '.$sale->contact_id.') has no BC customer number. Synchronize BC customers and select a mapped customer.', $error->getMessage());
        }
        $sale->contact->update(['custom_field1' => 'EXPORT']);
        $this->assertEquals(0, $vat->taxFor('ITM00038', $sale->contact_id)['rate']);
    }

    public function test_bc_vat_missing_setup_identifies_item_customer_or_catalog_and_blank_groups(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-SETUP-DETAIL');
        $this->importVatFixture($business);
        $settings = AdminSetting::first();
        $configuration = $settings->business_central_vat_configuration;
        $configuration['items'][0]['productGroup'] = '';
        $settings->update(['business_central_vat_configuration' => $configuration]);
        $vat = new \App\Services\BusinessCentralVatService($settings);
        foreach ([
            [null, 'POS catalog setting (not a customer) VAT business group LOCAL'],
            [$sale->contact_id, 'Customer '.$sale->contact->name.' (BC CUS003018) VAT business group LOCAL'],
        ] as [$customerId, $source]) {
            try {
                $vat->taxFor('ITM00038', $customerId);
                $this->fail('A missing VAT posting combination must identify its source.');
            } catch (\App\Exceptions\BusinessCentralConfigurationException $error) {
                $this->assertStringContainsString('Item ITM00038 (Tracked Item): VAT product group (blank)', $error->getMessage());
                $this->assertStringContainsString($source, $error->getMessage());
                $this->assertStringContainsString('matching VAT Posting Setup in Business Central', $error->getMessage());
            }
        }
        $configuration['setups'][] = [
            'businessGroup' => 'LOCAL', 'productGroup' => '', 'rate' => 16,
            'calculationType' => 'Normal VAT', 'vatIdentifier' => 'VAT16',
            'taxId' => $configuration['setups'][0]['taxId'],
        ];
        $settings->update(['business_central_vat_configuration' => $configuration]);
        $this->assertEquals(16, (new \App\Services\BusinessCentralVatService($settings))->taxFor('ITM00038', $sale->contact_id)['rate']);

        $configuration['customers'][0]['businessGroup'] = '';
        $settings->update(['business_central_vat_configuration' => $configuration]);
        try {
            (new \App\Services\BusinessCentralVatService($settings))->taxFor('ITM00038', $sale->contact_id);
            $this->fail('A missing blank-group combination must identify both groups.');
        } catch (\App\Exceptions\BusinessCentralConfigurationException $error) {
            $this->assertStringContainsString('VAT product group (blank)', $error->getMessage());
            $this->assertStringContainsString('VAT business group (blank)', $error->getMessage());
        }
    }

    public function test_bc_vat_missing_changed_or_unsupported_configuration_fails_explicitly(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-CONFIG-ERROR');
        $this->importVatFixture($business);
        $settings = AdminSetting::first();
        $snapshot = $settings->business_central_vat_configuration;
        foreach ([
            [null, 'Synchronize BC VAT Posting Setup'],
            [array_replace($snapshot, ['companyId' => 'other-company']), 'Synchronize BC VAT Posting Setup'],
            [array_replace($snapshot, ['items' => []]), 'no imported VAT Prod. Posting Group'],
            [array_replace($snapshot, ['customers' => []]), 'no imported BC VAT business group'],
            [array_replace($snapshot, ['setups' => []]), 'No BC VAT Posting Setup'],
            [array_replace_recursive($snapshot, ['setups' => [['calculationType' => 'Unsupported']]]), 'not supported'],
        ] as [$configuration, $error]) {
            $settings->update(['business_central_vat_configuration' => $configuration]);
            try {
                (new \App\Services\BusinessCentralVatService($settings))->taxFor('ITM00038', $sale->contact_id);
                $this->fail('Invalid VAT setup must not default to zero.');
            } catch (\App\Exceptions\BusinessCentralConfigurationException $e) {
                $this->assertStringContainsString($error, $e->getMessage());
            }
        }
        $settings->update(['business_central_vat_configuration' => $snapshot]);
        \App\TaxRate::findOrFail($snapshot['setups'][0]['taxId'])->update(['amount' => 8]);
        try {
            (new \App\Services\BusinessCentralVatService($settings))->taxFor('ITM00038', $sale->contact_id);
            $this->fail('Changed imported taxes must be detected.');
        } catch (\App\Exceptions\BusinessCentralConfigurationException $e) {
            $this->assertStringContainsString('changed or removed', $e->getMessage());
        }
    }

    public function test_bc_vat_sale_rows_show_inclusive_prices_even_with_inline_tax_off_and_use_each_customer_group(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-ROW');
        $line = $sale->sell_lines()->firstOrFail();
        $line->product->update(['enable_stock' => false]);
        $line->variations->update(['default_sell_price' => 100, 'sell_price_inc_tax' => 100]);
        $vat = $this->importVatFixture($business);
        $settings = AdminSetting::first();
        $configuration = $settings->business_central_vat_configuration;
        $configuration['items'][0]['lastDirectCost'] = 120.125;
        $settings->update(['business_central_vat_configuration' => $configuration]);
        $this->assertSame(120.125, (new \App\Services\BusinessCentralVatService($settings))
            ->lastPurchaseCostFor('ITM00038', $business->id));
        $this->assertNull((new \App\Services\BusinessCentralVatService($settings))
            ->lastPurchaseCostFor('ITM00038', $business->id + 1));
        $foreign = Contact::create([
            'business_id' => $business->id, 'type' => 'customer', 'name' => 'Foreign',
            'custom_field1' => 'EXPORT', 'mobile' => '-', 'created_by' => $business->owner_id,
        ]);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-vat-row/{variation_id}/{location_id}',
            [\App\Http\Controllers\SellPosController::class, 'getProductRow']
        );
        $this->actingAs(User::findOrFail($business->owner_id))->withSession([
            'user.business_id' => $business->id,
            'business' => ['common_settings' => [], 'quantity_precision' => 2, 'enable_inline_tax' => 0],
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ]);
        foreach (['true', 'false'] as $direct) {
            foreach ([$sale->contact_id => 116, $foreign->id => 100] as $contactId => $gross) {
                $response = $this->getJson('http://localhost/test-vat-row/'.$line->variation_id.'/'.$sale->location_id.'?'.http_build_query([
                    'product_row' => 0, 'customer_id' => $contactId, 'is_direct_sell' => $direct,
                    'bc_line_layout' => 1,
                ]))->assertOk()->assertJson(['success' => true]);
                $document = new \DOMDocument();
                @$document->loadHTML($response->json('html_content'));
                $xpath = new \DOMXPath($document);
                $this->assertSame('120.125', $xpath->query('//tr[@data-purchase-cost]')->item(0)->getAttribute('data-purchase-cost'));
                $this->assertSame(1, $xpath->query('//div[contains(@class, "pos-purchase-cost-warning")]')->length);
                $this->assertSame((string) $contactId, $xpath->query('//tr[@data-bc-vat-customer]')->item(0)->getAttribute('data-bc-vat-customer'));
                $price = $xpath->query('//input[contains(@class, "pos_unit_price_inc_tax")]')->item(0);
                $this->assertEquals($gross, (float) str_replace(',', '', $price->getAttribute('value')));
                $this->assertStringNotContainsString('hide', $price->parentNode->getAttribute('class'));
                $taxId = $vat->taxFor('ITM00038', $contactId)['taxId'];
                $taxInput = $xpath->query('//input[contains(@name, "[tax_id]")]')->item(0);
                $this->assertSame((string) $taxId, $taxInput->getAttribute('value'));
                $taxSelect = $xpath->query('//select[contains(@class, "tax_id")]')->item(0);
                $this->assertTrue($taxSelect->hasAttribute('disabled'));
            }
        }
        $response = $this->getJson('http://localhost/test-vat-row/'.$line->variation_id.'/'.$sale->location_id.'?product_row=0&customer_id=99999')
            ->assertOk()->assertJson(['success' => false]);
        $this->assertSame('Selected customer ID 99999 was not found in this business. Select an active customer before selling.', $response->json('msg'));
    }

    public function test_purchase_cost_warning_uses_latest_received_net_cost_not_tax_or_import_order(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('PURCHASE-COST');
        $line = $sale->sell_lines()->firstOrFail();
        $util = app(\App\Utils\ProductUtil::class);
        $this->assertEquals(10, $util->getLastPurchaseCost($line->variation_id, $business->id));
        foreach ([
            ['received', '2026-12-12', 19.1361],
            ['received', '2026-12-10', 40],
            ['ordered', '2026-12-14', 50],
        ] as $index => [$status, $date, $cost]) {
            $purchase = $sale->replicate();
            $purchase->fill(['type' => 'purchase', 'status' => $status, 'transaction_date' => $date,
                'invoice_no' => 'COST-'.$index, 'bc_posting_key' => null])->save();
            \App\PurchaseLine::create([
                'transaction_id' => $purchase->id, 'product_id' => $line->product_id,
                'variation_id' => $line->variation_id, 'quantity' => 1,
                'purchase_price' => $cost, 'pp_without_discount' => $cost,
                'purchase_price_inc_tax' => $cost * 1.16, 'item_tax' => $cost * 0.16,
            ]);
        }
        $this->assertEquals(19.1361, $util->getLastPurchaseCost($line->variation_id, $business->id));
        $this->assertNull($util->getLastPurchaseCost($line->variation_id, $business->id + 1));
    }

    public function test_bc_vat_sale_rows_preserve_fractional_prices_with_zero_currency_precision(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-ROUNDING');
        $line = $sale->sell_lines()->firstOrFail();
        $line->product->update(['enable_stock' => false]);
        $line->variations->update(['default_sell_price' => 5.382, 'sell_price_inc_tax' => 6.24312]);
        $vat = $this->importVatFixture($business);
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-vat-precision-row/{variation_id}/{location_id}',
            [\App\Http\Controllers\SellPosController::class, 'getProductRow']
        );
        $this->actingAs(User::findOrFail($business->owner_id))->withSession([
            'user.business_id' => $business->id,
            'business' => ['common_settings' => [], 'quantity_precision' => 0, 'currency_precision' => 0, 'enable_inline_tax' => 0],
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ]);
        foreach (['true', 'false'] as $direct) {
            $response = $this->getJson('http://localhost/test-vat-precision-row/'.$line->variation_id.'/'.$sale->location_id.'?'.http_build_query([
                'product_row' => 0, 'customer_id' => $sale->contact_id, 'is_direct_sell' => $direct,
                'bc_line_layout' => 0,
            ]))->assertOk()->assertJson(['success' => true]);
            $document = new \DOMDocument();
            @$document->loadHTML($response->json('html_content'));
            $xpath = new \DOMXPath($document);
            $getValue = fn ($class) => $xpath->query('//input[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]')->item(0)->getAttribute('value');
            $this->assertEquals(5.382, (float) $getValue('pos_unit_price'));
            $this->assertEquals(6.24, (float) $getValue('pos_unit_price_inc_tax'));
            $this->assertEquals(0.86, (float) $getValue('item_tax'));
            $taxId = $vat->taxFor('ITM00038', $sale->contact_id)['taxId'];
            $input = [
                'contact_id' => $sale->contact_id, 'tax_rate_id' => null,
                'products' => [[
                    'product_id' => $line->product_id, 'unit_price' => $getValue('pos_unit_price'),
                    'unit_price_inc_tax' => $getValue('pos_unit_price_inc_tax'), 'item_tax' => $getValue('item_tax'),
                    'tax_id' => $taxId, 'line_discount_amount' => 0, 'quantity' => 1, 'bc_line_total' => $getValue('bc_line_total'),
                ]],
            ];
            $vat->validateSaleInput($business->id, $input);
            $taxSelect = $xpath->query('//select[contains(@class, "tax_id")]')->item(0);
            $this->assertTrue($taxSelect->hasAttribute('disabled'));
            $this->assertSame((string) $taxId, $xpath->query('//input[contains(@name, "[tax_id]")]')->item(0)->getAttribute('value'));
            if ($direct === 'true') {
                $this->assertFalse($xpath->query('//input[contains(@class, "row_discount_amount")]')->item(0)->hasAttribute('readonly'));
            }
        }
        $settings = AdminSetting::first();
        $snapshot = $settings->business_central_vat_configuration;
        $snapshot['rounding'] = array_replace($snapshot['rounding'], ['amountPrecision' => 1, 'vatDirection' => 'Down']);
        $snapshot['customers'][0]['currencyCode'] = 'KSH';
        $settings->update(['business_central_vat_configuration' => $snapshot]);
        $response = $this->getJson('http://localhost/test-vat-precision-row/'.$line->variation_id.'/'.$sale->location_id.'?'.http_build_query([
            'product_row' => 0, 'customer_id' => $sale->contact_id, 'is_direct_sell' => 'false', 'bc_line_layout' => 0,
        ]))->assertOk()->assertJson(['success' => true]);
        $document = new \DOMDocument();
        @$document->loadHTML($response->json('html_content'));
        $xpath = new \DOMXPath($document);
        $this->assertEquals(6, $xpath->query('//input[contains(@class, "pos_unit_price_inc_tax")]')->item(0)->getAttribute('value'));
        $this->assertEquals(1, $xpath->query('//input[@class="item_tax"]')->item(0)->getAttribute('value'));
        $configuration = json_decode($xpath->query('//tr[@data-bc-vat-configuration]')->item(0)->getAttribute('data-bc-vat-configuration'), true);
        $this->assertSame('KSH', $configuration['rounding']['currencyCode']);
        $this->assertSame('Nearest', $configuration['rounding']['vatDirection']);
    }

    public function test_trusted_bc_bonus_is_persisted_on_new_and_edited_sale_lines(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('BC-TRUSTED-BONUS');
        $existing = $sale->sell_lines()->firstOrFail();
        $product = [
            'product_id' => $existing->product_id, 'variation_id' => $existing->variation_id,
            'quantity' => 2, 'unit_price' => 10, 'unit_price_inc_tax' => 10, 'item_tax' => 0,
            'tax_id' => null, 'line_discount_amount' => 0,
            'bc_bonus_quantity' => 999, 'bonus_trigger_quantity' => 1, 'bonus_free_quantity' => 50,
        ];
        $util = app(\App\Utils\TransactionUtil::class);
        $util->createOrUpdateSellLines($sale, [$product], $sale->location_id, false, 'draft', [], false, [
            ['multiplier' => 1, 'bonusBaseQuantity' => 1],
        ]);
        $saved = $sale->sell_lines()->firstOrFail();
        $this->assertEquals(1, $saved->bonus_quantity);
        $this->assertEquals(1, $saved->bc_bonus_quantity);
        $this->assertEquals(1, $saved->bc_unit_multiplier);

        $product['transaction_sell_lines_id'] = $saved->id;
        $product['quantity'] = 3;
        $util->createOrUpdateSellLines($sale, [$product], $sale->location_id, false, 'draft', [], false, [
            ['multiplier' => 1, 'bonusBaseQuantity' => 2],
        ]);
        $saved->refresh();
        $this->assertEquals(3, $saved->quantity);
        $this->assertEquals(2, $saved->bonus_quantity);
        $this->assertEquals(2, $saved->bc_bonus_quantity);
        $this->assertEquals(1, $saved->bc_unit_multiplier);
    }

    public function test_missing_trusted_bc_quote_line_is_rejected_before_updating_sales(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('BC-INVALID-QUOTE');
        $existing = $sale->sell_lines()->firstOrFail();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('BC pricing quote does not match');
        app(\App\Utils\TransactionUtil::class)->createOrUpdateSellLines(
            $sale, [['product_id' => $existing->product_id]], $sale->location_id, false, 'draft', [], false, []
        );
    }

    public function test_bc_priced_stock_transitions_use_base_units_and_bonus_once(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('BC-BONUS-STOCK');
        $line = $sale->sell_lines()->firstOrFail();
        $variation = Variation::findOrFail($line->variation_id);
        DB::table('variation_location_details')->insert([
            'product_id' => $line->product_id, 'variation_id' => $line->variation_id,
            'product_variation_id' => $variation->product_variation_id,
            'location_id' => $sale->location_id, 'qty_available' => 100,
        ]);
        $input = ['location_id' => $sale->location_id, 'products' => [[
            'product_id' => $line->product_id, 'variation_id' => $line->variation_id,
            'transaction_sell_lines_id' => $line->id, 'quantity' => 2, 'product_type' => 'single',
            'bonus_trigger_quantity' => 1, 'bonus_free_quantity' => 99,
        ]]];
        $pricing = [['multiplier' => 10, 'bonusBaseQuantity' => 10]];
        $util = app(\App\Utils\ProductUtil::class);
        $sale->status = 'final';
        $util->adjustProductStockForInvoice('draft', $sale, $input, false, $pricing);
        $this->assertDatabaseHas('variation_location_details', [
            'variation_id' => $line->variation_id, 'location_id' => $sale->location_id, 'qty_available' => 70,
        ]);
        $sale->status = 'draft';
        $util->adjustProductStockForInvoice('final', $sale, $input, false, $pricing);
        $this->assertDatabaseHas('variation_location_details', [
            'variation_id' => $line->variation_id, 'location_id' => $sale->location_id, 'qty_available' => 100,
        ]);
        unset($input['products'][0]['transaction_sell_lines_id']);
        $sale->status = 'final';
        $util->adjustProductStockForInvoice('final', $sale, $input, false, $pricing);
        $this->assertDatabaseHas('variation_location_details', [
            'variation_id' => $line->variation_id, 'location_id' => $sale->location_id, 'qty_available' => 70,
        ]);
    }

    public function test_bc_vat_whole_shilling_rounding_validates_and_persists_exact_amounts_for_posting(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-WHOLE-SHILLING');
        $this->importVatFixture($business);
        $settings = AdminSetting::first();
        $snapshot = $settings->business_central_vat_configuration;
        $snapshot['rounding'] = [
            'currencyCode' => '', 'amountPrecision' => 1, 'unitAmountPrecision' => 0.0001, 'vatDirection' => 'Down',
            'invoiceEnabled' => true, 'invoicePrecision' => 1, 'invoiceDirection' => 'Up',
        ];
        $settings->update(['business_central_vat_configuration' => $snapshot]);
        $vat = new \App\Services\BusinessCentralVatService($settings);
        $tax = $vat->taxFor('ITM00038', $sale->contact_id);
        $line = $sale->sell_lines()->firstOrFail();
        $this->withSession(['currency' => ['decimal_separator' => '.', 'thousand_separator' => ',']]);
        $input = [
            'contact_id' => $sale->contact_id, 'tax_rate_id' => null, 'final_total' => 44, 'round_off_amount' => 0,
            'products' => [[
                'product_id' => $line->product_id, 'variation_id' => $line->variation_id, 'quantity' => 7,
                'unit_price' => 5.382, 'unit_price_inc_tax' => 6.2857, 'item_tax' => 0.8571,
                'tax_id' => $tax['taxId'], 'line_discount_amount' => 0, 'bc_line_total' => 44,
            ]],
        ];
        $totals = $vat->validateSaleInput($business->id, $input);
        $this->assertEquals(44, $totals['final_total']);
        $this->assertEquals(38, $input['products'][0]['bc_line_net_amount']);
        $this->assertEquals(6, $input['products'][0]['bc_line_vat_amount']);
        $extra = [
            'bc_line_net_amount' => 'bc_line_net_amount', 'bc_line_vat_amount' => 'bc_line_vat_amount',
            'bc_line_total' => 'bc_line_total', 'bc_line_discount_amount' => 'bc_line_discount_amount',
        ];
        app(\App\Utils\TransactionUtil::class)->createOrUpdateSellLines($sale, $input['products'], $sale->location_id, false, 'draft', $extra);
        $saved = $sale->sell_lines()->firstOrFail();
        $this->assertEquals(44, $saved->bc_line_total);
        $this->assertEquals(38, $saved->bc_line_net_amount);
        $this->assertEquals(6, $saved->bc_line_vat_amount);
        $input['products'][0]['transaction_sell_lines_id'] = $saved->id;
        $input['products'][0] = array_replace($input['products'][0], [
            'quantity' => 1, 'unit_price_inc_tax' => 5, 'item_tax' => 0, 'bc_line_total' => 5,
        ]);
        $input['final_total'] = 5;
        $vat->validateSaleInput($business->id, $input);
        app(\App\Utils\TransactionUtil::class)->createOrUpdateSellLines($sale, $input['products'], $sale->location_id, false, 'draft', $extra);
        $this->assertSame(1, $sale->sell_lines()->count());
        $this->assertEquals(5, $saved->fresh()->bc_line_total);
        $this->assertEquals(0, $saved->fresh()->bc_line_vat_amount);
        $sale->update(['final_total' => 5]);
        $sale->unsetRelation('sell_lines');
        $payload = null;
        Http::fake(function ($request) use (&$payload) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            $xml = simplexml_load_string($request->body());
            $payload = json_decode((string) $xml->xpath('//*[local-name()="saleJson"]')[0], true);
            return Http::response($this->vatSoapResponse($operation, ['id' => 'rounded-invoice', 'number' => 'BC-ROUND']));
        });
        app(BusinessCentralSyncService::class)->syncSale($sale);
        $this->assertEquals(5.382, $payload['lines'][0]['unitPrice']);
        $this->assertEquals(1, $payload['lines'][0]['quantity']);
        $this->assertEquals(5, $payload['expectedTotalIncludingVat']);
        $invalid = $input;
        $invalid['products'][0]['bc_line_total'] = 43;
        try {
            $vat->validateSaleInput($business->id, $invalid);
            $this->fail('A stale or manipulated rounded line total must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('products', $exception->errors());
        }
    }

    public function test_bc_vat_preserves_explicit_local_currency_and_uses_its_rounding_instead_of_gl_rounding(): void
    {
        $business = $this->configureIntegration();
        $sale = ($this->createSaleFixture($business))('VAT-KSH-CURRENCY');
        $line = $sale->sell_lines()->firstOrFail();
        $line->product->update(['sku' => 'ITM00088']);
        $line->variations->update(['sub_sku' => 'ITM00088']);
        $this->importVatFixture($business);
        $settings = AdminSetting::first();
        $snapshot = $settings->business_central_vat_configuration;
        $snapshot['rounding'] = array_replace($snapshot['rounding'], [
            'amountPrecision' => 1, 'vatDirection' => 'Down', 'invoiceEnabled' => true,
            'invoicePrecision' => 1, 'invoiceDirection' => 'Up',
        ]);
        $snapshot['customers'][0]['currencyCode'] = 'KSH';
        $snapshot['items'][0]['number'] = 'ITM00088';
        $settings->update(['business_central_vat_configuration' => $snapshot]);
        $vat = new \App\Services\BusinessCentralVatService($settings);
        $this->assertSame('Down', $vat->rounding()->settings['vatDirection']);
        $this->assertSame('Nearest', $vat->rounding($sale->contact_id)->settings['vatDirection']);
        $this->assertSame('KSH', $vat->rounding($sale->contact_id)->settings['currencyCode']);
        $tax = $vat->taxFor('ITM00088', $sale->contact_id);
        $this->withSession(['currency' => ['decimal_separator' => '.', 'thousand_separator' => ',']]);
        $input = [
            'contact_id' => $sale->contact_id, 'tax_rate_id' => null, 'final_total' => 6, 'round_off_amount' => 0,
            'products' => [[
                'product_id' => $line->product_id, 'quantity' => 1, 'unit_price' => 5.382,
                'unit_price_inc_tax' => 6, 'item_tax' => 1, 'tax_id' => $tax['taxId'],
                'line_discount_amount' => 0, 'bc_line_total' => 6,
            ]],
        ];
        $totals = $vat->validateSaleInput($business->id, $input);
        $this->assertEquals(6, $totals['final_total']);
        $this->assertEquals(5, $input['products'][0]['bc_line_net_amount']);
        $this->assertEquals(1, $input['products'][0]['bc_line_vat_amount']);
        $wrongCurrency = array_replace_recursive($input, [
            'final_total' => 5, 'products' => [['unit_price_inc_tax' => 5, 'item_tax' => 0, 'bc_line_total' => 5]],
        ]);
        try {
            $vat->validateSaleInput($business->id, $wrongCurrency);
            $this->fail('GL rounding must not replace the explicit KSH currency rounding.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('products', $exception->errors());
        }
        $line->update([
            'unit_price_before_discount' => 5.382, 'unit_price' => 5.382, 'unit_price_inc_tax' => 6,
            'tax_id' => $tax['taxId'], 'item_tax' => 1, 'bc_line_net_amount' => 5, 'bc_line_vat_amount' => 1,
            'bc_line_total' => 6, 'bc_line_discount_amount' => 0,
        ]);
        $sale->update(['final_total' => 6]);
        $payload = null;
        Http::fake(function ($request) use (&$payload) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            $xml = simplexml_load_string($request->body());
            $payload = json_decode((string) $xml->xpath('//*[local-name()="saleJson"]')[0], true);
            return Http::response($this->vatSoapResponse($operation, ['id' => 'ksh-invoice', 'number' => 'BC-KSH']));
        });
        app(BusinessCentralSyncService::class)->syncSale($sale);
        $this->assertSame('KSH', $payload['documentCurrencyCode']);
        $this->assertSame('ITM00088', $payload['lines'][0]['lineObjectNumber']);
        $this->assertEquals(5.382, $payload['lines'][0]['unitPrice']);
        $this->assertEquals(6, $payload['expectedTotalIncludingVat']);
        $missingCurrency = $snapshot;
        $missingCurrency['currencies'] = [];
        $foreignCurrency = $snapshot;
        $foreignCurrency['customers'][0]['currencyCode'] = 'USD';
        $legacy = $snapshot;
        unset($legacy['currencies']);
        foreach ([
            [$missingCurrency, 'Synchronize BC currency rounding'],
            [$foreignCurrency, 'only BC local currency'],
            [$legacy, 'extension 1.12.0.0'],
        ] as [$configuration, $error]) {
            $settings->update(['business_central_vat_configuration' => $configuration]);
            try {
                (new \App\Services\BusinessCentralVatService($settings))->rounding($sale->contact_id);
                $this->fail('Missing or foreign currency metadata must not silently use LCY defaults.');
            } catch (\App\Exceptions\BusinessCentralConfigurationException $exception) {
                $this->assertStringContainsString($error, $exception->getMessage());
            }
        }
    }

    public function test_bc_vat_rounding_uses_cumulative_vat_discounts_and_invoice_direction(): void
    {
        $rounding = new \App\Services\BusinessCentralRounding([
            'amountPrecision' => 1, 'unitAmountPrecision' => 0.0001, 'vatDirection' => 'Down',
            'invoiceEnabled' => true, 'invoicePrecision' => 5, 'invoiceDirection' => 'Up',
        ]);
        $line = ['unitPrice' => 5.382, 'quantity' => 1, 'discountType' => 'fixed', 'discount' => 0, 'rate' => 16, 'group' => 'VAT16'];
        $amounts = $rounding->lines([$line, $line, array_replace($line, ['group' => 'OTHER'])]);
        $this->assertEquals([5, 6, 5], array_column($amounts, 'gross'));
        $this->assertEquals([0, 1, 0], array_column($amounts, 'vat'));
        $this->assertEquals(20, $rounding->total(array_sum(array_column($amounts, 'gross'))));
        $discounted = $rounding->lines([array_replace($line, ['unitPrice' => 538.2, 'discountType' => 'percentage', 'discount' => 10])])[0];
        $this->assertEquals(['net' => 484, 'vat' => 77, 'gross' => 561, 'discount' => 54], $discounted);
        $fixed = $rounding->lines([array_replace($line, ['quantity' => 10, 'discount' => 0.5])])[0];
        $this->assertEquals(['net' => 49, 'vat' => 7, 'gross' => 56, 'discount' => 5], $fixed);
        $halfShilling = $rounding->lines([array_replace($line, ['discount' => 0.495])])[0];
        $this->assertEquals(0, $halfShilling['discount']);
    }

    public function test_bc_vat_invalid_import_rolls_back_tax_changes_and_preserves_previous_snapshot(): void
    {
        $business = $this->configureIntegration();
        $this->importVatFixture($business);
        $settings = AdminSetting::first();
        $before = $settings->business_central_vat_configuration;
        $invalid = $this->vatConfigurationFixture();
        $invalid['setups'][0]['rate'] = 8;
        $invalid['items'][] = $invalid['items'][0];
        $client = \Mockery::mock(\App\Services\BusinessCentralClient::class);
        $client->shouldReceive('vatConfiguration')->once()->andReturn($invalid);
        try {
            (new \App\Services\BusinessCentralVatService($settings))->import($client, $business->owner_id);
            $this->fail('Duplicate VAT item data must fail atomically.');
        } catch (\App\Exceptions\BusinessCentralConfigurationException $e) {
            $this->assertStringContainsString('invalid or duplicate VAT items', $e->getMessage());
        }
        $this->assertSame($before, AdminSetting::first()->business_central_vat_configuration);
        $this->assertEquals(16, \App\TaxRate::find($before['setups'][0]['taxId'])->amount);
    }

    protected function importVatFixture(Business $business): \App\Services\BusinessCentralVatService
    {
        AdminSetting::first()->update([
            'business_central_vat_enabled' => true,
            'business_central_vat_catalog_group' => 'LOCAL',
            'business_central_sales_codeunit_url' => 'https://bc.test/soap',
        ]);
        Http::fake(function ($request) {
            if (str_ends_with($request->header('SOAPAction')[0] ?? '', ':GetVatConfiguration')) {
                return Http::response($this->vatSoapResponse('GetVatConfiguration', $this->vatConfigurationFixture()));
            }
        });
        $settings = AdminSetting::first();
        $vat = new \App\Services\BusinessCentralVatService($settings);
        $vat->import(new \App\Services\BusinessCentralClient($settings), $business->owner_id);

        return $vat;
    }

    protected function vatConfigurationFixture(): array
    {
        return [
            'localCurrencyCode' => 'KSH',
            'currencies' => [[
                'code' => 'KSH',
                'rounding' => [
                    'currencyCode' => 'KSH', 'amountPrecision' => 1, 'unitAmountPrecision' => 0.01,
                    'vatDirection' => 'Nearest', 'invoiceEnabled' => true, 'invoicePrecision' => 1, 'invoiceDirection' => 'Nearest',
                ],
            ]],
            'rounding' => [
                'currencyCode' => '', 'amountPrecision' => 0.01, 'unitAmountPrecision' => 0.0001, 'vatDirection' => 'Nearest',
                'invoiceEnabled' => false, 'invoicePrecision' => 0.01, 'invoiceDirection' => 'Nearest',
            ],
            'items' => [
                ['number' => 'ITM00038', 'productGroup' => 'VAT16'],
                ['number' => 'ITM8', 'productGroup' => 'VAT8'],
                ['number' => 'ITMZERO', 'productGroup' => 'ZERO'],
            ],
            'customers' => [
                ['number' => 'CUS003018', 'businessGroup' => 'LOCAL', 'currencyCode' => ''],
                ['number' => 'EXPORT', 'businessGroup' => 'FOREIGN', 'currencyCode' => ''],
                ['number' => 'BLANK', 'businessGroup' => '', 'currencyCode' => ''],
            ],
            'setups' => [
                ['businessGroup' => 'LOCAL', 'productGroup' => 'VAT16', 'rate' => 16, 'calculationType' => 'Normal VAT', 'vatIdentifier' => 'VAT16'],
                ['businessGroup' => 'LOCAL', 'productGroup' => 'VAT8', 'rate' => 8, 'calculationType' => 'Normal VAT', 'vatIdentifier' => 'VAT8'],
                ['businessGroup' => 'LOCAL', 'productGroup' => 'ZERO', 'rate' => 0, 'calculationType' => 'Normal VAT', 'vatIdentifier' => 'ZERO'],
                ['businessGroup' => 'FOREIGN', 'productGroup' => 'VAT16', 'rate' => 0, 'calculationType' => 'Normal VAT', 'vatIdentifier' => 'VAT16'],
                ['businessGroup' => '', 'productGroup' => 'VAT16', 'rate' => 0, 'calculationType' => 'Normal VAT', 'vatIdentifier' => 'VAT16'],
            ],
        ];
    }

    protected function vatSoapResponse(string $operation, array $response): string
    {
        return '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'.$operation.'_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/soap"><return_value>'
            .htmlspecialchars(json_encode(['success' => true] + $response), ENT_XML1).'</return_value></'.$operation.'_Result></soap:Body></soap:Envelope>';
    }

    protected function requestManualMpesaApproval(Transaction $sale, array $payments, string $password)
    {
        $cashier = User::findOrFail($sale->created_by);
        foreach (['sell.create', 'location.'.$sale->location_id] as $permission) {
            $cashier->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission));
        }
        \Illuminate\Support\Facades\Route::middleware('web')->post(
            '/test-manual-mpesa-approval', [\App\Http\Controllers\PosSupervisorApprovalController::class, 'store']
        );
        $rows = [];
        $change = 0;
        foreach ($payments as $payment) {
            if (! empty($payment['is_return'])) {
                $change += $payment['amount'];
                $rows['change_return'] = ['method' => $payment['method']];
            } else {
                $payment['amount'] = (string) $payment['amount'];
                $rows[] = $payment;
            }
        }

        return $this->actingAs($cashier)->withSession([
            'user.business_id' => $sale->business_id, 'user.id' => $cashier->id,
        ])->postJson('http://localhost/test-manual-mpesa-approval', [
            'password' => $password, 'action' => 'mpesa_overpayment', 'location_id' => $sale->location_id,
            'contact_id' => $sale->contact_id, 'final_total' => $sale->final_total,
            'change_return' => $change, 'payment' => $rows,
        ]);
    }

    protected function createSaleFixture(Business $business): \Closure
    {
        $invoiceLayout = InvoiceLayout::create(['name' => 'Default Layout', 'business_id' => $business->id]);
        $invoiceScheme = InvoiceScheme::create([
            'business_id' => $business->id,
            'name' => 'Default Scheme',
            'scheme_type' => 'blank',
            'start_number' => 1,
            'invoice_count' => 0,
            'total_digits' => 4,
            'is_default' => true,
        ]);
        $locationId = DB::table('business_locations')->insertGetId([
            'business_id' => $business->id,
            'name' => 'Main Branch',
            'country' => 'Kenya',
            'state' => 'Nairobi',
            'city' => 'Nairobi',
            'zip_code' => '00100',
            'invoice_scheme_id' => $invoiceScheme->id,
            'invoice_layout_id' => $invoiceLayout->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        BusinessCentralLocationMapping::create([
            'business_id' => $business->id,
            'pos_location_id' => $locationId,
            'bc_location_code' => 'HQ',
            'bc_location_id' => 'bc-location-guid',
            'enabled' => true,
        ]);
        $unitId = DB::table('units')->insertGetId([
            'business_id' => $business->id,
            'actual_name' => 'Pieces',
            'short_name' => 'PCS',
            'allow_decimal' => true,
            'created_by' => $business->owner_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $product = Product::create([
            'business_id' => $business->id,
            'unit_id' => $unitId,
            'name' => 'Tracked Item',
            'sku' => 'ITM00038',
            'type' => 'single',
            'tax_type' => 'exclusive',
            'barcode_type' => 'C128',
            'enable_stock' => true,
            'created_by' => $business->owner_id,
        ]);
        $productVariation = ProductVariation::create([
            'product_id' => $product->id,
            'name' => 'DUMMY',
            'is_dummy' => true,
        ]);
        $variation = Variation::create([
            'product_id' => $product->id,
            'product_variation_id' => $productVariation->id,
            'name' => 'DUMMY',
            'sub_sku' => 'ITM00038',
            'default_purchase_price' => 10,
            'dpp_inc_tax' => 10,
            'default_sell_price' => 15,
            'sell_price_inc_tax' => 15,
        ]);
        $contact = Contact::create([
            'business_id' => $business->id,
            'type' => 'customer',
            'name' => 'Tracked Customer',
            'mobile' => '-',
            'created_by' => $business->owner_id,
            'contact_status' => 'active',
            'contact_id' => 'CUS003018',
            'custom_field1' => 'CUS003018',
        ]);
        BusinessCentralMapping::create([
            'business_id' => $business->id,
            'entity_type' => 'customer',
            'local_id' => $contact->id,
            'bc_id' => 'bc-customer-id',
            'bc_number' => 'CUS003018',
            'status' => 'synced',
        ]);
        BusinessCentralSalesperson::create([
            'business_id' => $business->id,
            'pos_user_id' => $business->owner_id,
            'bc_id' => 'bc-sp-id',
            'code' => 'SHERRY',
            'display_name' => 'Sherry Seller',
            'available_in_bc' => true,
            'blocked' => false,
        ]);

        return function (string $invoiceNo) use ($business, $locationId, $contact, $product, $variation) {
            $transaction = Transaction::create([
                'business_id' => $business->id,
                'location_id' => $locationId,
                'type' => 'sell',
                'status' => 'final',
                'payment_status' => 'paid',
                'contact_id' => $contact->id,
                'invoice_no' => $invoiceNo,
                'transaction_date' => now(),
                'total_before_tax' => 15,
                'final_total' => 15,
                'created_by' => $business->owner_id,
            ]);
            $transaction->sell_lines()->create([
                'product_id' => $product->id,
                'variation_id' => $variation->id,
                'quantity' => 1,
                'unit_price_before_discount' => 15,
                'unit_price' => 15,
                'unit_price_inc_tax' => 15,
                'item_tax' => 0,
            ]);

            return $transaction;
        };
    }

    protected function createScaleBarcodeFixture(): array
    {
        $business = $this->configureIntegration();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $business->update([
            'pos_settings' => json_encode(['enable_weighing_scale' => 1]),
            'weighing_scale_setting' => [
                'label_prefix' => '21', 'product_sku_length' => 4, 'qty_length' => 4, 'qty_length_decimal' => -1,
            ],
        ]);
        $sale = ($this->createSaleFixture($business))('SCALE-LABEL');
        $line = $sale->sell_lines()->firstOrFail();
        $line->product->update(['sku' => '10011', 'barcode_type' => 'EAN-13']);
        Variation::findOrFail($line->variation_id)->update(['sub_sku' => '10011']);
        $line->product->product_locations()->attach($sale->location_id);
        $owner = User::findOrFail($business->owner_id);
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/test-scale-barcode-search', [\App\Http\Controllers\ProductController::class, 'getProducts']
        );
        $this->actingAs($owner)->withSession([
            'user.business_id' => $business->id,
            'business' => ['quantity_precision' => 3, 'common_settings' => []],
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ])->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);

        return [$business, $sale, $line, 'http://localhost/test-scale-barcode-search?weighing_barcode_lookup=1&term=2110011000253&location_id='.$sale->location_id];
    }

    protected function configureIntegration(): Business
    {
        $owner = User::factory()->create();
        $currencyId = DB::table('currencies')->insertGetId([
            'country' => 'Kenya',
            'currency' => 'Kenyan Shilling',
            'code' => 'KES',
            'symbol' => 'KSh',
            'thousand_separator' => ',',
            'decimal_separator' => '.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $business = Business::create([
            'name' => 'BC Test Business',
            'currency_id' => $currencyId,
            'tax_number_1' => 'P000000000A',
            'tax_label_1' => 'PIN',
            'owner_id' => $owner->id,
            'stop_selling_before' => 0,
            'weighing_scale_setting' => '{}',
        ]);
        $owner->update(['business_id' => $business->id]);

        AdminSetting::first()->update([
            'business_central_enabled' => true,
            'business_central_business_id' => $business->id,
            'business_central_api_url' => 'https://bc.test/BC240/api/v2.0',
            'business_central_company_id' => 'company-id',
            'business_central_auth_type' => 'basic',
            'business_central_username' => 'pos-user',
            'business_central_secret' => 'secret',
        ]);

        return $business;
    }
}
