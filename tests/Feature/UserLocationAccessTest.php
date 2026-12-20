<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\CashRegister;
use App\CashRegisterTransaction;
use App\Transaction;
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

    public function test_pos_close_register_shows_each_cashiers_today_sales_and_keeps_full_closing_balance(): void
    {
        [$business, $cashier, $location] = $this->locationFixture();
        $other = User::factory()->create(['business_id' => $business->id]);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 12:00:00'));
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts), -1);
        $firstRegister = CashRegister::create([
            'business_id' => $business->id, 'user_id' => $cashier->id, 'location_id' => $location,
            'status' => 'open', 'created_at' => '2026-12-19 08:00:00',
        ]);
        $secondRegister = CashRegister::create([
            'business_id' => $business->id, 'user_id' => $other->id, 'location_id' => $location,
            'status' => 'open', 'created_at' => '2026-12-19 08:00:00',
        ]);
        foreach ([[$firstRegister, 'initial', 10, '2026-12-19 08:00:00'],
            [$firstRegister, 'sell', 50, '2026-12-19 09:00:00'],
            [$firstRegister, 'sell', 20, '2026-12-20 09:00:00'],
            [$secondRegister, 'sell', 80, '2026-12-20 09:00:00']] as [$register, $type, $amount, $time]) {
            CashRegisterTransaction::create([
                'cash_register_id' => $register->id, 'transaction_type' => $type, 'type' => 'credit',
                'pay_method' => 'cash', 'amount' => $amount, 'created_at' => $time,
            ]);
        }
        $unit = \App\Unit::create([
            'business_id' => $business->id, 'actual_name' => 'Each', 'short_name' => 'EA',
            'allow_decimal' => false, 'created_by' => $cashier->id,
        ]);
        foreach ([[$cashier, 50, '2026-12-19 09:00:00', 'OLD'],
            [$cashier, 20, '2026-12-20 09:00:00', 'FIRST'],
            [$other, 80, '2026-12-20 09:00:00', 'SECOND']] as [$user, $amount, $time, $sku]) {
            $transaction = Transaction::create([
                'business_id' => $business->id, 'location_id' => $location, 'created_by' => $user->id,
                'type' => 'sell', 'status' => 'final', 'payment_status' => 'paid', 'is_direct_sale' => 0,
                'transaction_date' => $time, 'created_at' => $time, 'final_total' => $amount,
            ]);
            $product = \App\Product::create([
                'business_id' => $business->id, 'unit_id' => $unit->id, 'name' => $sku, 'sku' => $sku,
                'type' => 'single', 'tax_type' => 'exclusive', 'barcode_type' => 'C128', 'created_by' => $cashier->id,
            ]);
            $productVariation = \App\ProductVariation::create(['product_id' => $product->id, 'name' => 'DUMMY', 'is_dummy' => true]);
            $variation = \App\Variation::create([
                'product_id' => $product->id, 'product_variation_id' => $productVariation->id, 'name' => 'DUMMY',
                'sub_sku' => $sku, 'default_purchase_price' => 1, 'dpp_inc_tax' => 1,
                'default_sell_price' => $amount, 'sell_price_inc_tax' => $amount,
            ]);
            DB::table('transaction_sell_lines')->insert([
                'transaction_id' => $transaction->id, 'product_id' => $product->id, 'variation_id' => $variation->id,
                'quantity' => 1, 'unit_price' => $amount, 'unit_price_inc_tax' => $amount, 'item_tax' => 0,
            ]);
        }
        $cashier->givePermissionTo(Permission::findOrCreate('close_cash_register'));
        $other->givePermissionTo(Permission::findOrCreate('close_cash_register'));
        Route::middleware('web')->get('/test-close-register', [\App\Http\Controllers\CashRegisterController::class, 'getCloseRegister']);
        Route::middleware('web')->get('/test-close-register/{id}', [\App\Http\Controllers\CashRegisterController::class, 'getCloseRegister']);
        Route::middleware('web')->post('/cash-register/close-register', [\App\Http\Controllers\CashRegisterController::class, 'postCloseRegister']);
        $session = [
            'user.business_id' => $business->id, 'business.quantity_precision' => 2,
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ];

        foreach ([[$cashier, 20, 70, 10, 'FIRST'], [$other, 80, 80, 0, 'SECOND']] as [$user, $today, $full, $opening, $sku]) {
            $response = $this->actingAs($user)->withSession($session)
                ->get('http://localhost/test-close-register', ['X-Requested-With' => 'XMLHttpRequest']);
            $response->assertOk()->assertViewHas('today_only', true)
                ->assertViewHas('report_start_time', '2026-12-20 00:00:00')
                ->assertViewHas('register_details', fn ($value) => (float) $value->total_sale === (float) $today
                    && (float) $value->cash_in_hand === (float) $opening)
                ->assertViewHas('full_register_details', fn ($value) => (float) $value->total_sale === (float) $full)
                ->assertViewHas('details', fn ($value) => (float) $value['transaction_details']->total_sales === (float) $today
                    && $value['product_details']->count() === 1 && $value['product_details'][0]->sku === $sku);
        }
        $this->actingAs($cashier)->withSession($session)
            ->get('http://localhost/test-close-register/'.$firstRegister->id, ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertViewHas('today_only', false)
            ->assertViewHas('register_details', fn ($value) => (float) $value->total_sale === 70.0)
            ->assertViewHas('details', fn ($value) => (float) $value['transaction_details']->total_sales === 70.0);
    }

    public function test_scheduled_auto_close_only_closes_registers_with_sales_at_configured_time(): void
    {
        [$business, $cashier, $location] = $this->locationFixture();
        $creditCashier = User::factory()->create(['business_id' => $business->id]);
        $emptyCashier = User::factory()->create(['business_id' => $business->id]);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 23:58:00'));
        \App\AdminSetting::firstOrFail()->update(['auto_close_register' => true, 'auto_close_register_time' => '23:59']);
        $registers = collect([$cashier, $creditCashier, $emptyCashier])->map(fn ($user) => CashRegister::create([
            'business_id' => $business->id, 'user_id' => $user->id, 'location_id' => $location,
            'status' => 'open', 'created_at' => '2026-12-20 08:00:00',
        ]));
        CashRegisterTransaction::create([
            'cash_register_id' => $registers[0]->id, 'transaction_type' => 'sell', 'type' => 'credit',
            'pay_method' => 'cash', 'amount' => 10,
        ]);
        // SQLite retains the original enum constraint; production uses a string column.
        DB::statement('PRAGMA ignore_check_constraints = ON');
        foreach ([['initial', 40], ['refund', 2], ['expense', 3]] as [$type, $amount]) {
            CashRegisterTransaction::create([
                'cash_register_id' => $registers[0]->id, 'transaction_type' => $type, 'type' => 'credit',
                'pay_method' => 'cash', 'amount' => $amount,
            ]);
        }
        DB::statement('PRAGMA ignore_check_constraints = OFF');
        CashRegisterTransaction::create([
            'cash_register_id' => $registers[1]->id, 'transaction_type' => 'initial', 'type' => 'credit',
            'pay_method' => 'cash', 'amount' => 12,
        ]);
        Transaction::create([
            'business_id' => $business->id, 'location_id' => $location, 'created_by' => $creditCashier->id,
            'type' => 'sell', 'status' => 'final', 'payment_status' => 'due', 'is_direct_sale' => 0,
            'transaction_date' => now(), 'final_total' => 20,
        ]);
        $this->artisan('pos:autoCloseRegister', ['--scheduled' => true])->assertSuccessful();
        $this->assertSame('open', $registers[0]->fresh()->status);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 23:59:00'));
        \App\AdminSetting::firstOrFail()->update(['auto_close_register' => false]);
        $this->artisan('pos:autoCloseRegister', ['--scheduled' => true])->assertSuccessful();
        $this->assertSame('open', $registers[0]->fresh()->status);
        \App\AdminSetting::firstOrFail()->update(['auto_close_register' => true]);
        $this->artisan('pos:autoCloseRegister', ['--scheduled' => true])->assertSuccessful();
        $this->assertSame('close', $registers[0]->fresh()->status);
        $this->assertSame('close', $registers[1]->fresh()->status);
        $this->assertSame('open', $registers[2]->fresh()->status);
        $this->assertNotNull($registers[1]->fresh()->closed_at);
        $this->assertEquals(45, $registers[0]->fresh()->closing_amount);
        $this->assertEquals(12, $registers[1]->fresh()->closing_amount);
        $this->assertStringContainsString('estimate, not a physical count', $registers[0]->fresh()->closing_note);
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
