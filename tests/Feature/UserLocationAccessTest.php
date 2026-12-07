<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\User;
use App\Utils\Util;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserLocationAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_saved_locations_override_shared_role_access_without_changing_other_users(): void
    {
        [$business, $user, $first, $second] = $this->locationFixture();
        $role = Role::create(['name' => 'Cashier#'.$business->id, 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::findOrCreate('access_all_locations'));
        $user->assignRole($role);
        $other = User::factory()->create(['business_id' => $business->id]);
        $other->assignRole($role);
        $user->givePermissionTo(Permission::findOrCreate('location.'.$first));
        Permission::findOrCreate('location.'.$second);
        $user->givePermissionTo(Permission::findOrCreate('sell.create'));

        $this->assertSame('all', $user->permitted_locations());
        app(Util::class)->giveLocationPermissions($user, new Request([
            'location_permissions' => ['location.'.$second],
        ]));

        $this->assertSame([$second], $user->fresh()->permitted_locations());
        $this->assertSame('all', $other->fresh()->permitted_locations());
        $this->assertTrue($user->fresh()->hasDirectPermission('sell.create'));
        $this->actingAs($user->fresh());
        $this->assertSame([$second], BusinessLocation::forDropdown($business->id, false, false, false)->keys()->all());

        app(Util::class)->giveLocationPermissions($user, new Request());
        $this->assertSame([], $user->fresh()->permitted_locations());

        app(Util::class)->giveLocationPermissions($user, new Request([
            'access_all_locations' => 'access_all_locations',
        ]));
        $this->assertSame('all', $user->fresh()->permitted_locations());
        $this->assertFalse($user->fresh()->hasDirectPermission('location.'.$second));
    }

    public function test_admin_role_keeps_all_location_access(): void
    {
        [$business, $user, $first] = $this->locationFixture();
        $user->assignRole(Role::create(['name' => 'Admin#'.$business->id, 'guard_name' => 'web']));
        Permission::findOrCreate('location.'.$first);
        app(Util::class)->giveLocationPermissions($user, new Request([
            'location_permissions' => ['location.'.$first],
        ]));

        $this->assertSame('all', $user->fresh()->permitted_locations());
    }

    public function test_register_cannot_be_opened_in_an_unassigned_location(): void
    {
        [$business, $user, $first, $second] = $this->locationFixture();
        Permission::findOrCreate('location.'.$first);
        app(Util::class)->giveLocationPermissions($user, new Request([
            'location_permissions' => ['location.'.$first],
        ]));
        Route::middleware('web')->post('/test-location-register', [\App\Http\Controllers\CashRegisterController::class, 'store']);

        $this->actingAs($user)->withSession(['user.business_id' => $business->id, 'user.id' => $user->id])
            ->post('http://localhost/test-location-register', ['location_id' => $second])
            ->assertForbidden();
        $this->assertDatabaseCount('cash_registers', 0);
    }

    public function test_supervisor_designation_and_pin_are_authorized_and_hashed(): void
    {
        [$business, $admin] = $this->locationFixture();
        $role = Role::create(['name' => 'Cashier#'.$business->id, 'guard_name' => 'web']);
        $target = User::factory()->create(['business_id' => $business->id, 'allow_login' => 1]);
        $target->assignRole($role);
        foreach (['user.update', 'business_settings.access', 'user.password.reset'] as $permission) {
            $admin->givePermissionTo(Permission::findOrCreate($permission));
        }
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class)->makePartial();
        $module->shouldReceive('notAllowedInDemo')->andReturn(null);
        $module->shouldReceive('giveLocationPermissions')->andReturnNull();
        $module->shouldReceive('getModuleData')->andReturn([]);
        $module->shouldReceive('activityLog')->andReturnNull();
        $this->app->instance(\App\Utils\ModuleUtil::class, $module);
        \Illuminate\Support\Facades\Event::fake([\App\Events\UserCreatedOrModified::class]);
        Route::middleware('web')->put('/test-user-supervisor/{id}', [\App\Http\Controllers\ManageUserController::class, 'update']);
        $session = ['user.business_id' => $business->id, 'user.id' => $admin->id];
        $data = [
            'contact_number' => '0700000000', 'allow_login' => 1, 'role' => $role->id,
            'pos_supervisor_fields' => 1, 'is_pos_supervisor' => 1, 'pos_supervisor_pin' => '123456',
        ];
        $url = 'http://localhost/test-user-supervisor/'.$target->id;
        $this->actingAs($admin)->withSession($session)->put($url, $data)->assertSessionHas('status.success', 1);
        $target->refresh();
        $this->assertTrue($target->is_pos_supervisor);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('123456', $target->pos_supervisor_pin));
        $this->assertArrayNotHasKey('pos_supervisor_pin', $target->toArray());

        $data['pos_supervisor_pin'] = '123';
        $this->put($url, $data)->assertSessionHasErrors('pos_supervisor_pin');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('123456', $target->fresh()->pos_supervisor_pin));
        unset($data['is_pos_supervisor'], $data['pos_supervisor_pin']);
        $data['clear_pos_supervisor_pin'] = 1;
        $this->put($url, $data)->assertSessionHas('status.success', 1);
        $this->assertFalse($target->fresh()->is_pos_supervisor);
        $this->assertNull($target->fresh()->pos_supervisor_pin);

        $admin->revokePermissionTo('user.password.reset');
        $data['pos_supervisor_pin'] = '654321';
        unset($data['clear_pos_supervisor_pin']);
        $this->actingAs($admin->fresh())->withSession($session)->put($url, $data)->assertForbidden();
        $admin->revokePermissionTo('business_settings.access');
        $this->actingAs($admin->fresh())->withSession($session)->put($url, $data)->assertForbidden();
    }

    private function locationFixture(): array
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
}
