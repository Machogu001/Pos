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
        $productUtil->shouldReceive('getDetailsFromVariation')->andReturn((object) [
            'product_id' => $product->id,
            'variation_id' => $line->variation_id,
            'unit_id' => $baseUnit->id,
            'unit' => $baseUnit->short_name,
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
        ]);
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

        $pos = $this->getJson($url.'?'.http_build_query([
            'product_row' => 0,
            'is_direct_sell' => 'false',
            'default_sale_unit_page' => 'pos',
        ]))->assertOk()->json('html_content');
        $this->assertMatchesRegularExpression('/<option value="'.$baseUnit->id.'"[^>]*selected/', $pos);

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
            'pos_settings' => [],
            'custom_labels' => [],
            'common_settings' => ['enable_product_warranty' => 1],
        ])->assertSessionHas('status.success', 1);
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
