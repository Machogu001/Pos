<?php

namespace Tests\Feature;

use App\AdminSetting;
use App\Business;
use App\BusinessCentralMapping;
use App\Contact;
use App\Exceptions\BusinessCentralConfigurationException;
use App\Http\Controllers\BusinessCentralQuoteController;
use App\InvoiceLayout;
use App\InvoiceScheme;
use App\Product;
use App\ProductUnitConversion;
use App\ProductVariation;
use App\Services\BusinessCentralPosQuoteService;
use App\Services\BusinessCentralPriceSnapshotService;
use App\Services\BusinessCentralCheckoutQuoteService;
use App\TaxRate;
use App\Unit;
use App\User;
use App\Variation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

class BusinessCentralPosQuoteServiceTest extends TestCase
{
    use RefreshDatabase;

    private AdminSetting $settings;
    private Business $business;
    private Contact $contact;
    private Variation $variation;
    private Unit $wholesale;
    private array $snapshot;
    private User $owner;
    private int $locationId;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $this->owner = $owner;
        $currency = DB::table('currencies')->insertGetId([
            'country' => 'Kenya', 'currency' => 'Shilling', 'code' => 'KES', 'symbol' => 'KSh',
            'thousand_separator' => ',', 'decimal_separator' => '.',
        ]);
        $this->business = Business::create([
            'name' => 'Test', 'currency_id' => $currency, 'owner_id' => $owner->id,
            'tax_number_1' => 'P000000000A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
        $owner->update(['business_id' => $this->business->id]);
        $layout = InvoiceLayout::create(['name' => 'Default', 'business_id' => $this->business->id]);
        $scheme = InvoiceScheme::create([
            'business_id' => $this->business->id, 'name' => 'Default', 'scheme_type' => 'blank',
            'start_number' => 1, 'invoice_count' => 0, 'total_digits' => 4, 'is_default' => true,
        ]);
        $this->locationId = DB::table('business_locations')->insertGetId([
            'business_id' => $this->business->id, 'name' => 'Branch', 'country' => 'Kenya',
            'state' => 'Nairobi', 'city' => 'Nairobi', 'zip_code' => '00100',
            'invoice_scheme_id' => $scheme->id, 'invoice_layout_id' => $layout->id, 'is_active' => true,
        ]);
        Route::middleware(['web', 'auth'])->post('/test-bc-quote', BusinessCentralQuoteController::class);
        $this->settings = AdminSetting::firstOrFail();
        $this->settings->update([
            'business_central_enabled' => true, 'business_central_business_id' => $this->business->id,
            'business_central_price_snapshot_sync_enabled' => true,
        ]);
        $base = Unit::create([
            'business_id' => $this->business->id, 'actual_name' => 'Pieces', 'short_name' => 'PCS',
            'allow_decimal' => true, 'created_by' => $owner->id,
        ]);
        $this->wholesale = Unit::create([
            'business_id' => $this->business->id, 'actual_name' => 'Wholesale', 'short_name' => 'WHL',
            'allow_decimal' => true, 'created_by' => $owner->id,
        ]);
        $product = Product::create([
            'business_id' => $this->business->id, 'unit_id' => $base->id, 'name' => 'Item',
            'sku' => 'ITEM', 'type' => 'single', 'tax_type' => 'exclusive',
            'barcode_type' => 'C128', 'enable_stock' => true, 'created_by' => $owner->id,
        ]);
        ProductUnitConversion::create([
            'business_id' => $this->business->id, 'product_id' => $product->id,
            'unit_id' => $this->wholesale->id, 'qty_per_base' => 10,
        ]);
        $productVariation = ProductVariation::create(['product_id' => $product->id, 'name' => 'DUMMY', 'is_dummy' => true]);
        $this->variation = Variation::create([
            'product_id' => $product->id, 'product_variation_id' => $productVariation->id, 'name' => 'DUMMY',
            'sub_sku' => 'ITEM', 'default_purchase_price' => 1, 'dpp_inc_tax' => 1,
            'default_sell_price' => 1, 'sell_price_inc_tax' => 1,
        ]);
        $this->contact = Contact::create([
            'business_id' => $this->business->id, 'type' => 'customer', 'name' => 'Customer',
            'mobile' => '-', 'created_by' => $owner->id, 'contact_status' => 'active',
            'contact_id' => 'CUSTOMER', 'custom_field1' => 'OLD',
        ]);
        BusinessCentralMapping::create([
            'business_id' => $this->business->id, 'entity_type' => 'customer', 'local_id' => $this->contact->id,
            'bc_number' => 'C1', 'status' => 'synced',
        ]);
        $this->snapshot = [
            'priceModel' => 'legacy', 'prices' => [], 'syncedAt' => '2026-12-16 12:00:00',
            'customers' => [['number' => 'C1', 'billToCustomerNumber' => '', 'customerPriceGroup' => '', 'allowLineDiscount' => true]],
            'vatConfiguration' => [
                'localCurrencyCode' => 'KES', 'currencies' => [],
                'rounding' => ['currencyCode' => '', 'amountPrecision' => 0.01, 'unitAmountPrecision' => 0.00001,
                    'invoicePrecision' => 0.01, 'invoiceEnabled' => false, 'vatDirection' => 'Nearest', 'invoiceDirection' => 'Nearest'],
                'customers' => [['number' => 'C1', 'businessGroup' => 'LOCAL', 'currencyCode' => '', 'taxAreaCode' => '']],
                'items' => [['number' => 'ITEM', 'productGroup' => 'STD', 'taxGroupCode' => '', 'unitPrice' => 2,
                    'baseUnitOfMeasureCode' => 'PCS', 'priceIncludesVat' => false,
                    'vatBusinessPostingGroupPrice' => '', 'allowInvoiceDiscount' => true]],
                'units' => [['itemNumber' => 'ITEM', 'code' => 'PCS', 'qtyPerUnitOfMeasure' => 1],
                    ['itemNumber' => 'ITEM', 'code' => 'WHL', 'qtyPerUnitOfMeasure' => 10]],
                'setups' => [['businessGroup' => 'LOCAL', 'productGroup' => 'STD', 'rate' => 16,
                    'calculationType' => 'Normal VAT', 'vatIdentifier' => 'VAT16']],
            ],
            'promotions' => ['items' => [['number' => 'ITEM', 'allowBonus' => true]],
                'bonusRules' => [['itemNumber' => 'ITEM', 'entryNumber' => 1, 'minimumQuantity' => 2,
                    'maximumQuantity' => 2, 'bonusQuantity' => 1]], 'giftRules' => []],
        ];
    }

    public function test_pos_ids_are_mapped_to_snapshot_customer_item_and_selected_unit(): void
    {
        $quote = $this->quote([[
            'variation_id' => $this->variation->id, 'unit_id' => $this->wholesale->id, 'quantity' => 2,
        ]]);
        $this->assertSame(20.0, $quote['lines'][0]['unitPrice']);
        $this->assertSame(30.0, $quote['lines'][0]['baseQuantity']);
        $this->assertSame(46.4, $quote['total']);
        $this->assertNull($quote['warning']);
    }

    public function test_quote_warns_when_the_latest_price_sync_failed(): void
    {
        $this->settings->update(['business_central_price_sync_failed' => true]);
        $quote = $this->quote([['variation_id' => $this->variation->id, 'quantity' => 1]]);
        $this->assertStringContainsString('last successful synchronization', $quote['warning']);
    }

    public function test_checkout_quote_validates_price_and_returns_trusted_base_bonus(): void
    {
        $this->service();
        $product = $this->checkoutProduct();
        $product['bc_bonus_quantity'] = 999;
        $result = app(BusinessCentralCheckoutQuoteService::class)->validate(
            $this->settings, $this->business->id, $this->contact->id, '2026-12-16',
            [$product], 46.4, false, false
        );
        $this->assertSame(10.0, $result['pricingLines'][0]['multiplier']);
        $this->assertSame(10.0, $result['pricingLines'][0]['bonusBaseQuantity']);
        $this->assertSame(30.0, $result['quote']['lines'][0]['baseQuantity']);
    }

    public function test_checkout_rejects_gift_rules_until_eligibility_is_connected(): void
    {
        $this->snapshot['promotions']['giftRules'] = [['unsupportedType' => 'itemGift', 'itemNumber' => 'item']];
        $this->service();
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('gift eligibility is not yet available');
        app(BusinessCentralCheckoutQuoteService::class)->validate(
            $this->settings, $this->business->id, $this->contact->id, '2026-12-16',
            [$this->checkoutProduct()], 46.4, false, false
        );
    }

    public function test_checkout_accepts_price_and_bonus_when_gift_rule_is_for_another_item(): void
    {
        $this->snapshot['promotions']['giftRules'] = [['unsupportedType' => 'itemGift', 'itemNumber' => 'OTHER']];
        $this->service();
        $result = app(BusinessCentralCheckoutQuoteService::class)->validate(
            $this->settings, $this->business->id, $this->contact->id, '2026-12-16',
            [$this->checkoutProduct()], 46.4, false, false
        );
        $this->assertFalse($result['quote']['giftEligibilityRequired']);
        $this->assertSame(20.0, $result['quote']['lines'][0]['unitPrice']);
        $this->assertSame(10.0, $result['pricingLines'][0]['bonusBaseQuantity']);
    }

    public function test_checkout_rejects_vat_amounts_that_do_not_match_the_price_snapshot(): void
    {
        $this->service();
        $service = app(BusinessCentralCheckoutQuoteService::class);
        $result = $service->validate(
            $this->settings, $this->business->id, $this->contact->id, '2026-12-16',
            [$this->checkoutProduct()], 46.4, false, false
        );
        $product = [
            'bc_line_net_amount' => 40, 'bc_line_vat_amount' => 6.4,
            'bc_line_total' => 46.4, 'bc_line_discount_amount' => 0,
        ];
        $service->validateVatAmounts($result['quote'], [$product]);
        $product['bc_line_net_amount'] = 39;
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('price and VAT snapshots do not agree');
        $service->validateVatAmounts($result['quote'], [$product]);
    }

    public function test_checkout_quote_rejects_tampered_price_and_total(): void
    {
        $this->service();
        $service = app(BusinessCentralCheckoutQuoteService::class);
        $product = $this->checkoutProduct();
        $product['unit_price'] = 1;
        try {
            $service->validate($this->settings, $this->business->id, $this->contact->id, '2026-12-16', [$product], 46.4, false, false);
            $this->fail('A changed price must be rejected.');
        } catch (BusinessCentralConfigurationException $exception) {
            $this->assertStringContainsString('item price changed', $exception->getMessage());
        }
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('sale total changed');
        $service->validate($this->settings, $this->business->id, $this->contact->id, '2026-12-16', [$this->checkoutProduct()], 46, false, false);
    }

    public function test_checkout_quote_requires_permission_for_manual_price(): void
    {
        $this->service();
        $product = $this->checkoutProduct();
        $product['bc_manual_price'] = 1;
        $product['unit_price'] = 10;
        $service = app(BusinessCentralCheckoutQuoteService::class);
        try {
            $service->validate($this->settings, $this->business->id, $this->contact->id, '2026-12-16', [$product], 23.2, false, false);
            $this->fail('An unauthorized price edit must be rejected.');
        } catch (BusinessCentralConfigurationException $exception) {
            $this->assertStringContainsString('not allowed to edit', $exception->getMessage());
        }
        $result = $service->validate($this->settings, $this->business->id, $this->contact->id, '2026-12-16', [$product], 23.2, true, false);
        $this->assertSame(10.0, $result['quote']['lines'][0]['unitPrice']);
    }

    public function test_checkout_quote_rejects_changed_product_or_unit_multiplier(): void
    {
        $this->service();
        $service = app(BusinessCentralCheckoutQuoteService::class);
        $product = $this->checkoutProduct();
        $product['product_id']++;
        try {
            $service->validate($this->settings, $this->business->id, $this->contact->id, '2026-12-16', [$product], 46.4, false, false);
            $this->fail('A mismatched product must be rejected.');
        } catch (BusinessCentralConfigurationException $exception) {
            $this->assertStringContainsString('sale item changed', $exception->getMessage());
        }
        $product = $this->checkoutProduct();
        $product['base_unit_multiplier'] = 1;
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('unit conversion changed');
        $service->validate($this->settings, $this->business->id, $this->contact->id, '2026-12-16', [$product], 46.4, false, false);
    }

    public function test_checkout_quote_rejects_untrusted_automatic_discount(): void
    {
        $this->service();
        $product = $this->checkoutProduct();
        $product['line_discount_type'] = 'percentage';
        $product['line_discount_amount'] = 10;
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('authorized manual edit');
        app(BusinessCentralCheckoutQuoteService::class)->validate(
            $this->settings, $this->business->id, $this->contact->id, '2026-12-16',
            [$product], 41.76, false, true
        );
    }

    public function test_checkout_quote_rejects_quantities_that_pos_would_round(): void
    {
        $this->service();
        $product = $this->checkoutProduct();
        $product['quantity'] = 0.000001;
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('BC item ITEM quantity cannot be represented in POS stock units (quantity: '.(string) $product['quantity'].', unit: WHL, conversion: 10, bonus: 0)');
        app(BusinessCentralCheckoutQuoteService::class)->validate(
            $this->settings, $this->business->id, $this->contact->id, '2026-12-16',
            [$product], 0, false, false
        );
    }

    public function test_checkout_quote_identifies_unrepresentable_bonus_quantity(): void
    {
        $this->snapshot['promotions']['bonusRules'][0]['bonusQuantity'] = 0.000001;
        $this->service();
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('quantity: 2, unit: WHL, conversion: 10, bonus: '.(string) 0.000001);
        app(BusinessCentralCheckoutQuoteService::class)->validate(
            $this->settings, $this->business->id, $this->contact->id, '2026-12-16',
            [$this->checkoutProduct()], 46.4, false, false
        );
    }

    public function test_changed_local_conversion_is_not_used_with_the_old_snapshot(): void
    {
        ProductUnitConversion::where('product_id', $this->variation->product_id)->update(['qty_per_base' => 12]);
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('unit conversion for item ITEM changed');
        $this->quote([['variation_id' => $this->variation->id, 'unit_id' => $this->wholesale->id, 'quantity' => 2]]);
    }

    public function test_an_unrelated_unit_cannot_be_submitted_for_an_item(): void
    {
        ProductUnitConversion::where('product_id', $this->variation->product_id)->delete();
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('unit is not available');
        $this->quote([['variation_id' => $this->variation->id, 'unit_id' => $this->wholesale->id, 'quantity' => 2]]);
    }

    public function test_invalid_unit_conversion_does_not_fall_back_to_one(): void
    {
        ProductUnitConversion::where('product_id', $this->variation->product_id)->update(['qty_per_base' => 0]);
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('unit conversion is invalid');
        $this->quote([['variation_id' => $this->variation->id, 'unit_id' => $this->wholesale->id, 'quantity' => 2]]);
    }

    public function test_a_customer_outside_the_business_is_rejected(): void
    {
        $this->contact->update(['business_id' => $this->otherBusiness()->id]);
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('customer was not found in this business');
        $this->service()->quote($this->settings, $this->business->id, $this->contact->id, '2026-12-16', []);
    }

    public function test_disabled_price_sync_does_not_use_an_old_snapshot(): void
    {
        $this->settings->update(['business_central_price_snapshot_sync_enabled' => false]);
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('price synchronization is disabled');
        $this->quote([['variation_id' => $this->variation->id, 'quantity' => 1]]);
    }

    public function test_an_item_outside_the_business_is_rejected(): void
    {
        $this->variation->product->update(['business_id' => $this->otherBusiness()->id]);
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('item was not found in this business');
        $this->quote([['variation_id' => $this->variation->id, 'quantity' => 1]]);
    }

    public function test_web_checkout_uses_the_web_quote_endpoint(): void
    {
        $this->settings->update(['business_central_pricing_checkout_enabled' => true]);
        session(['user.business_id' => $this->business->id]);

        $html = view('sale_pos.partials.bc_pricing_checkout')->render();

        $this->assertStringContainsString('data-url="'.url('/sells/pos/bc-price-quote').'"', $html);
    }

    public function test_quote_endpoint_requires_sale_and_location_permissions(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('http://localhost/test-bc-quote', $this->requestData())->assertForbidden();
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        $this->postJson('http://localhost/test-bc-quote', $this->requestData())->assertForbidden();
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        $this->service();
        $invalidLocation = $this->requestData();
        $invalidLocation['location_id'] += 999;
        $this->postJson('http://localhost/test-bc-quote', $invalidLocation)->assertForbidden();
        $this->postJson('http://localhost/test-bc-quote', $this->requestData())
            ->assertOk()->assertJsonPath('data.lines.0.baseQuantity', 30)
            ->assertJsonPath('data.total', 46.4)->assertJsonPath('data.checkoutReady', false);
    }

    public function test_quote_endpoint_is_checkout_ready_only_with_guarded_vat_configuration(): void
    {
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        $this->actingAs($this->owner);
        $this->snapshot['promotions']['giftRules'] = [['unsupportedType' => 'itemGift', 'itemNumber' => 'OTHER']];
        $this->service();

        $tax = TaxRate::create([
            'business_id' => $this->business->id, 'name' => 'VAT 16%', 'amount' => 16,
            'is_tax_group' => 0, 'for_tax_group' => 0, 'created_by' => $this->owner->id,
        ]);
        $this->settings->update([
            'business_central_company_id' => 'TEST',
            'business_central_pricing_checkout_enabled' => true,
            'business_central_vat_enabled' => true,
            'business_central_sales_codeunit_url' => 'https://example.test/guarded-sales',
            'business_central_vat_configuration' => [
                'businessId' => $this->business->id,
                'companyId' => 'TEST',
                'customers' => [[
                    'number' => 'C1', 'businessGroup' => 'LOCAL', 'currencyCode' => '', 'taxAreaCode' => '',
                ]],
                'items' => [[
                    'number' => 'ITEM', 'productGroup' => 'STD', 'taxGroupCode' => '',
                ]],
                'setups' => [[
                    'businessGroup' => 'LOCAL', 'productGroup' => 'STD', 'rate' => 16,
                    'calculationType' => 'Normal VAT', 'vatIdentifier' => 'VAT16', 'taxId' => $tax->id,
                ]],
            ],
        ]);

        $this->postJson('http://localhost/test-bc-quote', $this->requestData())
            ->assertOk()
            ->assertJsonPath('data.checkoutReady', true)
            ->assertJsonPath('data.lines.0.taxId', $tax->id);

        $this->snapshot['promotions']['giftRules'] = [['unsupportedType' => 'itemGift', 'itemNumber' => 'ITEM']];
        $this->service();
        $this->postJson('http://localhost/test-bc-quote', $this->requestData())
            ->assertOk()->assertJsonPath('data.checkoutReady', false)
            ->assertJsonPath('data.checkoutBlockReason', 'BC gift eligibility is not yet available for checkout for this sale. Contact an administrator.');
    }

    public function test_quote_endpoint_reports_disabled_sync_and_invalid_input(): void
    {
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        $this->actingAs($this->owner);
        $this->settings->update(['business_central_price_snapshot_sync_enabled' => false]);
        $this->postJson('http://localhost/test-bc-quote', $this->requestData())
            ->assertUnprocessable()->assertJsonPath('message', 'Business Central price synchronization is disabled.');
        $invalid = $this->requestData();
        $invalid['items'][0]['quantity'] = 0;
        $this->postJson('http://localhost/test-bc-quote', $invalid)->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
    }

    public function test_manual_price_quote_requires_price_edit_permission(): void
    {
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        $this->actingAs($this->owner);
        $data = $this->requestData();
        $data['items'][0]['unit_price_override'] = 10;

        $this->postJson('http://localhost/test-bc-quote', $data)->assertForbidden();
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('edit_product_price_from_pos_screen'));
        $this->service();
        $this->postJson('http://localhost/test-bc-quote', $data)->assertOk()
            ->assertJsonPath('data.lines.0.calculatedUnitPrice', 20)
            ->assertJsonPath('data.lines.0.unitPrice', 10)
            ->assertJsonPath('data.lines.0.manualPrice', true)
            ->assertJsonPath('data.lines.0.multiplier', 10)
            ->assertJsonPath('data.total', 23.2)
            ->assertJsonPath('data.checkoutReady', false);
    }

    public function test_mobile_quote_route_uses_the_same_service(): void
    {
        $this->owner->update(['status' => 'active', 'allow_login' => 1]);
        $this->business->update(['is_active' => 1]);
        $this->contact->update(['is_default' => 1]);
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        $this->service();
        $data = $this->requestData();
        $data['contact_id'] = null;
        $this->actingAs($this->owner, 'api')
            ->postJson('http://localhost/api/mobile/v1/sales/bc-price-quote', $data)
            ->assertOk()->assertJsonPath('data.total', 46.4)->assertJsonPath('data.checkoutReady', false);
    }

    public function test_line_discount_quote_requires_discount_permission(): void
    {
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        $this->actingAs($this->owner);
        $data = $this->requestData();
        $data['items'][0]['line_discount_percent'] = 10;

        $this->postJson('http://localhost/test-bc-quote', $data)->assertForbidden();
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('edit_product_discount_from_pos_screen'));
        $this->service();
        $this->postJson('http://localhost/test-bc-quote', $data)->assertOk()
            ->assertJsonPath('data.lines.0.lineDiscountPercent', 10)
            ->assertJsonPath('data.total', 41.76)
            ->assertJsonPath('data.checkoutReady', false);
    }

    public function test_missing_snapshot_is_reported_instead_of_falling_back(): void
    {
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sell.create'));
        $this->owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('access_all_locations'));
        $snapshots = Mockery::mock(BusinessCentralPriceSnapshotService::class);
        $snapshots->shouldReceive('current')->once()->andThrow(new \RuntimeException('Synchronize Business Central sales prices before selling.'));
        $this->app->instance(BusinessCentralPriceSnapshotService::class, $snapshots);
        $this->actingAs($this->owner)
            ->postJson('http://localhost/test-bc-quote', $this->requestData())
            ->assertUnprocessable()->assertJsonPath('message', 'Synchronize Business Central sales prices before selling.');
    }

    private function requestData(): array
    {
        return [
            'location_id' => $this->locationId, 'contact_id' => $this->contact->id, 'date' => '2026-12-16',
            'items' => [['variation_id' => $this->variation->id, 'unit_id' => $this->wholesale->id, 'quantity' => 2]],
        ];
    }

    private function checkoutProduct(): array
    {
        return [
            'product_id' => $this->variation->product_id,
            'variation_id' => $this->variation->id,
            'product_unit_id' => $this->variation->product->unit_id,
            'sub_unit_id' => $this->wholesale->id,
            'base_unit_multiplier' => 10,
            'product_type' => 'single', 'enable_stock' => 1,
            'quantity' => 2, 'unit_price' => 20, 'line_discount_amount' => 0,
        ];
    }

    private function quote(array $items): array
    {
        return $this->service()->quote($this->settings, $this->business->id, $this->contact->id, '2026-12-16', $items);
    }

    private function service(): BusinessCentralPosQuoteService
    {
        $snapshots = Mockery::mock(BusinessCentralPriceSnapshotService::class);
        $snapshots->shouldReceive('current')->zeroOrMoreTimes()->andReturn($this->snapshot);
        $this->app->instance(BusinessCentralPriceSnapshotService::class, $snapshots);

        return $this->app->make(BusinessCentralPosQuoteService::class);
    }

    private function otherBusiness(): Business
    {
        return Business::create([
            'name' => 'Other', 'currency_id' => $this->business->currency_id, 'owner_id' => $this->business->owner_id,
            'tax_number_1' => 'P000000001A', 'tax_label_1' => 'PIN',
            'stop_selling_before' => 0, 'weighing_scale_setting' => '{}',
        ]);
    }
}
