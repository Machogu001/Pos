<?php

namespace Tests\Feature;

use App\AdminSetting;
use App\Business;
use App\Exceptions\BusinessCentralResponseException;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\RoleController;
use App\Services\BusinessCentralSyncService;
use App\Services\BusinessCentralClient;
use App\Services\BusinessCentralPriceSnapshotService;
use App\User;
use App\Utils\ProductUtil;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BusinessCentralSyncPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $currencyId = DB::table('currencies')->insertGetId([
            'country' => 'Kenya', 'currency' => 'Kenyan Shilling', 'code' => 'KES',
            'symbol' => 'KSh', 'thousand_separator' => ',', 'decimal_separator' => '.',
        ]);
        $this->business = Business::create([
            'name' => 'BC Permission Test', 'currency_id' => $currencyId, 'owner_id' => $this->user->id,
            'tax_number_1' => 'P000000000A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
        $this->user->update(['business_id' => $this->business->id]);
        AdminSetting::first()->update([
            'business_central_enabled' => true, 'business_central_business_id' => $this->business->id,
        ]);
        Route::middleware(['web', 'auth'])->group(function () {
            Route::post('/test-bc-sync', [AdminController::class, 'runBusinessCentralSync']);
            Route::get('/test-bc-status', [AdminController::class, 'userBusinessCentralSyncStatus']);
            Route::post('/test-bc-settings', [AdminController::class, 'updateSettings']);
            Route::post('/test-bc-role', [RoleController::class, 'store']);
            Route::put('/test-bc-role/{id}', [RoleController::class, 'update']);
        });
        $controller = Mockery::mock(AdminController::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $controller->shouldNotReceive('startBusinessCentralBackgroundSync');
        $this->app->instance(AdminController::class, $controller);
        $this->actingAs($this->user)->withSession(['user.business_id' => $this->business->id]);
    }

    public function test_sync_requires_permission_enabled_integration_and_matching_user_business(): void
    {
        $this->postJson('http://localhost/test-bc-sync')->assertForbidden();
        $this->getJson('http://localhost/test-bc-status')->assertForbidden();
        $this->assertStringNotContainsString('bc-sync-launch', view('layouts.partials.business_central_sync_button')->render());

        $this->user->givePermissionTo('business_central.sync');
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->postJson('http://localhost/test-bc-sync')->assertForbidden();
        $this->getJson('http://localhost/test-bc-status')->assertForbidden();
        AdminSetting::first()->update(['business_central_enabled' => true]);
        $this->withSession(['user.business_id' => $this->business->id + 1]);
        $this->postJson('http://localhost/test-bc-sync')->assertForbidden();
        $this->getJson('http://localhost/test-bc-status')->assertForbidden();
        $this->withSession(['user.business_id' => $this->business->id]);
        AdminSetting::first()->update(['business_central_business_id' => $this->business->id + 1]);
        $this->postJson('http://localhost/test-bc-sync')->assertForbidden();
        $this->getJson('http://localhost/test-bc-status')->assertForbidden();
    }

    public function test_permitted_user_starts_sync_reuses_active_run_and_cannot_change_settings(): void
    {
        $this->user->givePermissionTo('business_central.sync');
        $before = AdminSetting::first()->getAttributes();
        $this->mockWorker();
        $this->postJson('http://localhost/test-bc-sync', ['business_central_enabled' => false])
            ->assertStatus(202)->assertJsonPath('already_running', false);
        $this->postJson('http://localhost/test-bc-sync')->assertStatus(202)->assertJsonPath('already_running', true);
        $status = [
            'business_id' => $this->business->id, 'state' => 'running', 'step' => 'Items',
            'progress' => 37.5, 'counts' => ['items' => 42], 'updated_at' => now()->toDateTimeString(),
        ];
        Cache::put(BusinessCentralSyncService::SYNC_STATUS_CACHE_KEY, $status);
        $this->getJson('http://localhost/test-bc-status')->assertExactJson($status);
        $this->postJson('http://localhost/test-bc-settings', ['business_central_enabled' => false])->assertForbidden();
        $this->assertSame($before, AdminSetting::first()->getAttributes());
        $this->assertStringContainsString('bc-sync-launch', view('layouts.partials.business_central_sync_button')->render());
        $this->assertStringContainsString('bc-user-sync-modal', view('layouts.partials.business_central_sync_modal')->render());
    }

    public function test_progress_does_not_expose_another_business_or_legacy_unscoped_run(): void
    {
        $this->user->givePermissionTo('business_central.sync');
        foreach ([['business_id' => $this->business->id + 1], []] as $scope) {
            Cache::put(BusinessCentralSyncService::SYNC_STATUS_CACHE_KEY, array_merge($scope, [
                'state' => 'running', 'message' => 'Other customer details', 'updated_at' => now()->toDateTimeString(),
            ]));
            $this->getJson('http://localhost/test-bc-status')->assertExactJson(['state' => 'idle']);
        }
    }

    public function test_stale_progress_can_be_retried(): void
    {
        $this->user->givePermissionTo('business_central.sync');
        Cache::put(BusinessCentralSyncService::SYNC_STATUS_CACHE_KEY, [
            'business_id' => $this->business->id, 'state' => 'running',
            'updated_at' => now()->subMinutes(11)->toDateTimeString(),
        ]);
        $this->mockWorker();
        $this->postJson('http://localhost/test-bc-sync')->assertStatus(202)->assertJsonPath('already_running', false);
    }

    public function test_startup_contention_and_failed_spawn_are_explicit(): void
    {
        $this->user->givePermissionTo('business_central.sync');
        $this->mockWorker(false);
        $lock = Cache::lock('business-central-sync-start', 15);
        $this->assertTrue($lock->get());
        try {
            $this->postJson('http://localhost/test-bc-sync')->assertStatus(409)->assertJsonPath('success', false);
        } finally {
            $lock->release();
        }
        $this->postJson('http://localhost/test-bc-sync')->assertStatus(503)
            ->assertJsonPath('message', __('payment.bc_sync_start_failed'));
        $this->getJson('http://localhost/test-bc-status')->assertJsonPath('state', 'failed');
    }

    public function test_background_service_reports_business_scoped_progress_without_old_run_data(): void
    {
        $this->user->givePermissionTo('business_central.sync');
        Cache::put(BusinessCentralSyncService::SYNC_STATUS_CACHE_KEY, [
            'business_id' => $this->business->id + 1, 'state' => 'failed',
            'message' => 'Private details', 'counts' => ['items' => 99],
        ]);
        $service = Mockery::mock(BusinessCentralSyncService::class, [app(ProductUtil::class)])->makePartial();
        foreach (['syncItems', 'syncCustomers', 'syncVendors', 'syncPurchaseInvoices', 'syncSalespeople',
            'syncInventory', 'syncPendingSales', 'syncInvoicePayments'] as $method) {
            $service->shouldReceive($method)->once()->andReturn(0);
        }
        $service->shouldNotReceive('syncPrices');
        $service->syncAll();
        $response = $this->getJson('http://localhost/test-bc-status')->assertOk()
            ->assertJsonPath('business_id', $this->business->id)->assertJsonPath('state', 'succeeded')
            ->assertJsonPath('progress', 100)->assertJsonPath('counts.items', 0);
        $this->assertStringNotContainsString('Private details', $response->getContent());
    }

    public function test_enabled_price_sync_runs_as_part_of_a_full_sync(): void
    {
        AdminSetting::first()->update([
            'business_central_price_snapshot_sync_enabled' => true,
            'business_central_price_sync_failed' => true,
        ]);
        $snapshot = Mockery::mock(BusinessCentralPriceSnapshotService::class);
        $snapshot->shouldReceive('synchronize')->once()->with(
            Mockery::on(fn ($settings) => $settings->business_central_business_id === $this->business->id),
            Mockery::type(BusinessCentralClient::class)
        )->andReturn(4);
        $this->app->instance(BusinessCentralPriceSnapshotService::class, $snapshot);
        $service = $this->serviceWithOtherSyncSteps();

        $result = $service->syncAll();

        $this->assertSame(4, $result['prices']);
        $this->assertFalse(AdminSetting::first()->business_central_price_sync_failed);
        $this->assertNull($result['price_sync_warning']);
        $status = BusinessCentralSyncService::syncStatus();
        $this->assertSame('succeeded', $status['state']);
        $this->assertSame(4, $status['counts']['prices']);
        $this->assertSame(100, $status['progress']);
    }

    public function test_price_sync_failure_reports_a_warning_and_runs_other_steps(): void
    {
        AdminSetting::first()->update(['business_central_price_snapshot_sync_enabled' => true]);
        $snapshot = Mockery::mock(BusinessCentralPriceSnapshotService::class);
        $snapshot->shouldReceive('synchronize')->once()->andThrow(new \RuntimeException('Pricing API unavailable.'));
        $this->app->instance(BusinessCentralPriceSnapshotService::class, $snapshot);
        $service = $this->serviceWithOtherSyncSteps();

        $result = $service->syncAll();

        $this->assertNull($result['prices']);
        $this->assertTrue(AdminSetting::first()->business_central_price_sync_failed);
        $this->assertStringContainsString('last successful price snapshot was retained', $result['price_sync_warning']);
        $this->assertStringContainsString('Pricing API unavailable.', $result['price_sync_warning']);
        $status = BusinessCentralSyncService::syncStatus();
        $this->assertSame('warning', $status['state']);
        $this->assertSame(100, $status['progress']);
        $this->assertArrayNotHasKey('prices', $status['counts']);
        $this->assertStringContainsString('Pricing API unavailable.', AdminSetting::first()->business_central_last_error);
    }

    public function test_sync_failure_before_prices_marks_the_price_snapshot_stale(): void
    {
        AdminSetting::first()->update(['business_central_price_snapshot_sync_enabled' => true]);
        $service = Mockery::mock(BusinessCentralSyncService::class, [app(ProductUtil::class)])->makePartial();
        $service->shouldReceive('syncItems')->once()->andThrow(new \RuntimeException('Item sync failed.'));

        try {
            $service->syncAll();
            $this->fail('The item sync failure must be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Item sync failed.', $exception->getMessage());
        }

        $this->assertTrue(AdminSetting::first()->business_central_price_sync_failed);
    }

    private function serviceWithOtherSyncSteps(): BusinessCentralSyncService
    {
        $service = Mockery::mock(BusinessCentralSyncService::class, [app(ProductUtil::class)])->makePartial();
        foreach (['syncItems', 'syncCustomers', 'syncVendors', 'syncPurchaseInvoices', 'syncSalespeople',
            'syncInventory', 'syncPendingSales', 'syncInvoicePayments'] as $method) {
            $service->shouldReceive($method)->once()->andReturn(0);
        }

        return $service;
    }

    public function test_progress_displays_original_bc_error_and_retains_context_for_logs(): void
    {
        $this->user->givePermissionTo('business_central.sync');
        $message = 'Posting Date is not within your range of allowed posting dates.';
        $exception = new BusinessCentralResponseException($message, 'Fetching BC items');
        $service = Mockery::mock(BusinessCentralSyncService::class, [app(ProductUtil::class)])->makePartial();
        $service->shouldReceive('syncItems')->once()->andThrow($exception);
        try {
            $service->syncAll();
            $this->fail('The BC error must not be swallowed.');
        } catch (BusinessCentralResponseException $caught) {
            $this->assertSame($exception, $caught);
        }
        $this->getJson('http://localhost/test-bc-status')->assertJsonPath('state', 'failed')->assertJsonPath('message', $message);
        $this->assertStringContainsString('Fetching BC items: '.$message, AdminSetting::first()->business_central_last_error);
    }

    public function test_disabled_integration_rejects_new_grants_from_all_permission_inputs_before_writes(): void
    {
        $this->grantRoleManagement();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $role = $this->createRole();
        $before = Role::count();
        foreach (['permissions', 'radio_option', 'spg_permissions'] as $field) {
            $input = ['name' => 'Unauthorized sync', $field => ['business_central.sync']];
            $this->postJson('http://localhost/test-bc-role', $input)->assertUnprocessable()->assertJsonValidationErrors('permissions');
            $this->putJson('http://localhost/test-bc-role/'.$role->id, $input)->assertUnprocessable()->assertJsonValidationErrors('permissions');
        }
        $this->assertSame($before, Role::count());
        $this->assertSame($role->name, $role->fresh()->name);
        $this->assertFalse($role->fresh()->hasPermissionTo('business_central.sync'));
        $html = view('role.partials.business_central_permissions')->render();
        $this->assertMatchesRegularExpression('/<input[^>]*disabled[^>]*>/s', $html);
    }

    public function test_enabled_grants_can_be_created_retained_while_disabled_and_revoked(): void
    {
        $this->grantRoleManagement();
        $this->postJson('http://localhost/test-bc-role', ['name' => 'Sync clerk', 'permissions' => ['business_central.sync']])
            ->assertRedirect()->assertSessionHas('status.success', 1);
        $role = Role::where('name', 'Sync clerk#'.$this->business->id)->firstOrFail();
        $this->assertTrue($role->hasPermissionTo('business_central.sync'));
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->putJson('http://localhost/test-bc-role/'.$role->id, ['name' => 'Sync clerk', 'permissions' => ['business_central.sync']])
            ->assertRedirect()->assertSessionHas('status.success', 1);
        $this->assertTrue($role->fresh()->hasPermissionTo('business_central.sync'));
        $html = view('role.partials.business_central_permissions', ['role_permissions' => ['business_central.sync']])->render();
        $this->assertStringContainsString('type="hidden"', $html);
        AdminSetting::first()->update(['business_central_enabled' => true]);
        $this->putJson('http://localhost/test-bc-role/'.$role->id, ['name' => 'Sync clerk'])
            ->assertRedirect()->assertSessionHas('status.success', 1);
        $this->assertFalse($role->fresh()->hasPermissionTo('business_central.sync'));
    }

    public function test_role_updates_cannot_grant_permission_to_another_business_role(): void
    {
        $this->grantRoleManagement();
        $role = $this->createRole($this->business->id + 1);
        $this->putJson('http://localhost/test-bc-role/'.$role->id, ['name' => 'Foreign sync', 'permissions' => ['business_central.sync']])
            ->assertNotFound();
        $this->assertSame($role->name, $role->fresh()->name);
        $this->assertFalse($role->fresh()->hasPermissionTo('business_central.sync'));
    }

    private function mockWorker(bool $success = true): void
    {
        $controller = Mockery::mock(AdminController::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $controller->shouldReceive('startBusinessCentralBackgroundSync')->once()->andReturnUsing(function () use ($success) {
            Cache::put(BusinessCentralSyncService::SYNC_STATUS_CACHE_KEY, [
                'business_id' => $this->business->id, 'state' => 'starting', 'progress' => 0,
                'started_at' => now()->toDateTimeString(),
            ]);

            return $success;
        });
        $this->app->instance(AdminController::class, $controller);
    }

    private function grantRoleManagement(): void
    {
        foreach (['roles.create', 'roles.update'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }

    private function createRole(?int $businessId = null): Role
    {
        return Role::create([
            'name' => 'Clerk#'.($businessId ?? $this->business->id),
            'business_id' => $businessId ?? $this->business->id, 'guard_name' => 'web', 'is_default' => 0,
        ]);
    }
}
