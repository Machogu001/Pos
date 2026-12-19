<?php

namespace Tests\Feature;

use App\AdminSetting;
use App\BusinessCentralMapping;
use App\Exceptions\BusinessCentralSaleReconciliationRequired;
use App\Services\BusinessCentralSaleSubmission;
use App\Services\BusinessCentralSyncService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use ReflectionMethod;
use Tests\TestCase;

class BusinessCentralDuplicateGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        URL::forceRootUrl('http://localhost');
        $this->artisan('migrate:fresh');
        Event::fake([\App\Events\SellCreatedOrModified::class]);
        Http::preventStrayRequests();
    }

    private function saleFactory(): \Closure
    {
        $fixtures = new BusinessCentralSalespersonSyncTest();
        $business = (new ReflectionMethod($fixtures, 'configureIntegration'))->invoke($fixtures);
        AdminSetting::first()->update([
            'business_central_sales_codeunit_url' => 'https://bc.test/BC240/WS/Company/Codeunit/BreMacPOSSalesIntegration',
        ]);

        return (new ReflectionMethod($fixtures, 'createSaleFixture'))->invoke($fixtures, $business);
    }

    public function test_recovery_setting_migration_preserves_existing_environment_choice(): void
    {
        ($this->saleFactory())('GUARD-MIGRATION');
        $migration = require database_path('migrations/2026_12_10_000005_add_business_central_held_sale_recovery_setting.php');
        $migration->down();
        config(['services.business_central_recover_held_sales' => true]);
        $migration->up();

        $this->assertTrue(AdminSetting::first()->business_central_recover_held_sales);
    }

    public function test_lost_response_holds_sale_and_blocks_automatic_retry(): void
    {
        $sale = ($this->saleFactory())('GUARD-TIMEOUT');
        config(['services.business_central_recover_held_sales' => true]);
        $attempts = 0;
        Http::fake([
            '*' => function () use (&$attempts) {
                $attempts++;
                throw new ConnectionException('Simulated lost response');
            },
        ]);

        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('A lost response must require reconciliation.');
        } catch (BusinessCentralSaleReconciliationRequired $error) {
            $this->assertStringContainsString('reconciliation', $error->getMessage());
        }
        $mapping = BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->firstOrFail();
        $this->assertSame('held', $mapping->status);

        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('A held sale must not be posted again.');
        } catch (BusinessCentralSaleReconciliationRequired $error) {
            $this->assertStringContainsString('reconciliation', $error->getMessage());
        }
        $this->assertSame(1, $attempts);
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame(1, $attempts);
    }

    public function test_guarded_sale_uses_v7_and_a_completed_sale_does_not_post_again(): void
    {
        $sale = ($this->saleFactory())('GUARD-SUCCESS');
        Http::fake([
            '*' => Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<PostSaleV7_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"id":"posted-id","number":"BC-TEST"}</return_value>'
                .'</PostSaleV7_Result></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_ends_with($request->header('SOAPAction')[0], ':PostSaleV7')
            && str_contains($request->body(), 'postingKey'));
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'synced', 'bc_number' => 'BC-TEST',
        ]);
    }

    public function test_guarded_priced_sale_sends_selected_unit_bonus_once(): void
    {
        $sale = ($this->saleFactory())('GUARD-BC-BONUS');
        $line = $sale->sell_lines()->with('product')->firstOrFail();
        $unit = \App\Unit::create([
            'business_id' => $sale->business_id, 'actual_name' => 'Wholesale', 'short_name' => 'WHL',
            'allow_decimal' => true, 'created_by' => $sale->created_by,
        ]);
        \App\ProductUnitConversion::create([
            'business_id' => $sale->business_id, 'product_id' => $line->product_id,
            'unit_id' => $unit->id, 'qty_per_base' => 100,
        ]);
        $line->update([
            'sub_unit_id' => $unit->id, 'quantity' => 200, 'bonus_quantity' => 100,
            'bc_unit_multiplier' => 100, 'bc_bonus_quantity' => 100,
        ]);
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<PostSaleV8_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
            .'<return_value>{"success":true,"id":"posted-id","number":"BC-TEST"}</return_value>'
            .'</PostSaleV8_Result></soap:Body></soap:Envelope>',
            200, ['Content-Type' => 'text/xml']
        )]);

        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $xml = new \DOMDocument();
            $xml->loadXML($request->body());
            $payload = json_decode($xml->getElementsByTagName('saleJson')->item(0)->textContent, true, 512, JSON_THROW_ON_ERROR);

            return str_ends_with($request->header('SOAPAction')[0], ':PostSaleV8')
                && $payload['lines'][0]['quantity'] === 2
                && $payload['lines'][0]['bonusQuantity'] === 1
                && $payload['lines'][0]['expectedQtyPerUnit'] === 100
                && $payload['lines'][0]['expectedBaseQuantity'] === 300;
        });
    }

    public function test_held_sale_recovers_only_after_bc_verifies_the_original_payload(): void
    {
        $sale = ($this->saleFactory())('GUARD-RECOVER');
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_payment_methods' => ['cash' => 'CASH'],
        ]);
        $payment = $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 15,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        AdminSetting::first()->update(['business_central_recover_held_sales' => true]);
        $original = null;
        $operations = [];
        Http::fake(['*' => function ($request) use (&$original, &$operations) {
            $action = $request->header('SOAPAction')[0];
            $operation = substr($action, strrpos($action, ':') + 1);
            $operations[] = $operation;
            if ($operation === 'PostSaleV7' || $operation === 'VerifyPostedSale') {
                $xml = new \DOMDocument();
                $xml->loadXML($request->body());
                $payload = $xml->getElementsByTagName('saleJson')->item(0)->textContent;
                if ($operation === 'PostSaleV7') {
                    $original = $payload;
                    throw new ConnectionException('Simulated lost response');
                }
                $this->assertSame($original, $payload);
            }
            $json = $operation === 'VerifyPostedSale'
                ? '{"success":true,"id":"posted-id","number":"BC-TEST"}'
                : '{"success":true}';

            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<'.$operation.'_Result><return_value>'.$json.'</return_value></'.$operation.'_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('The lost response must hold the sale.');
        } catch (BusinessCentralSaleReconciliationRequired $error) {
            $this->assertStringContainsString('reconciliation', $error->getMessage());
        }
        $mapping = BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $sale->id)->firstOrFail();
        $this->assertNotNull($mapping->payment_plan);
        $payment->update(['amount' => 14]);
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame(['PostSaleV7'], $operations);
        $this->assertSame('held', $mapping->fresh()->status);
        $this->assertStringContainsString('Simulated lost response', $mapping->fresh()->last_error);
        $this->assertStringContainsString('POS payments changed', $mapping->fresh()->last_error);
        $payment->update(['amount' => 15]);
        $this->assertSame(1, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame(['PostSaleV7', 'VerifyPostedSale', 'ApplyPosPayment'], $operations);
        $this->assertSame('synced', $mapping->fresh()->status);
        $this->assertSame('BC-TEST', $mapping->fresh()->bc_number);
        $this->assertNull($mapping->fresh()->payment_plan);
    }

    public function test_unverified_or_changed_held_sales_remain_held_without_posting(): void
    {
        $sale = ($this->saleFactory())('GUARD-UNVERIFIED');
        $attempts = [];
        AdminSetting::first()->update(['business_central_recover_held_sales' => true]);
        Http::fake(['*' => function ($request) use (&$attempts) {
            $action = $request->header('SOAPAction')[0];
            $attempts[] = substr($action, strrpos($action, ':') + 1);
            if (count($attempts) === 1) {
                throw new ConnectionException('Simulated lost response');
            }

            return Http::response('Verification unavailable or sale does not match', 500);
        }]);
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
        } catch (BusinessCentralSaleReconciliationRequired $error) {
            $this->assertStringContainsString('reconciliation', $error->getMessage());
        }
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame(['PostSaleV7', 'VerifyPostedSale'], $attempts);
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'held',
        ]);
    }

    public function test_successful_sale_accepts_later_payments_without_posting_another_invoice(): void
    {
        $sale = ($this->saleFactory())('GUARD-LATER-PAYMENT');
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_payment_methods' => ['cash' => 'CASH'],
        ]);
        $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 5,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        $operations = [];
        Http::fake(['*' => function ($request) use (&$operations) {
            $action = $request->header('SOAPAction')[0];
            $operation = substr($action, strrpos($action, ':') + 1);
            $operations[] = $operation;
            $json = $operation === 'PostSaleV7'
                ? '{"success":true,"id":"posted-id","number":"BC-TEST"}' : '{"success":true}';

            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<'.$operation.'_Result><return_value>'.$json.'</return_value></'.$operation.'_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 10,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale->fresh()));
        $this->assertSame(['PostSaleV7', 'ApplyPosPayment', 'ApplyPosPayment', 'ApplyPosPayment'], $operations);
    }

    public function test_branch_payment_plan_survives_changes_and_preserves_old_codes_when_payments_are_added(): void
    {
        $sale = ($this->saleFactory())('BRANCH-PAYMENT-RETRY');
        $branch = \App\BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)->firstOrFail();
        $branch->update(['payment_methods' => ['cash' => 'TILL1']]);
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_payment_methods' => ['cash' => 'GLOBAL'],
            'business_central_branch_payments_enabled' => true,
            'business_central_branch_payments_activated_at' => now()->subMinute(),
            'business_central_branch_payment_missing' => 'block',
        ]);
        $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 5,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        $payments = [];
        Http::fake(['*' => function ($request) use (&$payments) {
            $operation = substr(strrchr($request->header('SOAPAction')[0], ':'), 1);
            if ($operation === 'ApplyPosPayment') {
                $xml = simplexml_load_string($request->body());
                $payments[] = json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true);
            }
            $json = $operation === 'PostSaleV7'
                ? '{"success":true,"id":"posted-id","number":"BC-TEST"}' : '{"success":true}';
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<'.$operation.'_Result><return_value>'.$json.'</return_value></'.$operation.'_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale));
        $branch->update(['payment_methods' => ['cash' => 'TILL2']]);
        $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 10,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale->fresh()));
        $this->assertSame(['TILL1', 'TILL1', 'TILL2'], array_column($payments, 'paymentMethodCode'));
        AdminSetting::first()->update(['business_central_branch_payments_enabled' => false]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale->fresh()));
        $this->assertSame(['TILL1', 'TILL2'], array_column(array_slice($payments, -2), 'paymentMethodCode'));
        $sale->payment_lines()->orderBy('id')->firstOrFail()->update(['amount' => 4]);
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale->fresh());
            $this->fail('Changing an existing payment must require reconciliation.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('payments changed', $error->getMessage());
        }
        $this->assertCount(5, $payments);
    }

    public function test_branch_payment_fallback_and_mpesa_cash_change_use_the_correct_codes(): void
    {
        $sale = ($this->saleFactory())('BRANCH-MPESA-CHANGE');
        $branch = \App\BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)->firstOrFail();
        $branch->update(['payment_methods' => ['cash' => 'CASH1', 'mpesa' => 'MPESA1']]);
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_mpesa_payment_method' => 'GLOBALM',
            'business_central_payment_methods' => ['cash' => 'GLOBALC'],
            'business_central_change_methods' => ['mpesa' => ['enabled' => true]],
            'business_central_branch_payments_enabled' => true,
            'business_central_branch_payment_missing' => 'global',
        ]);
        DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            $sale->payment_lines()->create(['business_id' => $sale->business_id, 'method' => 'mpesa', 'amount' => 20, 'paid_on' => now(), 'created_by' => $sale->created_by]);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
        $sale->payment_lines()->create(['business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 5, 'is_return' => true, 'paid_on' => now(), 'created_by' => $sale->created_by]);
        \App\MpesaPayment::create([
            'business_id' => $sale->business_id, 'phone_number' => '254712345678', 'amount' => 20,
            'payment_type' => 'sell', 'transaction_status' => 'paid', 'mpesa_receipt_number' => 'BRANCHREC1',
            'account_reference' => $sale->invoice_no, 'consumed_by_transaction_id' => $sale->id,
        ]);
        $payloads = new ReflectionMethod(BusinessCentralSyncService::class, 'posPaymentPayloads');
        $payment = $payloads->invoke(app(BusinessCentralSyncService::class), $sale)[0];
        $this->assertSame('MPESA1', $payment['paymentMethodCode']);
        $this->assertSame('CASH1', $payment['changePaymentMethodCode']);
        $branch->update(['payment_methods' => ['mpesa' => 'MPESA1']]);
        $payment = $payloads->invoke(app(BusinessCentralSyncService::class), $sale)[0];
        $this->assertSame('GLOBALC', $payment['changePaymentMethodCode']);
        AdminSetting::first()->update(['business_central_branch_payment_missing' => 'block']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cash Payment Method Code');
        $payloads->invoke(app(BusinessCentralSyncService::class), $sale);
    }

    public function test_payment_codes_follow_the_sale_branch_not_the_service_instance(): void
    {
        $makeSale = $this->saleFactory();
        $first = $makeSale('BRANCH-ONE');
        $second = $makeSale('BRANCH-TWO');
        $original = \App\BusinessLocation::findOrFail($first->location_id);
        $other = $original->replicate();
        $other->name = 'Second Branch';
        $other->save();
        $second->update(['location_id' => $other->id]);
        $firstBranch = \App\BusinessCentralLocationMapping::where('pos_location_id', $first->location_id)->firstOrFail();
        $firstBranch->update(['payment_methods' => ['cash' => 'TILL1']]);
        \App\BusinessCentralLocationMapping::create([
            'business_id' => $second->business_id, 'pos_location_id' => $other->id, 'bc_location_code' => 'STORE',
            'enabled' => true, 'payment_methods' => ['cash' => 'TILL2'],
        ]);
        foreach ([$first, $second] as $sale) {
            $sale->payment_lines()->create([
                'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 15,
                'paid_on' => now(), 'created_by' => $sale->created_by,
            ]);
        }
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_branch_payments_enabled' => true,
            'business_central_branch_payment_missing' => 'block',
        ]);
        $service = app(BusinessCentralSyncService::class);
        $payloads = new ReflectionMethod(BusinessCentralSyncService::class, 'posPaymentPayloads');
        $this->assertSame('TILL1', $payloads->invoke($service, $first)[0]['paymentMethodCode']);
        $this->assertSame('TILL2', $payloads->invoke($service, $second)[0]['paymentMethodCode']);
    }

    public function test_legacy_payment_review_requires_admin_and_keeps_original_codes(): void
    {
        $sale = ($this->saleFactory())('BRANCH-LEGACY-REVIEW');
        $owner = \App\User::findOrFail($sale->created_by);
        $sale->update(['created_at' => now()->subDay()]);
        $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 15,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        \App\BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)
            ->firstOrFail()->update(['payment_methods' => ['cash' => 'NEWCASH']]);
        $oldService = app(BusinessCentralSyncService::class);
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_branch_payments_enabled' => true,
            'business_central_branch_payments_activated_at' => now(),
            'business_central_branch_payment_missing' => 'block',
        ]);
        $mapping = BusinessCentralMapping::create([
            'business_id' => $sale->business_id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'status' => 'failed', 'bc_id' => 'posted-id', 'bc_number' => 'BC-OLD', 'last_synced_at' => now(),
        ]);
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><ApplyPosPayment_Result><return_value>{"success":true}</return_value></ApplyPosPayment_Result></soap:Body></soap:Envelope>',
            200, ['Content-Type' => 'text/xml']
        )]);
        try {
            $oldService->syncSale($sale);
            $this->fail('A legacy payment without a plan must be held.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('administrator review', $error->getMessage());
        }
        $this->assertTrue($mapping->fresh()->payment_review_required);
        Http::assertNothingSent();
        AdminSetting::first()->update(['business_central_branch_payments_enabled' => false]);
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $signature = app(BusinessCentralSyncService::class)->paymentPlanSignature($sale);
        $input = ['transaction_id' => $sale->id, 'signature' => $signature, 'methods' => ['cash' => 'OLDCASH'],
            'reason' => 'Checked the BC invoice and payment entries', 'confirmed' => 1];
        $this->actingAs($owner)->post(route('admin.settings.business-central.payment-plan'), $input)->assertRedirect();
        $this->assertNull($mapping->fresh()->payment_plan);
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $this->actingAs($owner)->post(route('admin.settings.business-central.payment-plan'), array_diff_key($input, ['confirmed' => 1]))
            ->assertSessionHasErrors('confirmed');
        $this->actingAs($owner)->post(route('admin.settings.business-central.payment-plan'), array_merge($input, ['signature' => str_repeat('0', 64)]))
            ->assertSessionHasErrors('resolution');
        $this->actingAs($owner)->post(route('admin.settings.business-central.payment-plan'), $input)
            ->assertRedirect(route('admin.settings.business-central.sale-review'));
        $this->assertFalse($mapping->fresh()->payment_review_required);
        $this->assertSame('OLDCASH', $mapping->fresh()->payment_plan['payments'][0]['paymentMethodCode']);
        $this->assertDatabaseHas('bc_payment_plan_approvals', ['mapping_id' => $mapping->id, 'admin_id' => $owner->id, 'signature' => $signature]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale->fresh()));
        Http::assertSent(fn ($request) => str_contains($request->body(), 'OLDCASH') && ! str_contains($request->body(), 'NEWCASH'));
    }

    public function test_enabling_branch_payments_marks_unsnapshotted_sales_and_rejects_stale_settings(): void
    {
        $makeSale = $this->saleFactory();
        $sale = $makeSale('BRANCH-SETTINGS-PENDING');
        $held = $makeSale('BRANCH-SETTINGS-HELD');
        foreach ([$sale, $held] as $entry) {
            $entry->update(['created_at' => now()->subDay()]);
            $entry->payment_lines()->create([
                'business_id' => $entry->business_id, 'method' => 'cash', 'amount' => 15,
                'paid_on' => now(), 'created_by' => $entry->created_by,
            ]);
            BusinessCentralMapping::create([
                'business_id' => $entry->business_id, 'entity_type' => 'sale', 'local_id' => $entry->id,
                'status' => $entry->id === $held->id ? 'held' : 'failed',
            ]);
        }
        \Illuminate\Support\Facades\Gate::define('admin', fn () => true);
        Route::middleware('web')->post('/test-branch-payment-settings', [\App\Http\Controllers\AdminController::class, 'updateSettings']);
        $settings = AdminSetting::first();
        $revision = (new ReflectionMethod(\App\Http\Controllers\AdminController::class, 'branchPaymentRevision'))
            ->invoke(app(\App\Http\Controllers\AdminController::class), $settings);
        $input = [
            'monthly_price' => 0, 'quarterly_price' => 0, 'yearly_price' => 0, 'grace_period_days' => 0, 'recent_limit' => 1,
            'business_central_enabled' => 1, 'business_central_business_id' => $sale->business_id,
            'business_central_api_url' => $settings->business_central_api_url,
            'business_central_inventory_url' => 'https://bc.test/inventory',
            'business_central_sales_codeunit_url' => $settings->business_central_sales_codeunit_url,
            'business_central_company_id' => $settings->business_central_company_id,
            'business_central_auth_type' => $settings->business_central_auth_type,
            'business_central_username' => $settings->business_central_username,
            'business_central_location_mappings' => [$sale->location_id => ['enabled' => 1, 'bc_location_code' => 'HQ']],
            'business_central_branch_payments_enabled' => 1,
            'business_central_branch_payment_missing' => 'block',
            'business_central_branch_payment_revision' => $revision,
            'business_central_show_optional_payment_codes' => 1,
            'business_central_payment_methods' => ['other' => 'GLOBAL', 'custom_pay_1' => 'CUSTOM1'],
            'business_central_branch_payment_methods' => [$sale->location_id => ['cash' => 'TILL1', 'other' => 'BRANCH']],
        ];
        $owner = \App\User::findOrFail($sale->created_by);
        $this->actingAs($owner)->postJson('/test-branch-payment-settings', $input)->assertOk()->assertJson(['success' => true]);
        $this->assertTrue(AdminSetting::first()->business_central_branch_payments_enabled);
        $this->assertTrue(AdminSetting::first()->business_central_show_optional_payment_codes);
        $this->assertSame('TILL1', \App\BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)->firstOrFail()->payment_methods['cash']);
        foreach ([$sale, $held] as $entry) {
            $this->assertTrue(BusinessCentralMapping::where('entity_type', 'sale')->where('local_id', $entry->id)->firstOrFail()->payment_review_required);
        }
        $input['business_central_branch_payment_methods'][$sale->location_id]['cash'] = 'STALE';
        $this->actingAs($owner)->postJson('/test-branch-payment-settings', $input)
            ->assertUnprocessable()->assertJsonValidationErrors('business_central_branch_payment_methods');
        $this->assertSame('TILL1', \App\BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)->firstOrFail()->payment_methods['cash']);
        $input['business_central_branch_payment_revision'] = (new ReflectionMethod(\App\Http\Controllers\AdminController::class, 'branchPaymentRevision'))
            ->invoke(app(\App\Http\Controllers\AdminController::class), AdminSetting::first());
        $input['business_central_branch_payment_methods'][$sale->location_id]['cash'] = 'TILL1';
        $input['business_central_show_optional_payment_codes'] = 0;
        $this->actingAs($owner)->postJson('/test-branch-payment-settings', $input)->assertOk();
        $this->assertFalse(AdminSetting::first()->business_central_show_optional_payment_codes);
        $this->assertSame('GLOBAL', AdminSetting::first()->business_central_payment_methods['other']);
        $this->assertSame('CUSTOM1', AdminSetting::first()->business_central_payment_methods['custom_pay_1']);
        $this->assertSame('BRANCH', \App\BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)->firstOrFail()->payment_methods['other']);
    }

    public function test_approving_a_held_legacy_payment_does_not_release_the_sale_guard(): void
    {
        $makeSale = $this->saleFactory();
        $sale = $makeSale('BRANCH-LEGACY-HELD');
        $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 15,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        AdminSetting::first()->update([
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_branch_payments_enabled' => true,
            'business_central_branch_payments_activated_at' => now(),
            'business_central_recover_held_sales' => false,
        ]);
        $mapping = BusinessCentralMapping::create([
            'business_id' => $sale->business_id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'status' => 'held', 'payment_review_required' => true,
        ]);
        $owner = \App\User::findOrFail($sale->created_by);
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $signature = app(BusinessCentralSyncService::class)->paymentPlanSignature($sale);
        $this->actingAs($owner)->post(route('admin.settings.business-central.payment-plan'), [
            'transaction_id' => $sale->id, 'signature' => $signature, 'methods' => ['cash' => 'OLDCASH'],
            'reason' => 'Checked the BC invoice and payment entries', 'confirmed' => 1,
        ])->assertRedirect(route('admin.settings.business-central.sale-review'));
        $this->assertSame('held', $mapping->fresh()->status);
        $unconfirmed = $makeSale('BRANCH-LEGACY-UNKNOWN');
        $unconfirmed->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 15,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        $unknownMapping = BusinessCentralMapping::create([
            'business_id' => $sale->business_id, 'entity_type' => 'sale', 'local_id' => $unconfirmed->id,
            'status' => 'failed', 'payment_review_required' => true,
        ]);
        $this->actingAs($owner)->post(route('admin.settings.business-central.payment-plan'), [
            'transaction_id' => $unconfirmed->id,
            'signature' => app(BusinessCentralSyncService::class)->paymentPlanSignature($unconfirmed),
            'methods' => ['cash' => 'OLDCASH'], 'reason' => 'Checked the BC invoice and payment entries', 'confirmed' => 1,
        ])->assertRedirect(route('admin.settings.business-central.sale-review'));
        $this->assertSame('held', $unknownMapping->fresh()->status);
        Http::fake();
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        Http::assertNothingSent();
    }

    public function test_payment_modal_shows_only_mapped_branches_with_saved_codes(): void
    {
        $sale = ($this->saleFactory())('BRANCH-MODAL');
        $mapping = \App\BusinessCentralLocationMapping::where('pos_location_id', $sale->location_id)->firstOrFail();
        $mapping->update(['payment_methods' => ['cash' => 'TILL1', 'mpesa' => 'MOBILE1', 'other' => 'BRANCH']]);
        AdminSetting::first()->update(['business_central_payment_methods' => ['other' => 'GLOBAL']]);
        $branch = \App\BusinessLocation::findOrFail($sale->location_id);
        $unmapped = $branch->replicate();
        $unmapped->id = 9999;
        $unmapped->name = 'Unmapped Branch';
        $template = file_get_contents(resource_path('views/admin/dashboard.blade.php'));
        $start = strpos($template, '    <div class="modal fade" id="bcPaymentSettingsModal"');
        $end = strpos($template, '    <!-- Subscription Enforcement Modal -->', $start);
        $settings = AdminSetting::first();
        $this->assertFalse($settings->business_central_show_optional_payment_codes);
        $data = [
            'settings' => $settings,
            'schedulerLocations' => collect([$branch, $unmapped]),
            'businessCentralLocationMappings' => collect([$mapping])->keyBy('pos_location_id'),
            'businessCentralPaymentTypes' => (new \App\Utils\Util())->payment_types(null, false, $sale->business_id),
            'branchPaymentRevision' => str_repeat('a', 64),
        ];
        $render = fn () => \Illuminate\Support\Facades\Blade::render(substr($template, $start, $end - $start), $data, true);
        $html = $render();
        $this->assertStringContainsString('Main Branch (HQ)', $html);
        $this->assertStringNotContainsString('Unmapped Branch', $html);
        $this->assertStringContainsString('business_central_branch_payment_methods['.$sale->location_id.'][cash]', $html);
        $this->assertStringContainsString('value="TILL1"', $html);
        $this->assertStringContainsString('value="MOBILE1"', $html);
        foreach (array_merge(['other'], array_map(fn ($i) => 'custom_pay_'.$i, range(1, 7))) as $mode) {
            $this->assertSame(2, substr_count($html, 'data-bc-payment-mode="'.$mode.'" hidden'));
        }
        $this->assertStringContainsString('value="GLOBAL"', $html);
        $this->assertStringContainsString('value="BRANCH"', $html);
        $settings->update(['business_central_show_optional_payment_codes' => true]);
        $html = $render();
        foreach (array_merge(['other'], array_map(fn ($i) => 'custom_pay_'.$i, range(1, 7))) as $mode) {
            $this->assertStringNotContainsString('data-bc-payment-mode="'.$mode.'" hidden', $html);
        }
    }

    public function test_legacy_held_sale_with_unrecorded_payment_plan_is_not_replayed(): void
    {
        $sale = ($this->saleFactory())('GUARD-LEGACY-PAYMENT');
        $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 15,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        BusinessCentralMapping::create([
            'business_id' => $sale->business_id, 'entity_type' => 'sale',
            'local_id' => $sale->id, 'status' => 'held',
        ]);
        AdminSetting::first()->update(['business_central_recover_held_sales' => true]);
        Http::fake();
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'held',
        ]);
        Http::assertNothingSent();
    }

    /** @dataProvider posBalanceSyncModes */
    public function test_legacy_settled_invoice_reconciles_without_reposting_and_preserves_payment_history(bool $syncBalance): void
    {
        $sale = ($this->saleFactory())('GUARD-LEGACY-SETTLED');
        AdminSetting::first()->update([
            'business_central_recover_held_sales' => true,
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_pos_balance_sync_enabled' => $syncBalance,
            'business_central_payment_methods' => ['cash' => 'CASH'],
        ]);
        $payment = $sale->payment_lines()->create([
            'business_id' => $sale->business_id, 'method' => 'cash', 'amount' => 15,
            'paid_on' => now(), 'created_by' => $sale->created_by,
        ]);
        $mapping = BusinessCentralMapping::create([
            'business_id' => $sale->business_id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'status' => 'held', 'bc_id' => '{ABCDEF01-1234-1234-1234-123456789012}',
            'bc_number' => 'BC-SETTLED', 'last_synced_at' => now(),
        ]);
        $invoice = [
            'id' => 'abcdef01-1234-1234-1234-123456789012', 'number' => 'BC-SETTLED',
            'externalDocumentNumber' => $sale->invoice_no, 'customerNumber' => 'CUS003018',
            'status' => 'Paid', 'totalAmountIncludingTax' => 15,
        ];
        $ledger = [
            'customerNumber' => 'CUS003018', 'documentNumber' => 'BC-SETTLED',
            'amount' => 15, 'remainingAmount' => 0, 'open' => false,
        ];
        $changeDuringCheck = false;
        $invoiceCount = 1;
        $ledgerCount = 1;
        $offline = false;
        Http::fake(function ($request) use (&$invoice, &$ledger, &$changeDuringCheck, &$invoiceCount, &$ledgerCount, &$offline, $payment) {
            if ($request->method() !== 'GET') {
                $this->fail('Settlement reconciliation must not post to BC.');
            }
            if ($offline) {
                throw new ConnectionException('Business Central unavailable');
            }
            if (str_contains($request->url(), '/salesInvoices?')) {
                return Http::response(['value' => array_fill(0, $invoiceCount, $invoice)]);
            }
            if (str_contains($request->url(), '/posCustomerInvoiceLedgers?')) {
                if ($changeDuringCheck) {
                    $payment->update(['amount' => 14]);
                }
                return Http::response(['value' => array_fill(0, $ledgerCount, $ledger)]);
            }
            $this->fail('Unexpected BC request: '.$request->url());
        });
        foreach ([
            ['field' => 'id', 'value' => 'different'],
            ['field' => 'externalDocumentNumber', 'value' => 'OTHER-SALE'],
            ['field' => 'customerNumber', 'value' => 'OTHER-CUSTOMER'],
            ['field' => 'totalAmountIncludingTax', 'value' => 16],
            ['field' => 'totalAmountIncludingTax', 'value' => 15.004],
            ['field' => 'status', 'value' => 'Open'],
        ] as $mismatch) {
            $field = $mismatch['field'];
            $original = $invoice[$field];
            $invoice[$field] = $mismatch['value'];
            $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
            $this->assertSame('held', $mapping->fresh()->status);
            $invoice[$field] = $original;
        }
        foreach ([0, 2] as $count) {
            $invoiceCount = $count;
            $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
            $this->assertSame('held', $mapping->fresh()->status);
            $invoiceCount = 1;
            $ledgerCount = $count;
            $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
            $this->assertSame('held', $mapping->fresh()->status);
            $ledgerCount = 1;
        }
        $offline = true;
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame('held', $mapping->fresh()->status);
        $offline = false;
        $ledger['open'] = true;
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame('held', $mapping->fresh()->status);
        $ledger['open'] = false;
        $ledger['remainingAmount'] = 1;
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame('held', $mapping->fresh()->status);
        $ledger['remainingAmount'] = 0;
        $changeDuringCheck = true;
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame('held', $mapping->fresh()->status);
        $changeDuringCheck = false;
        $payment->update(['amount' => 15]);
        $this->assertSame(1, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame('synced', $mapping->fresh()->status);
        $this->assertTrue($mapping->fresh()->payment_plan['bc_settled']);
        $this->assertSame('paid', $sale->fresh()->payment_status);
        if ($syncBalance) {
            $this->assertSame(0.0, (float) $sale->fresh()->bc_invoice_remaining_amount);
            $this->assertNotNull($sale->fresh()->bc_invoice_payment_synced_at);
        } else {
            $this->assertNull($sale->fresh()->bc_invoice_payment_synced_at);
        }
        $requests = count(Http::recorded());
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale->fresh()));
        $this->assertSame($requests, count(Http::recorded()));
        $this->assertTrue($mapping->fresh()->payment_plan['bc_settled']);
        $payment->update(['amount' => 14]);
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale->fresh());
            $this->fail('Changed reconciled payments must require manual review.');
        } catch (BusinessCentralSaleReconciliationRequired $error) {
            $this->assertSame('held', $mapping->fresh()->status);
        }
        $payment->update(['amount' => 15]);
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame('held', $mapping->fresh()->status);
        $this->assertTrue($mapping->fresh()->payment_plan['bc_settled']);
        $this->assertSame($requests, count(Http::recorded()));
    }

    public static function posBalanceSyncModes(): array
    {
        return ['BC balance sync enabled' => [true], 'BC balance sync disabled' => [false]];
    }

    public function test_strict_rollback_keeps_the_submission_on_hold(): void
    {
        $makeSale = $this->saleFactory();
        $businessId = (int) AdminSetting::first()->business_central_business_id;
        $userId = (int) \App\Business::findOrFail($businessId)->owner_id;
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('a', 32), $businessId, $userId);
        $submission = BusinessCentralSaleSubmission::acquire($key, $businessId, $userId);
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('Simulated lost response');
        }]);

        DB::beginTransaction();
        try {
            $sale = $makeSale('GUARD-ROLLBACK');
            $sale->update(['bc_posting_key' => $key]);
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('A lost response must require reconciliation.');
        } catch (BusinessCentralSaleReconciliationRequired $error) {
            $this->assertStringContainsString('reconciliation', $error->getMessage());
        } finally {
            DB::rollBack();
            $submission->finish();
        }

        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
        $this->assertDatabaseMissing('transactions', ['bc_posting_key' => $key]);
        $this->assertNull(BusinessCentralSaleSubmission::acquire($key, $businessId, $userId));
        AdminSetting::first()->update(['business_central_recover_held_sales' => true]);
        $this->assertSame(0, app(BusinessCentralSyncService::class)->syncPendingSales());
        $this->assertSame(1, $attempts);
    }

    public function test_in_progress_sale_is_not_posted_again(): void
    {
        $sale = ($this->saleFactory())('GUARD-IN-PROGRESS');
        BusinessCentralMapping::create([
            'business_id' => $sale->business_id,
            'entity_type' => 'sale',
            'local_id' => $sale->id,
            'status' => 'posting',
        ]);
        Http::fake();

        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('An in-progress sale must not be posted again.');
        } catch (BusinessCentralSaleReconciliationRequired $error) {
            $this->assertStringContainsString('being posted', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_guarded_sale_does_not_fall_back_when_codeunit_is_not_configured(): void
    {
        $sale = ($this->saleFactory())('GUARD-NO-CODEUNIT');
        AdminSetting::first()->update(['business_central_sales_codeunit_url' => null]);
        $this->app->forgetInstance(BusinessCentralSyncService::class);
        Http::fake();

        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('Guarded posting must not fall back to the unguarded standard API.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('sales codeunit', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_guard_status_lookup_uses_read_only_codeunit_operation(): void
    {
        ($this->saleFactory())('GUARD-STATUS');
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<GetSaleGuardStatus_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
            .'<return_value>{"success":true,"found":true,"completed":false}</return_value>'
            .'</GetSaleGuardStatus_Result></soap:Body></soap:Envelope>',
            200,
            ['Content-Type' => 'text/xml']
        )]);

        $status = (new \App\Services\BusinessCentralClient(AdminSetting::first()))->saleGuardStatus('P'.str_repeat('A', 40));
        $this->assertTrue($status['found']);
        $this->assertFalse($status['completed']);
        Http::assertSent(fn ($request) => str_ends_with($request->header('SOAPAction')[0], ':GetSaleGuardStatus'));
    }

    public function test_sale_review_requires_administrator_and_displays_only_saved_details(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('f', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $input['products'][0]['quantity'] = '2.5';
        $input['products'][0]['unit_price_inc_tax'] = '17.35';
        $input['products'][0]['sub_unit_id'] = '';
        $input['products'][] = ['product_id' => 999999, 'variation_id' => $input['products'][0]['variation_id'], 'quantity' => 0];
        \App\Variation::whereKey($input['products'][0]['variation_id'])->delete();
        $submission->saveRecoverySnapshot(['contact_id' => 42, 'products' => $input['products'], 'payment' => [[
            'method' => 'card', 'amount' => 5, 'card_security' => '987',
        ]]], 'web');
        $submission->markRemoteStarted();
        $submission->finish();

        $this->actingAs($owner)->withSession($session)
            ->get(route('admin.settings.business-central.sale-review', ['reference' => $key]))
            ->assertRedirect();
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<GetSaleGuardStatus_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
            .'<return_value>{"success":true,"found":true,"completed":false}</return_value>'
            .'</GetSaleGuardStatus_Result></soap:Body></soap:Envelope>',
            200,
            ['Content-Type' => 'text/xml']
        )]);
        $this->actingAs($owner)->withSession($session)
            ->get(route('admin.settings.business-central.sale-review', ['reference' => $key]))
            ->assertOk()->assertSee('Contact id')->assertSee('42')->assertDontSee('987')
            ->assertSee('Submitted items')->assertSee('Tracked Item')->assertSee('ITM00038')
            ->assertSee('2.5')->assertSee('17.35')->assertSee('PCS')
            ->assertSee('Product #999999 (not available)')
            ->assertSee('BC reports that posting is not complete')
            ->assertSee('Sale not saved in POS')
            ->assertViewHas('submittedItems', fn ($items) => $items->count() === 2
                && $items[0]['product']->name === 'Tracked Item'
                && $items[0]['submitted']['quantity'] === '2.5'
                && $items[0]['unit']->short_name === 'PCS'
                && $items[1]['product'] === null && $items[1]['variation'] === null)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_sale_review_shows_mobile_snapshot_items_without_inventing_prices(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $key = BusinessCentralSaleSubmission::mobileKey('mobile-review', $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $submission->saveRecoverySnapshot(['items' => [
            ['variation_id' => $input['products'][0]['variation_id'], 'quantity' => 3],
            ['variation_id' => 999999, 'quantity' => 1],
        ]], 'mobile');
        $submission->markRemoteStarted();
        $submission->finish();
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<GetSaleGuardStatus_Result><return_value>{"success":true,"found":false}</return_value>'
            .'</GetSaleGuardStatus_Result></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']
        )]);

        $this->actingAs($owner)->withSession($session)
            ->get(route('admin.settings.business-central.sale-review', ['reference' => $key]))
            ->assertOk()->assertSee('Tracked Item')->assertSee('ITM00038')
            ->assertSee('Item not available')->assertSee('Not recorded')
            ->assertSee('Names and codes come from the current product catalog')
            ->assertViewHas('submittedItems', fn ($items) => $items->count() === 2
                && $items[0]['product']->name === 'Tracked Item'
                && ! array_key_exists('unit_price_inc_tax', $items[0]['submitted'])
                && $items[1]['product'] === null && $items[1]['variation'] === null);
    }

    public function test_sale_review_includes_saved_unsynced_sales_even_when_submission_is_completed(): void
    {
        $makeSale = $this->saleFactory();
        $sale = $makeSale('GUARD-SAVED-HELD');
        $owner = \App\User::findOrFail($sale->created_by);
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('b', 32), $sale->business_id, $owner->id);
        $sale->update(['bc_posting_key' => $key]);
        DB::table('bc_sale_submission_guards')->insert([
            'posting_key' => $key, 'business_id' => $sale->business_id, 'user_id' => $owner->id,
            'transaction_id' => $sale->id, 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        BusinessCentralMapping::create([
            'business_id' => $sale->business_id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'status' => 'held', 'bc_number' => 'BC-TEST',
            'last_error' => "Payment Method Code must be equal to 'CASH'. Current value is 'TILL'.",
        ]);
        for ($i = 0; $i < 100; $i++) {
            DB::table('bc_sale_submission_guards')->insert([
                'posting_key' => 'P'.str_pad(strtoupper(dechex($i)), 40, '0', STR_PAD_LEFT),
                'business_id' => $sale->business_id, 'user_id' => $owner->id,
                'status' => 'held', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
            ]);
        }
        $bcGuard = '{"success":true,"found":false}';
        Http::fake(['*' => function () use (&$bcGuard) {
            return Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<GetSaleGuardStatus_Result><return_value>'.$bcGuard.'</return_value>'
                .'</GetSaleGuardStatus_Result></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']
            );
        }]);
        $this->actingAs($owner)
            ->get(route('admin.settings.business-central.sale-review'))
            ->assertOk()->assertSee('GUARD-SAVED-HELD')->assertSee('#sale-details');
        $this->actingAs($owner)
            ->get(route('admin.settings.business-central.sale-review', ['reference' => $key]))
            ->assertOk()->assertSee('GUARD-SAVED-HELD')->assertSee('BC-TEST')
            ->assertSee(BusinessCentralSaleSubmission::displayReference($key))
            ->assertSee('Viewing details above')
            ->assertSee('Payment method does not match in BC')
            ->assertSee('This does not prove that an invoice was not posted')
            ->assertDontSee('&quot;found&quot;', false);
        $this->actingAs($owner)
            ->get(route('admin.settings.business-central.sale-review', [
                'reference' => strtolower(BusinessCentralSaleSubmission::displayReference($key)),
            ]))
            ->assertOk()->assertSee('GUARD-SAVED-HELD');
        $this->actingAs($owner)
            ->get(route('admin.settings.business-central.sale-review', ['reference' => 'P-INVALID']))
            ->assertStatus(422);

        $bcGuard = '{"success":true,"found":true,"completed":true,"postedInvoiceNumber":"BC-TEST"}';
        $this->actingAs($owner)
            ->get(route('admin.settings.business-central.sale-review', ['reference' => $key]))
            ->assertOk()->assertSee('BC reports that posting completed')
            ->assertSee('Check the invoice and its payments separately');

        $legacy = $makeSale('GUARD-LEGACY-HELD');
        BusinessCentralMapping::create([
            'business_id' => $legacy->business_id, 'entity_type' => 'sale',
            'local_id' => $legacy->id, 'status' => 'held',
        ]);
        $legacyKey = BusinessCentralSaleSubmission::existingSaleKey($legacy->business_id, $legacy->id);
        $this->actingAs($owner)
            ->get(route('admin.settings.business-central.sale-review', ['reference' => $legacyKey]))
            ->assertOk()->assertSee('GUARD-LEGACY-HELD');
    }

    public function test_admin_can_release_a_verified_unposted_submission_and_preserve_its_audit(): void
    {
        [$owner, $session] = $this->posCheckoutFixture();
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('f', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $submission->saveRecoverySnapshot(['contact_id' => 42], 'web');
        $submission->markRemoteStarted();
        $submission->finish();
        $snapshot = DB::table('bc_sale_submission_guards')->where('posting_key', $key)->value('recovery_snapshot');
        $input = ['reference' => $key, 'reason' => 'Checked BC invoice, shipment and payments', 'confirmed' => 1];
        $actions = [];
        Http::fake(['*' => function ($request) use (&$actions, $key) {
            $action = $request->header('SOAPAction')[0];
            $operation = substr($action, strrpos($action, ':') + 1);
            $actions[] = $operation;
            $result = $operation === 'ReleaseUnpostedSale'
                ? ['success' => true, 'postingKey' => $key, 'released' => true]
                : ['success' => true, 'found' => count($actions) === 1, 'completed' => false];

            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<'.$operation.'_Result><return_value>'.json_encode($result).'</return_value></'.$operation.'_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        $this->actingAs($owner)->withSession($session)
            ->post(route('admin.settings.business-central.sale-release'), $input)->assertRedirect();
        Http::assertNothingSent();
        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);

        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $this->actingAs($owner)->withSession($session)
            ->post(route('admin.settings.business-central.sale-release'), $input)
            ->assertRedirect(route('admin.settings.business-central.sale-review'))
            ->assertSessionHas('bc_sale_resolution');
        $this->assertSame(['GetSaleGuardStatus', 'ReleaseUnpostedSale', 'GetSaleGuardStatus'], $actions);
        $this->assertDatabaseMissing('bc_sale_submission_guards', ['posting_key' => $key]);
        $this->assertDatabaseHas('bc_sale_guard_resolutions', [
            'posting_key' => $key, 'admin_id' => $owner->id, 'recovery_snapshot' => $snapshot,
        ]);
    }

    public function test_admin_cannot_release_a_completed_or_unverified_bc_guard(): void
    {
        [$owner, $session] = $this->posCheckoutFixture();
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('e', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $submission->markRemoteStarted();
        $submission->finish();
        $input = ['reference' => $key, 'reason' => 'Checked BC invoice, shipment and payments', 'confirmed' => 1];
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<GetSaleGuardStatus_Result><return_value>{"success":true,"found":true,"completed":true}'
            .'</return_value></GetSaleGuardStatus_Result></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']
        )]);
        $this->actingAs($owner)->withSession($session)
            ->post(route('admin.settings.business-central.sale-release'), $input)
            ->assertSessionHasErrors('resolution');
        Http::assertSentCount(1);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
        $this->assertDatabaseCount('bc_sale_guard_resolutions', 0);

        $this->actingAs($owner)->withSession($session)
            ->post(route('admin.settings.business-central.sale-release'), array_diff_key($input, ['confirmed' => 1]))
            ->assertSessionHasErrors('confirmed');
        Http::assertSentCount(1);
    }

    public function test_admin_can_release_a_saved_held_sale_only_without_a_recorded_bc_invoice(): void
    {
        $sale = ($this->saleFactory())('GUARD-ADMIN-RELEASE');
        $owner = \App\User::findOrFail($sale->created_by);
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $key = BusinessCentralSaleSubmission::existingSaleKey($sale->business_id, $sale->id);
        $mapping = BusinessCentralMapping::create([
            'business_id' => $sale->business_id, 'entity_type' => 'sale', 'local_id' => $sale->id,
            'status' => 'held', 'bc_number' => 'BC-RECORDED',
        ]);
        $input = ['reference' => $key, 'transaction_id' => $sale->id,
            'reason' => 'Checked BC invoice, shipment and payments', 'confirmed' => 1];
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<GetSaleGuardStatus_Result><return_value>{"success":true,"found":false}'
            .'</return_value></GetSaleGuardStatus_Result></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']
        )]);
        $this->actingAs($owner)->post(route('admin.settings.business-central.sale-release'), $input)
            ->assertSessionHasErrors('resolution');
        Http::assertNothingSent();
        $mapping->update(['bc_number' => null]);
        $this->actingAs($owner)->post(route('admin.settings.business-central.sale-release'), $input)
            ->assertRedirect(route('admin.settings.business-central.sale-review'));
        $this->assertSame('failed', $mapping->fresh()->status);
        $this->assertDatabaseHas('bc_sale_guard_resolutions', ['posting_key' => $key, 'transaction_id' => $sale->id]);
    }

    public function test_admin_release_keeps_the_hold_when_verification_fails_or_is_unclear(): void
    {
        [$owner, $session] = $this->posCheckoutFixture();
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('d', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $input = ['reference' => $key, 'reason' => 'Checked BC invoice, shipment and payments', 'confirmed' => 1];
        $response = 'unclear';
        Http::fake(['*' => function ($request) use (&$response) {
            if ($response === 'offline') {
                throw new ConnectionException('BC unavailable');
            }
            $action = $request->header('SOAPAction')[0];
            $operation = substr($action, strrpos($action, ':') + 1);
            $result = $operation === 'ReleaseUnpostedSale'
                ? ['success' => true, 'released' => true]
                : ($response === 'unclear' ? ['success' => true] : ['success' => true, 'found' => true, 'completed' => false]);

            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<'.$operation.'_Result><return_value>'.json_encode($result).'</return_value></'.$operation.'_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        try {
            $this->actingAs($owner)->withSession($session)
                ->post(route('admin.settings.business-central.sale-release'), $input)->assertSessionHasErrors('resolution');
            Http::assertNothingSent();
        } finally {
            $submission->markRemoteStarted();
            $submission->finish();
        }

        foreach (['unclear', 'offline', 'malformed-release'] as $response) {
            $this->actingAs($owner)->withSession($session)
                ->post(route('admin.settings.business-central.sale-release'), $input)->assertSessionHasErrors('resolution');
            $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
            $this->assertDatabaseCount('bc_sale_guard_resolutions', 0);
        }
    }

    public function test_cash_recovery_posts_once_and_permanently_links_original_guard(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        AdminSetting::first()->update([
            'business_central_require_sale_sync' => true,
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_payment_methods' => ['cash' => 'CASH'],
        ]);
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('f', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $submission->saveRecoverySnapshot($input, 'web');
        $submission->markRemoteStarted();
        $submission->finish();
        $number = BusinessCentralMapping::where('entity_type', 'customer')
            ->where('local_id', $input['contact_id'])->value('bc_number');
        $actions = [];
        $payments = [];
        Http::fake(['*' => function ($request) use (&$actions, &$payments, $number) {
            $action = $request->header('SOAPAction')[0];
            $operation = substr($action, strrpos($action, ':') + 1);
            $actions[] = $operation;
            if ($operation === 'ApplyPosPayment') {
                $xml = simplexml_load_string($request->body());
                $payments[] = json_decode((string) $xml->xpath('//*[local-name()="paymentJson"]')[0], true);
            }
            $result = $operation === 'GetSaleGuardStatus'
                ? ['success' => true, 'found' => true, 'completed' => false,
                    'externalDocumentNumber' => 'COLLIDED', 'postedInvoiceNumber' => '', 'customerNumber' => $number]
                : ['success' => true, 'id' => 'recovery-invoice-id', 'number' => 'BC-RECOVERED'];
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<'.$operation.'_Result><return_value>'.json_encode($result).'</return_value></'.$operation.'_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        $this->actingAs($owner)->withSession($session)
            ->get(route('admin.settings.business-central.sale-review', ['reference' => $key]))
            ->assertOk()->assertSee('recover this cash sale with a new reference');
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts), -1);
        Route::middleware('web')->get('/test-recovery-create', [\App\Http\Controllers\SellPosController::class, 'create']);
        $this->actingAs($owner)->withSession($session)
            ->get('/test-recovery-create?bc_recovery='.$key)
            ->assertOk()->assertSee('Recovering a held cash sale')->assertSee('bc_recovery_reference');
        $actions = [];
        $input['bc_recovery_reference'] = $key;
        $input['bc_recovery_confirmed'] = 1;
        $input['products'][0]['quantity'] = 2;
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0]);
        $this->assertSame([], $actions);
        $input['products'][0]['quantity'] = 1;
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $replacementKey = BusinessCentralSaleSubmission::recoverySaleKey($owner->business_id, $key);
        $sale = \App\Transaction::where('bc_posting_key', $replacementKey)->firstOrFail();
        $this->assertNotSame('COLLIDED', $sale->invoice_no);
        $this->assertDatabaseHas('bc_sale_submission_guards', [
            'posting_key' => $key, 'status' => 'reconciled', 'transaction_id' => $sale->id,
        ]);
        $this->assertDatabaseHas('bc_sale_guard_resolutions', [
            'posting_key' => $key, 'transaction_id' => $sale->id, 'admin_id' => $owner->id,
        ]);
        $input['bc_submission_token'] = str_repeat('b', 32);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0]);
        $this->assertSame(1, count(array_filter($actions, fn ($action) => $action === 'PostSaleV7')));
        $this->assertCount(1, $payments);
        $this->assertSame('CASH', $payments[0]['paymentMethodCode']);
        $this->assertEquals(15, $payments[0]['amount']);
        $this->assertSame(1, \App\Transaction::where('bc_posting_key', $replacementKey)->count());
        $this->assertTrue(BusinessCentralSaleSubmission::duplicateOutcome($key, $owner->business_id, $owner->id)['completed']);
    }

    public function test_uncertain_cash_recovery_remains_held_and_cannot_post_again(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->role = 'admin';
        $owner->save();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('f', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $submission->saveRecoverySnapshot($input, 'web');
        $submission->markRemoteStarted();
        $submission->finish();
        $number = BusinessCentralMapping::where('entity_type', 'customer')
            ->where('local_id', $input['contact_id'])->value('bc_number');
        $postAttempts = 0;
        Http::fake(['*' => function ($request) use (&$postAttempts, $number) {
            $action = $request->header('SOAPAction')[0];
            if (str_ends_with($action, ':PostSaleV7')) {
                $postAttempts++;
                throw new ConnectionException('Lost BC response');
            }
            $result = ['success' => true, 'found' => true, 'completed' => false,
                'externalDocumentNumber' => 'COLLIDED', 'postedInvoiceNumber' => '', 'customerNumber' => $number];
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<GetSaleGuardStatus_Result><return_value>'.json_encode($result).'</return_value></GetSaleGuardStatus_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        $input['bc_recovery_reference'] = $key;
        $input['bc_recovery_confirmed'] = 1;
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $input['bc_submission_token'] = str_repeat('b', 32);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $this->assertSame(1, $postAttempts);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
        $this->assertDatabaseHas('bc_sale_submission_guards', [
            'posting_key' => BusinessCentralSaleSubmission::recoverySaleKey($owner->business_id, $key), 'status' => 'held',
        ]);
        $this->assertDatabaseCount('bc_sale_guard_resolutions', 0);
        $sent = count(Http::recorded());
        $this->actingAs($owner)->withSession($session)
            ->post(route('admin.settings.business-central.sale-release'), [
                'reference' => $key, 'reason' => 'Checked BC invoice, shipment and payments', 'confirmed' => 1,
            ])->assertSessionHasErrors('resolution');
        Http::assertSentCount($sent);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
    }

    public function test_cash_recovery_requires_admin_confirmation_matching_sale_and_incomplete_bc_guard(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('f', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $submission->saveRecoverySnapshot($input, 'web');
        $submission->markRemoteStarted();
        $submission->finish();
        $input['bc_recovery_reference'] = $key;
        $input['bc_recovery_confirmed'] = 1;
        Http::fake();
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)->assertForbidden();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        $input['bc_recovery_confirmed'] = 0;
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0]);
        $input['bc_recovery_confirmed'] = 1;
        $input['payment'][0]['method'] = 'card';
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0]);
        Http::assertNothingSent();
        $input['payment'][0]['method'] = 'cash';
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<GetSaleGuardStatus_Result><return_value>{"success":true,"found":true,"completed":true}'
            .'</return_value></GetSaleGuardStatus_Result></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']
        )]);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0]);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
        $this->assertDatabaseMissing('bc_sale_submission_guards', [
            'posting_key' => BusinessCentralSaleSubmission::recoverySaleKey($owner->business_id, $key),
        ]);
    }

    public function test_uncertain_cash_payment_never_reposts_recovery_invoice_or_payment(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        AdminSetting::first()->update([
            'business_central_require_sale_sync' => true,
            'business_central_mpesa_auto_post_enabled' => true,
            'business_central_payment_methods' => ['cash' => 'CASH'],
        ]);
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('f', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $submission->saveRecoverySnapshot($input, 'web');
        $submission->markRemoteStarted();
        $submission->finish();
        $number = BusinessCentralMapping::where('entity_type', 'customer')->where('local_id', $input['contact_id'])->value('bc_number');
        $actions = [];
        Http::fake(['*' => function ($request) use (&$actions, $number) {
            $action = $request->header('SOAPAction')[0];
            $operation = substr($action, strrpos($action, ':') + 1);
            $actions[] = $operation;
            if ($operation === 'ApplyPosPayment') {
                throw new ConnectionException('Lost payment response');
            }
            $result = $operation === 'GetSaleGuardStatus'
                ? ['success' => true, 'found' => true, 'completed' => false,
                    'externalDocumentNumber' => 'COLLIDED', 'postedInvoiceNumber' => '', 'customerNumber' => $number]
                : ['success' => true, 'id' => 'recovery-invoice-id', 'number' => 'BC-RECOVERED'];
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<'.$operation.'_Result><return_value>'.json_encode($result).'</return_value></'.$operation.'_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        $input['bc_recovery_reference'] = $key;
        $input['bc_recovery_confirmed'] = 1;
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $input['bc_submission_token'] = str_repeat('b', 32);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $this->assertSame(1, count(array_filter($actions, fn ($action) => $action === 'PostSaleV7')));
        $this->assertSame(1, count(array_filter($actions, fn ($action) => $action === 'ApplyPosPayment')));
        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
        $this->assertDatabaseHas('bc_sale_submission_guards', [
            'posting_key' => BusinessCentralSaleSubmission::recoverySaleKey($owner->business_id, $key), 'status' => 'held',
        ]);
        $this->assertDatabaseCount('bc_sale_guard_resolutions', 0);
    }

    public function test_cash_recovery_rejects_reuse_of_the_original_invoice_number(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('admin'));
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $key = BusinessCentralSaleSubmission::webKey(str_repeat('f', 32), $owner->business_id, $owner->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $owner->business_id, $owner->id);
        $submission->saveRecoverySnapshot($input, 'web');
        $submission->markRemoteStarted();
        $submission->finish();
        $scheme = \App\InvoiceScheme::where('business_id', $owner->business_id)->where('is_default', 1)->firstOrFail();
        $prefix = $scheme->prefix.($scheme->scheme_type === 'blank' ? '' : date('Y').config('constants.invoice_scheme_separator'));
        $nextInvoice = $prefix.str_pad($scheme->start_number + $scheme->invoice_count, $scheme->total_digits, '0', STR_PAD_LEFT);
        $number = BusinessCentralMapping::where('entity_type', 'customer')->where('local_id', $input['contact_id'])->value('bc_number');
        $actions = [];
        Http::fake(['*' => function ($request) use (&$actions, $number, $nextInvoice) {
            $actions[] = $request->header('SOAPAction')[0];
            $result = ['success' => true, 'found' => true, 'completed' => false,
                'externalDocumentNumber' => $nextInvoice, 'postedInvoiceNumber' => '', 'customerNumber' => $number];
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<GetSaleGuardStatus_Result><return_value>'.json_encode($result).'</return_value></GetSaleGuardStatus_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        $input['bc_recovery_reference'] = $key;
        $input['bc_recovery_confirmed'] = 1;
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0]);
        $this->assertCount(1, $actions);
        $this->assertStringEndsWith(':GetSaleGuardStatus', $actions[0]);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['posting_key' => $key, 'status' => 'held']);
        $this->assertDatabaseMissing('transactions', ['bc_posting_key' => BusinessCentralSaleSubmission::recoverySaleKey($owner->business_id, $key)]);
        $this->assertDatabaseCount('bc_sale_guard_resolutions', 0);
    }

    public function test_pos_repeated_submission_does_not_create_another_sale(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        Http::fake();

        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0])
            ->assertJsonPath('msg', 'This sale was already saved in POS. Check the sales list before making another sale.');

        $firstKey = BusinessCentralSaleSubmission::webKey($input['bc_submission_token'], (int) $owner->business_id, (int) $owner->id);
        $first = \App\Transaction::where('bc_posting_key', $firstKey)->firstOrFail();
        $this->assertNotSame('GUARD-CHECKOUT', $first->invoice_no);
        $input['bc_submission_token'] = str_repeat('b', 32);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $secondKey = BusinessCentralSaleSubmission::webKey($input['bc_submission_token'], (int) $owner->business_id, (int) $owner->id);
        $second = \App\Transaction::where('bc_posting_key', $secondKey)->firstOrFail();
        $this->assertNotSame($first->invoice_no, $second->invoice_no);
        $this->assertNotSame(
            $first->payment_lines()->where('is_return', 0)->firstOrFail()->payment_ref_no,
            $second->payment_lines()->where('is_return', 0)->firstOrFail()->payment_ref_no
        );
        $this->assertSame(2, DB::table('bc_sale_submission_guards')->where('status', 'completed')->count());
    }

    public function test_standalone_sale_needs_no_guard_token_after_migration(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->app->forgetInstance(BusinessCentralSyncService::class);
        unset($input['bc_submission_token']);
        Http::fake();
        $before = \App\Transaction::count();

        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $this->assertSame($before + 1, \App\Transaction::count());
        $this->assertDatabaseMissing('transactions', ['invoice_no' => 'GUARD-CHECKOUT']);
        $this->assertDatabaseCount('bc_sale_submission_guards', 0);
        Http::assertNothingSent();
    }

    public function test_add_sale_redirect_marks_identity_completed_and_duplicate_does_not_save(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $input['is_direct_sale'] = 1;
        Http::fake();

        $first = $this->actingAs($owner)->withSession($session)->post('/test-guarded-pos', $input);
        $first->assertRedirect()->assertSessionHas('status.success', 1)
            ->assertSessionHas('bc_submission_completed.token', $input['bc_submission_token']);
        $this->assertStringEndsWith('#bc-sale-completed='.$input['bc_submission_token'], $first->headers->get('Location'));
        $second = $this->actingAs($owner)->withSession($session)->post('/test-guarded-pos', $input);
        $second->assertRedirect()->assertSessionHas('status.bc_submission_completed', true)
            ->assertSessionHas('bc_submission_completed.token', $input['bc_submission_token']);
        $this->assertStringEndsWith('#bc-sale-completed='.$input['bc_submission_token'], $second->headers->get('Location'));
        $key = BusinessCentralSaleSubmission::webKey($input['bc_submission_token'], (int) $owner->business_id, (int) $owner->id);
        $sales = \App\Transaction::where('bc_posting_key', $key)->get();
        $this->assertCount(1, $sales);
        $this->assertNotSame('GUARD-CHECKOUT', $sales->first()->invoice_no);
    }

    public function test_add_sale_post_and_print_clears_the_completed_identity_on_redirect(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $input['is_direct_sale'] = 1;
        $input['is_save_and_print'] = 1;
        Http::fake();

        $response = $this->actingAs($owner)->withSession($session)->post('/test-guarded-pos', $input);
        $response->assertRedirect();
        $key = BusinessCentralSaleSubmission::webKey($input['bc_submission_token'], (int) $owner->business_id, (int) $owner->id);
        $sale = \App\Transaction::where('bc_posting_key', $key)->firstOrFail();
        $this->assertNotSame('GUARD-CHECKOUT', $sale->invoice_no);
        $this->assertStringEndsWith('#bc-sale-completed='.$input['bc_submission_token'], $response->headers->get('Location'));
    }

    public function test_strict_pos_timeout_keeps_reservation_after_rollback(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('Simulated lost response');
        }]);

        $first = $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'integration' => 'business_central', 'bc_submission_held' => true]);
        $this->assertStringContainsString('may have posted', $first->json('business_central_notice'));
        $this->assertStringNotContainsString('Simulated lost response', $first->json('msg'));
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'integration' => 'business_central', 'bc_submission_held' => true]);
        $this->assertDatabaseMissing('transactions', ['invoice_no' => 'GUARD-CHECKOUT']);
        $this->assertSame(1, $attempts);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['status' => 'held', 'user_id' => $owner->id]);
        $input['bc_submission_token'] = str_repeat('b', 32);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $this->assertSame(2, $attempts);
    }

    public function test_held_pos_sale_shows_bc_fault_and_preserves_it_on_duplicate_submission(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $bcError = 'Customer CUS038156 and location HQ do not have a default branch dimension.';
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<soap:Fault><faultcode>soap:Server</faultcode><faultstring>'.$bcError.'</faultstring></soap:Fault>'
            .'</soap:Body></soap:Envelope>', 500, ['Content-Type' => 'text/xml']
        )]);

        foreach ([1, 2] as $attempt) {
            $response = $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
                ->assertOk()->assertJson(['success' => 0, 'integration' => 'business_central', 'bc_submission_held' => true]);
            $this->assertStringContainsString('on hold for administrator reconciliation', $response->json('msg'));
            $this->assertStringContainsString('Reference: P-', $response->json('msg'));
            $this->assertStringContainsString('Business Central error: '.$bcError, $response->json('msg'));
        }
        $this->assertDatabaseMissing('transactions', ['invoice_no' => 'GUARD-CHECKOUT']);
        $this->assertDatabaseHas('bc_sale_submission_guards', [
            'status' => 'held', 'last_error' => 'Business Central error: '.$bcError,
        ]);
        Http::assertSentCount(1);
    }

    public function test_saved_sale_sync_failure_shows_bc_fault_without_losing_hold_reference(): void
    {
        $sale = ($this->saleFactory())('GUARD-FAULT');
        $bcError = 'Customer and location do not have a default branch dimension.';
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<soap:Fault><faultcode>soap:Server</faultcode><faultstring>'.$bcError.'</faultstring></soap:Fault>'
            .'</soap:Body></soap:Envelope>', 500, ['Content-Type' => 'text/xml']
        )]);

        $result = app(\App\Listeners\SyncSaleToBusinessCentral::class)
            ->handle(new \App\Events\SellCreatedOrModified($sale));
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Reference: P-', $result['message']);
        $this->assertStringContainsString('Business Central error: '.$bcError, $result['message']);
        $this->assertStringContainsString('do not retry', $result['notice']);
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'held',
        ]);
    }

    public function test_finalizing_suspended_sale_shows_bc_fault_and_keeps_hold(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $sale = \App\Transaction::where('invoice_no', 'GUARD-FIXTURE')->firstOrFail();
        $sale->update(['status' => 'draft', 'is_suspend' => true]);
        $input['is_suspend'] = 0;
        $input['products'][0]['transaction_sell_lines_id'] = $sale->sell_lines()->firstOrFail()->id;
        Route::middleware('web')->put('/test-guarded-pos/{id}', [\App\Http\Controllers\SellPosController::class, 'update']);
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $bcError = 'Customer and location do not have a default branch dimension.';
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<soap:Fault><faultcode>soap:Server</faultcode><faultstring>'.$bcError.'</faultstring></soap:Fault>'
            .'</soap:Body></soap:Envelope>', 500, ['Content-Type' => 'text/xml']
        )]);

        $response = $this->actingAs($owner)->withSession($session)->putJson('/test-guarded-pos/'.$sale->id, $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $this->assertStringContainsString('Business Central error: '.$bcError, $response->json('msg'));
        $this->assertStringContainsString('Reference: P-', $response->json('msg'));
        $this->assertStringContainsString('may have posted', $response->json('business_central_notice'));
        $this->assertSame('draft', $sale->fresh()->status);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['status' => 'held']);
        Http::assertSentCount(1);
    }

    public function test_uncertain_web_sale_keeps_its_number_and_a_new_sale_gets_another(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        unset($input['invoice_no']);
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $numbers = [];
        Http::fake(['*' => function ($request) use (&$numbers) {
            $xml = new \DOMDocument();
            $xml->loadXML($request->body());
            $payload = json_decode($xml->getElementsByTagName('saleJson')->item(0)->textContent, true);
            $numbers[] = $payload['externalDocumentNumber'];
            throw new ConnectionException('Simulated lost response');
        }]);

        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $firstGuard = DB::table('bc_sale_submission_guards')->where('status', 'held')->first();
        $snapshot = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($firstGuard->recovery_snapshot), true);
        $this->assertSame($numbers[0], $snapshot['invoice_no']);

        $input['bc_submission_token'] = str_repeat('b', 32);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $this->assertCount(2, $numbers);
        $this->assertNotSame($numbers[0], $numbers[1]);
        $this->assertDatabaseMissing('transactions', ['invoice_no' => $numbers[0]]);
        $this->assertDatabaseMissing('transactions', ['invoice_no' => $numbers[1]]);
    }

    public function test_suspended_draft_timeout_reserves_its_final_invoice_number(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $sale = \App\Transaction::where('invoice_no', 'GUARD-FIXTURE')->firstOrFail();
        $sale->update(['status' => 'draft', 'is_suspend' => true]);
        $input['is_suspend'] = 0;
        $input['products'][0]['transaction_sell_lines_id'] = $sale->sell_lines()->firstOrFail()->id;
        Route::middleware('web')->put('/test-guarded-pos/{id}', [\App\Http\Controllers\SellPosController::class, 'update']);
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $number = null;
        Http::fake(['*' => function ($request) use (&$number) {
            $xml = new \DOMDocument();
            $xml->loadXML($request->body());
            $payload = json_decode($xml->getElementsByTagName('saleJson')->item(0)->textContent, true);
            $number = $payload['externalDocumentNumber'];
            throw new ConnectionException('Simulated lost response');
        }]);

        $this->actingAs($owner)->withSession($session)->putJson('/test-guarded-pos/'.$sale->id, $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $this->assertNotEmpty($number);
        $this->assertNotSame('GUARD-CHECKOUT', $number);
        $this->assertSame('draft', $sale->fresh()->status);
        $guard = DB::table('bc_sale_submission_guards')->where('status', 'held')->first();
        $snapshot = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($guard->recovery_snapshot), true);
        $this->assertSame($number, $snapshot['invoice_no']);
        $next = app(\App\Utils\TransactionUtil::class)->reserveFinalInvoiceNumber($sale->business_id, $sale->location_id);
        $this->assertNotSame($number, $next);
    }

    public function test_finalizing_a_draft_ignores_a_submitted_invoice_number(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('direct_sell.access'));
        $sale = \App\Transaction::where('invoice_no', 'GUARD-FIXTURE')->firstOrFail();
        $sale->update(['status' => 'draft', 'is_direct_sale' => true]);
        $input['is_direct_sale'] = 1;
        $input['products'][0]['transaction_sell_lines_id'] = $sale->sell_lines()->firstOrFail()->id;
        Route::middleware('web')->put('/test-guarded-pos/{id}', [\App\Http\Controllers\SellPosController::class, 'update']);
        Http::fake();

        $this->actingAs($owner)->withSession($session)->put('/test-guarded-pos/'.$sale->id, $input)
            ->assertRedirect()->assertSessionHas('status.success', 1);
        $sale->refresh();
        $this->assertSame('final', $sale->status);
        $this->assertNotSame('GUARD-CHECKOUT', $sale->invoice_no);
        $this->assertNotSame('GUARD-FIXTURE', $sale->invoice_no);
    }

    public function test_editing_a_sale_keeps_its_existing_invoice_number(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('direct_sell.access'));
        $sale = \App\Transaction::where('invoice_no', 'GUARD-FIXTURE')->firstOrFail();
        $sale->update(['is_direct_sale' => true]);
        AdminSetting::first()->update(['business_central_enabled' => false]);
        $this->app->forgetInstance(BusinessCentralSyncService::class);
        $input['is_direct_sale'] = 1;
        $input['products'][0]['transaction_sell_lines_id'] = $sale->sell_lines()->firstOrFail()->id;
        Route::middleware('web')->put('/test-guarded-pos/{id}', [\App\Http\Controllers\SellPosController::class, 'update']);
        Http::fake();

        $this->actingAs($owner)->withSession($session)->put('/test-guarded-pos/'.$sale->id, $input)
            ->assertRedirect()->assertSessionHas('status.success', 1);
        $this->assertSame('GUARD-FIXTURE', $sale->fresh()->invoice_no);
    }

    public function test_confirmed_pre_post_date_rejection_releases_reservation_for_retry(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $attempts = 0;
        Http::fake(['*' => function ($request) use (&$attempts) {
            $attempts++;
            $xml = new \DOMDocument();
            $xml->loadXML($request->body());
            $payload = json_decode($xml->getElementsByTagName('saleJson')->item(0)->textContent, true);
            $result = $attempts === 1
                ? ['success' => true, 'rejectedBeforePosting' => true, 'postingKey' => $payload['postingKey'],
                    'errorCode' => 'posting_date_not_allowed',
                    'message' => 'Posting Date is not within your range of allowed posting dates.']
                : ['success' => true, 'id' => 'posted-id', 'number' => 'BC-TEST'];

            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<PostSaleV7_Result><return_value>'.json_encode($result).'</return_value></PostSaleV7_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);

        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJsonPath('success', 0)
            ->assertJsonPath('msg', 'Posting Date is not within your range of allowed posting dates.')
            ->assertJsonPath('business_central_notice', 'Sale was not saved in POS.');
        $this->assertDatabaseMissing('transactions', ['invoice_no' => 'GUARD-CHECKOUT']);
        $this->assertDatabaseCount('bc_sale_submission_guards', 0);

        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJsonPath('success', 1);
        $this->assertSame(2, $attempts);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['status' => 'completed', 'user_id' => $owner->id]);
    }

    public function test_unverified_pre_post_rejection_stays_held(): void
    {
        $sale = ($this->saleFactory())('GUARD-BAD-REJECTION');
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<PostSaleV7_Result><return_value>'
            .'{"success":true,"rejectedBeforePosting":true,"postingKey":"wrong","errorCode":"posting_date_not_allowed",'
            .'"message":"Invalid date","id":"posted-id","number":"BC-TEST"}'
            .'</return_value></PostSaleV7_Result></soap:Body></soap:Envelope>',
            200, ['Content-Type' => 'text/xml']
        )]);

        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('An unverified rejection must require reconciliation.');
        } catch (BusinessCentralSaleReconciliationRequired $error) {
            $this->assertStringContainsString('reconciliation', $error->getMessage());
        }
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'held',
        ]);
    }

    public function test_confirmed_price_rejection_shows_the_item_and_allows_correction(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $product = \App\Product::findOrFail($input['products'][0]['product_id']);
        $attempts = [];
        Http::fake(['*' => function ($request) use (&$attempts) {
            $xml = new \DOMDocument();
            $xml->loadXML($request->body());
            $payload = json_decode($xml->getElementsByTagName('saleJson')->item(0)->textContent, true);
            $attempts[] = $payload;
            $result = count($attempts) === 1
                ? ['success' => true, 'rejectedBeforePosting' => true, 'postingKey' => $payload['postingKey'],
                    'errorCode' => 'price_below_cost', 'itemNumber' => $payload['lines'][0]['lineObjectNumber'],
                    'message' => 'You cannot sell below the unit cost. The Last Buying Price is 19.1361.']
                : ['success' => true, 'id' => 'posted-id', 'number' => 'BC-TEST'];

            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<PostSaleV7_Result><return_value>'.json_encode($result).'</return_value></PostSaleV7_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);

        $response = $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => false])
            ->assertJsonPath('business_central_notice', 'Sale was not saved in POS.');
        $this->assertSame('Item '.$attempts[0]['lines'][0]['lineObjectNumber'].' ('.$product->name
            .'): You cannot sell below the unit cost. The Last Buying Price is 19.1361. Correct the selling price or remove this item and try again.',
            $response->json('msg'));
        $this->assertDatabaseMissing('transactions', ['invoice_no' => 'GUARD-CHECKOUT']);
        $this->assertDatabaseCount('bc_sale_submission_guards', 0);

        $input['products'][0]['unit_price'] = 20;
        $input['products'][0]['unit_price_inc_tax'] = 20;
        $input['final_total'] = 20;
        $input['payment'][0]['amount'] = '20';
        $input['payment'][0]['cash_tendered'] = '20';
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 1]);
        $this->assertCount(2, $attempts);
        $this->assertSame($attempts[0]['postingKey'], $attempts[1]['postingKey']);
        $this->assertEquals(20, $attempts[1]['lines'][0]['unitPrice']);
    }

    public function test_price_fault_without_verified_pre_post_rejection_remains_held(): void
    {
        $makeSale = $this->saleFactory();
        $result = null;
        Http::fake(['*' => function () use (&$result) {
            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .$result.'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        foreach (['fault', 'unknown-item', 'unknown-validation-item'] as $case) {
            $sale = $makeSale('PRICE-'.$case);
            $key = BusinessCentralSaleSubmission::existingSaleKey($sale->business_id, $sale->id);
            $result = $case === 'fault'
                ? '<soap:Fault><faultcode>soap:Server</faultcode><faultstring>You cannot sell below the unit cost. The Last Buying Price is 19.1361.</faultstring></soap:Fault>'
                : '<PostSaleV7_Result><return_value>'.json_encode([
                    'success' => true, 'rejectedBeforePosting' => true, 'postingKey' => $key,
                    'errorCode' => $case === 'unknown-validation-item' ? 'sale_validation_failed' : 'price_below_cost',
                    'itemNumber' => 'UNKNOWN-ITEM',
                    'message' => 'You cannot sell below the unit cost.',
                ]).'</return_value></PostSaleV7_Result>';
            try {
                app(BusinessCentralSyncService::class)->syncSale($sale);
                $this->fail('An unverified price failure must remain held.');
            } catch (BusinessCentralSaleReconciliationRequired $error) {
                $this->assertStringContainsString('reconciliation', $error->getMessage());
            }
            $this->assertDatabaseHas('business_central_mappings', [
                'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'held',
            ]);
        }
    }

    public static function retryableItemRejections(): array
    {
        return [
            ['price_below_cost', 'You cannot sell below the unit cost. The Last Buying Price is 19.1361.'],
            ['sale_validation_failed', 'The item is blocked for sales.'],
        ];
    }

    /** @dataProvider retryableItemRejections */
    public function test_add_sale_can_remove_a_rejected_item_and_post_with_the_same_reference(string $errorCode, string $bcMessage): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('direct_sell.access'));
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $input['is_direct_sale'] = 1;
        $input['products'][1] = $input['products'][0];
        $product = \App\Product::findOrFail($input['products'][0]['product_id'])->replicate();
        $product->fill(['sku' => 'GOOD-ITEM', 'name' => 'Good item'])->save();
        $productVariation = \App\ProductVariation::create([
            'product_id' => $product->id, 'name' => 'DUMMY', 'is_dummy' => true,
        ]);
        $variation = \App\Variation::findOrFail($input['products'][0]['variation_id'])->replicate();
        $variation->fill(['product_id' => $product->id, 'product_variation_id' => $productVariation->id,
            'sub_sku' => 'GOOD-ITEM'])->save();
        BusinessCentralMapping::create([
            'business_id' => $owner->business_id, 'entity_type' => 'product', 'local_id' => $product->id,
            'bc_id' => 'good-item-id', 'bc_number' => 'GOOD-ITEM', 'status' => 'synced',
        ]);
        $input['products'][1]['product_id'] = $product->id;
        $input['products'][1]['variation_id'] = $variation->id;
        $input['final_total'] = 30;
        $input['payment'][0]['amount'] = $input['payment'][0]['cash_tendered'] = '30';
        $attempts = [];
        Http::fake(['*' => function ($request) use (&$attempts, $errorCode, $bcMessage) {
            $xml = new \DOMDocument();
            $xml->loadXML($request->body());
            $payload = json_decode($xml->getElementsByTagName('saleJson')->item(0)->textContent, true);
            $attempts[] = $payload;
            $result = count($attempts) === 1
                ? ['success' => true, 'rejectedBeforePosting' => true, 'postingKey' => $payload['postingKey'],
                    'errorCode' => $errorCode, 'itemNumber' => $payload['lines'][0]['lineObjectNumber'],
                    'message' => $bcMessage]
                : ['success' => true, 'id' => 'posted-id', 'number' => 'BC-TEST'];

            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<PostSaleV7_Result><return_value>'.json_encode($result).'</return_value></PostSaleV7_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => false])
            ->assertJsonPath('business_central_notice', 'Sale was not saved in POS.')
            ->assertJsonPath('msg', fn ($message) => str_contains($message, $bcMessage)
                && str_contains($message, 'Item '.$attempts[0]['lines'][0]['lineObjectNumber']));
        $this->assertDatabaseCount('bc_sale_submission_guards', 0);
        $this->assertSame(1, \App\Transaction::where('type', 'sell')->count());

        unset($input['products'][0]);
        $input['final_total'] = 15;
        $input['payment'][0]['amount'] = $input['payment'][0]['cash_tendered'] = '15';
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
            ->assertOk()->assertJsonPath('redirect_url', fn ($url) => str_contains($url, '#bc-sale-completed='));
        $this->assertCount(2, $attempts);
        $this->assertCount(1, $attempts[1]['lines']);
        $this->assertSame('GOOD-ITEM', $attempts[1]['lines'][0]['lineObjectNumber']);
        $this->assertSame($attempts[0]['postingKey'], $attempts[1]['postingKey']);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['status' => 'completed']);
    }

    public function test_confirmed_document_validation_error_is_retryable_without_an_item(): void
    {
        $sale = ($this->saleFactory())('GUARD-DOCUMENT-VALIDATION');
        $key = BusinessCentralSaleSubmission::existingSaleKey($sale->business_id, $sale->id);
        Http::fake(['*' => Http::response(
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<PostSaleV7_Result><return_value>'.json_encode([
                'success' => true, 'rejectedBeforePosting' => true, 'postingKey' => $key,
                'errorCode' => 'sale_validation_failed', 'message' => 'The customer is blocked.',
            ]).'</return_value></PostSaleV7_Result></soap:Body></soap:Envelope>',
            200, ['Content-Type' => 'text/xml']
        )]);
        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('The document validation error must be shown.');
        } catch (\App\Exceptions\BusinessCentralResponseException $error) {
            $this->assertSame('The customer is blocked.', $error->bcMessage);
        }
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'failed',
        ]);
    }

    public function test_local_validation_errors_are_specific_and_do_not_hold_pos_or_add_sale(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $util = \Mockery::mock(\App\Utils\ProductUtil::class)->makePartial();
        $util->shouldReceive('calculateInvoiceTotal')->andThrow(
            \Illuminate\Validation\ValidationException::withMessages([
                'products.0.unit_price' => ['Item ITM00038 has an invalid selling price.'],
            ])
        );
        $this->app->instance(\App\Utils\ProductUtil::class, $util);
        Http::fake();
        foreach ([true, false] as $enabled) {
            AdminSetting::first()->update(['business_central_enabled' => $enabled]);
            $this->app->forgetInstance(BusinessCentralSyncService::class);
            foreach ([0, 1] as $direct) {
                $input['is_direct_sale'] = $direct;
                $response = $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input)
                    ->assertOk()->assertJson(['success' => 0, 'msg' => 'Item ITM00038 has an invalid selling price.']);
                $this->assertFalse($response->json('bc_submission_held') ?? false);
                $this->assertDatabaseCount('bc_sale_submission_guards', 0);
            }
        }
        Http::assertNothingSent();
    }

    public function test_saved_sale_can_retry_after_confirmed_pre_post_date_rejection(): void
    {
        $sale = ($this->saleFactory())('GUARD-SAVED-REJECTION');
        $attempts = 0;
        Http::fake(['*' => function ($request) use (&$attempts) {
            $attempts++;
            $xml = new \DOMDocument();
            $xml->loadXML($request->body());
            $payload = json_decode($xml->getElementsByTagName('saleJson')->item(0)->textContent, true);
            $result = $attempts === 1
                ? ['success' => true, 'rejectedBeforePosting' => true, 'postingKey' => $payload['postingKey'],
                    'errorCode' => 'posting_date_not_allowed', 'message' => 'Invalid posting date']
                : ['success' => true, 'id' => 'posted-id', 'number' => 'BC-TEST'];

            return Http::response('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<PostSaleV7_Result><return_value>'.json_encode($result).'</return_value></PostSaleV7_Result>'
                .'</soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']);
        }]);

        try {
            app(BusinessCentralSyncService::class)->syncSale($sale);
            $this->fail('The rejected sale must report the BC error.');
        } catch (\App\Exceptions\BusinessCentralResponseException $error) {
            $this->assertSame('Invalid posting date', $error->bcMessage);
        }
        $this->assertDatabaseHas('business_central_mappings', [
            'entity_type' => 'sale', 'local_id' => $sale->id, 'status' => 'failed',
        ]);
        $this->assertTrue(app(BusinessCentralSyncService::class)->syncSale($sale->fresh()));
        $this->assertSame(2, $attempts);
    }

    public function test_mobile_timeout_stays_held_after_the_outer_transaction_rolls_back(): void
    {
        [$owner, $session, $posInput] = $this->posCheckoutFixture();
        $posInput['staff_note'] = 'mobile_ref:mobile-guard';
        GuardedMobileSaleTestController::$posInput = $posInput;
        $permissions = \Mockery::mock(\App\Services\RuntimePermissions::class);
        $permissions->shouldReceive('ensureCacheKeyPathWritable')->andReturnNull();
        $this->app->instance(\App\Services\RuntimePermissions::class, $permissions);
        Route::middleware('web')->post('/test-guarded-mobile', [GuardedMobileSaleTestController::class, 'store']);
        AdminSetting::first()->update(['business_central_require_sale_sync' => true]);
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('Simulated lost response');
        }]);
        $input = [
            'location_id' => $posInput['location_id'], 'contact_id' => $posInput['contact_id'],
            'status' => 'final', 'client_reference' => 'mobile-guard',
            'items' => [['variation_id' => $posInput['products'][0]['variation_id'], 'quantity' => 1]],
        ];

        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-mobile', $input)
            ->assertStatus(422);
        Cache::flush();
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-mobile', $input)
            ->assertStatus(409)->assertJsonPath('code', 'duplicate_request');
        $this->assertSame(1, $attempts);
        $this->assertDatabaseMissing('transactions', ['invoice_no' => 'GUARD-CHECKOUT']);
        $this->assertDatabaseHas('bc_sale_submission_guards', ['status' => 'held', 'user_id' => $owner->id]);
    }

    public function test_mobile_completed_sale_is_returned_after_idempotency_cache_expires(): void
    {
        [$owner, $session, $posInput] = $this->posCheckoutFixture();
        $posInput['staff_note'] = 'mobile_ref:mobile-completed';
        GuardedMobileSaleTestController::$posInput = $posInput;
        $permissions = \Mockery::mock(\App\Services\RuntimePermissions::class);
        $permissions->shouldReceive('ensureCacheKeyPathWritable')->andReturnNull();
        $this->app->instance(\App\Services\RuntimePermissions::class, $permissions);
        Route::middleware('web')->post('/test-guarded-mobile', [GuardedMobileSaleTestController::class, 'store']);
        Http::fake();
        $input = [
            'location_id' => $posInput['location_id'], 'contact_id' => $posInput['contact_id'],
            'status' => 'final', 'client_reference' => 'mobile-completed',
            'items' => [['variation_id' => $posInput['products'][0]['variation_id'], 'quantity' => 1]],
        ];

        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-mobile', $input)
            ->assertStatus(201);
        Cache::flush();
        $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-mobile', $input)
            ->assertOk();
        $this->assertSame(1, \App\Transaction::where('staff_note', 'mobile_ref:mobile-completed')->count());
    }

    public function test_checkout_validation_does_not_roll_back_the_callers_transaction(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        AdminSetting::first()->update([
            'business_central_pricing_checkout_enabled' => true,
            'business_central_vat_enabled' => false,
        ]);
        $input['status'] = 'draft';
        DB::beginTransaction();
        $level = DB::transactionLevel();
        try {
            $response = $this->actingAs($owner)->withSession($session)->postJson('/test-guarded-pos', $input);
            $response->assertOk()->assertJson(['success' => 0]);
            $this->assertStringContainsString('requires synchronized BC VAT', $response->json('msg'));
            $this->assertSame($level, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }
    }

    public function test_bc_checkout_does_not_allow_replacing_an_existing_sale_line_item(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('direct_sell.access'));
        $sale = \App\Transaction::where('invoice_no', 'GUARD-FIXTURE')->firstOrFail();
        $sale->update(['status' => 'draft', 'is_direct_sale' => true]);
        AdminSetting::first()->update([
            'business_central_pricing_checkout_enabled' => true,
            'business_central_vat_enabled' => true,
        ]);
        $input['status'] = 'draft';
        $input['is_direct_sale'] = 1;
        $input['products'][0]['transaction_sell_lines_id'] = $sale->sell_lines()->firstOrFail()->id;
        $input['products'][0]['variation_id']++;
        Route::middleware('web')->put('/test-priced-line/{id}', [\App\Http\Controllers\SellPosController::class, 'update']);

        $response = $this->actingAs($owner)->withSession($session)->putJson('/test-priced-line/'.$sale->id, $input);
        $response->assertOk()->assertJson(['success' => 0]);
        $this->assertStringContainsString('sale line item changed', $response->json('msg'));
    }

    public function test_bc_priced_draft_finalization_acquires_guard_before_requoting(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('direct_sell.access'));
        $sale = \App\Transaction::where('invoice_no', 'GUARD-FIXTURE')->firstOrFail();
        $sale->update(['status' => 'draft', 'is_direct_sale' => true, 'is_suspend' => false]);
        AdminSetting::first()->update([
            'business_central_pricing_checkout_enabled' => true,
            'business_central_vat_enabled' => true,
        ]);
        $input['is_direct_sale'] = 1;
        $input['products'][0]['transaction_sell_lines_id'] = $sale->sell_lines()->firstOrFail()->id;
        $validator = \Mockery::mock(\App\Services\BusinessCentralCheckoutQuoteService::class);
        $validator->shouldReceive('validate')->once()->andReturnUsing(function () use ($sale) {
            $submission = BusinessCentralSaleSubmission::current();
            $this->assertNotNull($submission);
            $this->assertSame(
                BusinessCentralSaleSubmission::existingSaleKey($sale->business_id, $sale->id),
                $submission->postingKey
            );
            throw new \App\Exceptions\BusinessCentralConfigurationException('Test quote rejected.');
        });
        $this->app->instance(\App\Services\BusinessCentralCheckoutQuoteService::class, $validator);
        Route::middleware('web')->put('/test-priced-draft/{id}', [\App\Http\Controllers\SellPosController::class, 'update']);

        $response = $this->actingAs($owner)->withSession($session)->putJson('/test-priced-draft/'.$sale->id, $input);
        $response->assertOk()->assertJson(['success' => 0]);
        $this->assertStringContainsString('Test quote rejected.', $response->json('msg'));
        $this->assertNull(BusinessCentralSaleSubmission::current());
        $this->assertDatabaseCount('bc_sale_submission_guards', 0);
        $this->assertSame('draft', $sale->fresh()->status);
    }

    public function test_held_bc_priced_draft_is_not_submitted_again(): void
    {
        [$owner, $session, $input] = $this->posCheckoutFixture();
        $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('direct_sell.access'));
        $sale = \App\Transaction::where('invoice_no', 'GUARD-FIXTURE')->firstOrFail();
        $sale->update(['status' => 'draft', 'is_direct_sale' => true, 'is_suspend' => false]);
        AdminSetting::first()->update(['business_central_pricing_checkout_enabled' => true]);
        $key = BusinessCentralSaleSubmission::existingSaleKey($sale->business_id, $sale->id);
        $submission = BusinessCentralSaleSubmission::acquire($key, $sale->business_id, $owner->id, true);
        $submission->markRemoteStarted();
        $submission->finish();
        $input['is_direct_sale'] = 1;
        Route::middleware('web')->put('/test-held-priced-draft/{id}', [\App\Http\Controllers\SellPosController::class, 'update']);

        $this->actingAs($owner)->withSession($session)->putJson('/test-held-priced-draft/'.$sale->id, $input)
            ->assertOk()->assertJson(['success' => 0, 'bc_submission_held' => true]);
        $this->assertSame('draft', $sale->fresh()->status);
        Http::assertNothingSent();
    }

    private function posCheckoutFixture(): array
    {
        $fixture = ($this->saleFactory())('GUARD-FIXTURE');
        $business = \App\Business::findOrFail($fixture->business_id);
        $line = $fixture->sell_lines->first();
        $line->product->update(['enable_stock' => false]);
        $owner = \App\User::findOrFail($business->owner_id);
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
        Route::middleware('web')->post('/test-guarded-pos', [\App\Http\Controllers\SellPosController::class, 'store']);

        return [$owner, [
            'user.business_id' => $business->id, 'user.id' => $owner->id,
            'business.accounting_method' => 'fifo',
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
        ], [
            'status' => 'final', 'invoice_no' => 'GUARD-CHECKOUT',
            'bc_submission_token' => str_repeat('a', 32),
            'contact_id' => $fixture->contact_id, 'location_id' => $fixture->location_id,
            'discount_type' => 'fixed', 'discount_amount' => 0, 'tax_rate_id' => null,
            'final_total' => 15, 'payment_status' => 'paid', 'change_return' => 0,
            'payment' => [['amount' => '15', 'cash_tendered' => '15', 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
            'products' => [[
                'product_id' => $line->product_id, 'variation_id' => $line->variation_id,
                'quantity' => 1, 'unit_price' => 15, 'unit_price_inc_tax' => 15,
                'line_discount_type' => 'fixed', 'line_discount_amount' => 0,
                'item_tax' => 0, 'tax_id' => null, 'enable_stock' => 0,
                'product_type' => 'single', 'product_unit_id' => $line->product->unit_id,
            ]],
        ]];
    }
}

class GuardedMobileSaleTestController extends \App\Http\Controllers\Api\Mobile\SaleController
{
    public static array $posInput = [];

    protected function buildPosInput(\Illuminate\Http\Request $request, array $data)
    {
        return self::$posInput;
    }
}
