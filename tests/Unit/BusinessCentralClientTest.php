<?php

namespace Tests\Unit;

use App\AdminSetting;
use App\Services\BusinessCentralClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BusinessCentralClientTest extends TestCase
{
    public function test_it_reads_all_item_promotion_pages(): void
    {
        $base = 'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)';
        Http::fake([
            $base.'/posItemPromotions?*' => Http::response([
                'value' => [['number' => 'ITEM1', 'allowBonus' => true, 'gift' => false]],
                '@odata.nextLink' => $base.'/next-item-promotions',
            ]),
            $base.'/next-item-promotions' => Http::response([
                'value' => [['number' => 'GIFT1', 'allowBonus' => false, 'gift' => true]],
            ]),
        ]);

        $items = (new BusinessCentralClient($this->settings()))->itemPromotions();
        $this->assertSame(['ITEM1', 'GIFT1'], array_column($items, 'number'));
        Http::assertSentCount(2);
    }

    public function test_it_reads_all_extended_price_list_pages(): void
    {
        $base = 'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)';
        Http::fake([
            $base.'/posPriceListLines?*' => Http::response([
                'value' => [['assetNumber' => 'ITEM1']],
                '@odata.nextLink' => $base.'/next-price-list-lines',
            ]),
            $base.'/next-price-list-lines' => Http::response(['value' => [['assetNumber' => 'ITEM2']]]),
        ]);

        $this->assertSame(['ITEM1', 'ITEM2'], array_column((new BusinessCentralClient($this->settings()))->priceListLines(), 'assetNumber'));
        Http::assertSentCount(2);
    }

    public function test_incomplete_extended_price_list_is_not_treated_as_a_complete_snapshot(): void
    {
        $base = 'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)';
        Http::fake([
            $base.'/posPriceListLines?*' => Http::response([
                'value' => [['assetNumber' => 'ITEM1']],
                '@odata.nextLink' => $base.'/next-price-list-lines',
            ]),
            $base.'/next-price-list-lines' => Http::response(['value' => null]),
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid JSON collection');
        (new BusinessCentralClient($this->settings()))->priceListLines();
    }

    public function test_it_reads_the_bc_pricing_engine_capability(): void
    {
        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration';
        Http::fake([
            $settings->business_central_sales_codeunit_url => Http::response(
                '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<GetPricingCapabilities_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"companyId":"company-id","extendedPriceCalculation":true}</return_value>'
                .'</GetPricingCapabilities_Result></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $this->assertSame(
            ['success' => true, 'companyId' => 'company-id', 'extendedPriceCalculation' => true],
            (new BusinessCentralClient($settings))->pricingCapabilities()
        );
    }

    public function test_it_reads_optional_bc_promotion_setup(): void
    {
        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration';
        Http::fake([
            $settings->business_central_sales_codeunit_url => Http::response(
                '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<GetPromotionConfiguration_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"hasBonusTable":false,"bonusRules":[],"hasGiftTable":false,"giftRules":[]}</return_value>'
                .'</GetPromotionConfiguration_Result></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);
        $this->assertSame(
            ['success' => true, 'hasBonusTable' => false, 'bonusRules' => [], 'hasGiftTable' => false, 'giftRules' => []],
            (new BusinessCentralClient($settings))->promotionConfiguration()
        );
    }

    public function test_malformed_empty_soap_collections_are_not_treated_as_empty_setup(): void
    {
        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration';
        $prefix = '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><result><return_value>';
        $suffix = '</return_value></result></soap:Body></soap:Envelope>';
        Http::fake([
            $settings->business_central_sales_codeunit_url => Http::sequence()
                ->push($prefix.'{"success":true,"bonusRules":[],"giftRules":{}}'.$suffix, 200, ['Content-Type' => 'text/xml'])
                ->push($prefix.'{"success":true,"items":{},"customers":[],"setups":[],"currencies":[]}'.$suffix, 200, ['Content-Type' => 'text/xml']),
        ]);
        $client = new BusinessCentralClient($settings);
        foreach (['promotionConfiguration' => 'giftRules', 'vatConfiguration' => 'items'] as $method => $field) {
            try {
                $client->{$method}();
                $this->fail('A JSON object must not be accepted as an empty collection.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('invalid '.$field.' collection', $exception->getMessage());
            }
        }
    }

    public function test_it_reads_all_sales_price_pages_and_customer_pricing_context(): void
    {
        $base = 'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)';
        Http::fake([
            $base.'/posSalesPrices?*' => Http::response([
                'value' => [['itemNumber' => 'ITEM1', 'salesTypeValue' => 0, 'salesCode' => 'C1']],
                '@odata.nextLink' => $base.'/next-prices',
            ]),
            $base.'/next-prices' => Http::response([
                'value' => [['itemNumber' => 'ITEM2', 'salesTypeValue' => 2, 'salesCode' => '']],
            ]),
            $base.'/posCustomerLocations?*' => Http::response([
                'value' => [['number' => 'C1', 'customerPriceGroup' => 'RETAIL', 'billToCustomerNumber' => 'C2']],
            ]),
        ]);
        $client = new BusinessCentralClient($this->settings());

        $this->assertSame(['ITEM1', 'ITEM2'], array_column($client->salesPrices(), 'itemNumber'));
        $this->assertSame('C2', $client->customerPriceContexts()[0]['billToCustomerNumber']);
        Http::assertSentCount(3);
    }

    public function test_incomplete_or_invalid_price_pages_are_not_treated_as_an_empty_list(): void
    {
        $base = 'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)';
        Http::fake([
            $base.'/posSalesPrices?*' => Http::response([
                'value' => [['itemNumber' => 'ITEM1']],
                '@odata.nextLink' => $base.'/next-prices',
            ]),
            $base.'/next-prices' => Http::response(['value' => null]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid JSON collection');
        (new BusinessCentralClient($this->settings()))->salesPrices();
    }

    public function test_empty_price_list_is_valid_but_a_malformed_next_link_is_not(): void
    {
        Http::fake([
            '*posSalesPrices*' => Http::sequence()
                ->push(['value' => []])
                ->push(['value' => [], '@odata.nextLink' => []]),
        ]);
        $client = new BusinessCentralClient($this->settings());

        $this->assertSame([], $client->salesPrices());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid next page link');
        $client->salesPrices();
    }

    public function test_a_price_collection_must_be_a_json_array(): void
    {
        Http::fake(['*posSalesPrices*' => Http::response(['value' => ['itemNumber' => 'ITEM1']])]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid JSON collection');
        (new BusinessCentralClient($this->settings()))->salesPrices();
    }

    public function test_an_empty_json_object_is_not_an_empty_price_list(): void
    {
        Http::fake(['*posSalesPrices*' => Http::response(['value' => (object) []])]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid JSON collection');
        (new BusinessCentralClient($this->settings()))->salesPrices();
    }

    public function test_invoice_ledger_query_escapes_customer_and_invoice_numbers_and_does_not_filter_out_closed_entries(): void
    {
        Http::fake(['*posCustomerInvoiceLedgers*' => Http::response(['value' => []])]);
        (new BusinessCentralClient($this->settings()))->customerInvoiceLedger("C'1", "INV'1");
        Http::assertSent(function ($request) {
            $query = [];
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['$filter'] === "customerNumber eq 'C''1' and documentNumber eq 'INV''1'"
                && $query['$select'] === 'customerNumber,documentNumber,amount,remainingAmount,open';
        });
    }

    public function test_it_downloads_a_sales_invoice_pdf_from_the_bc_media_link(): void
    {
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/salesInvoices(invoice-id)/pdfDocument' => Http::response([
                'value' => [[
                    'id' => 'invoice-id',
                    'pdfDocumentContent@odata.mediaReadLink' => 'https://bc.test/media/invoice-id',
                ]],
            ]),
            'https://bc.test/media/invoice-id' => Http::response(
                '%PDF-1.4 test invoice',
                200,
                ['Content-Type' => 'application/pdf']
            ),
        ]);

        $pdf = (new BusinessCentralClient($this->settings()))->salesInvoicePdf('{invoice-id}');

        $this->assertStringStartsWith('%PDF-', $pdf);
        Http::assertSent(fn ($request) => $request->url() === 'https://bc.test/media/invoice-id');
    }

    public function test_it_loads_companies_without_requiring_a_company_id(): void
    {
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies*' => Http::response([
                'value' => [[
                    'id' => 'company-id',
                    'name' => 'CRONUS',
                    'displayName' => 'CRONUS Kenya Ltd',
                ]],
            ]),
        ]);

        $settings = $this->settings();
        $settings->business_central_company_id = null;
        $companies = (new BusinessCentralClient($settings))->companies();

        $this->assertSame('company-id', $companies[0]['id']);
        $this->assertSame('CRONUS Kenya Ltd', $companies[0]['displayName']);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://bc.test/BC240/api/v2.0/companies?%24select=id%2Cname%2CdisplayName'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('pos-user:secret'));
        });
    }

    public function test_it_uses_the_configured_company_and_basic_authentication(): void
    {
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => Http::response([
                'value' => [['id' => 'item-id', 'number' => '1000']],
            ]),
        ]);

        $client = new BusinessCentralClient($this->settings());
        $items = $client->getCollection('items', ['$select' => 'id,number']);

        $this->assertSame('1000', $items[0]['number']);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://bc.test/BC240/api/v2.0/companies(company-id)/items?%24select=id%2Cnumber'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('pos-user:secret'));
        });
    }

    public function test_inventory_request_filters_the_configured_bc_location(): void
    {
        Http::fake([
            'https://bc.test/custom/companies(company-id)/posInventoryEntries*' => Http::response([
                'value' => [],
            ]),
        ]);

        $settings = $this->settings();
        $settings->business_central_inventory_url = 'https://bc.test/custom/companies({company_id})/posInventoryEntries';
        $settings->business_central_location_code = 'MAIN';

        (new BusinessCentralClient($settings))->inventory();

        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), 'https://bc.test/custom/companies(company-id)/posInventoryEntries?')
                && str_contains(urldecode($request->url()), "\$filter=locationCode eq 'MAIN' and remainingQuantity ne 0");
        });
    }

    public function test_salespeople_uses_the_configured_odata_collection(): void
    {
        Http::fake([
            "https://bc.test/BC240/ODataV4/Company('TEST')/SalespeoplePurchasers" => Http::response([
                'value' => [['Code' => 'SP001', 'Name' => 'Jane Seller']],
            ]),
        ]);

        $settings = $this->settings();
        $settings->business_central_salespeople_url = "https://bc.test/BC240/ODataV4/Company('TEST')/SalespeoplePurchasers";

        $rows = (new BusinessCentralClient($settings))->salespeople();

        $this->assertSame('SP001', $rows[0]['Code']);
        Http::assertSent(fn ($request) => $request->url() === $settings->business_central_salespeople_url);
    }

    public function test_it_posts_a_sale_through_the_configured_soap_codeunit(): void
    {
        Http::fake([
            'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<?xml version="1.0" encoding="utf-8"?>'
                .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
                .'<soap:Body><PostSaleV4_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"id":"posted-id","number":"INV-1"}</return_value>'
                .'</PostSaleV4_Result></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration';
        $client = new BusinessCentralClient($settings);

        $result = $client->postSale([
            'externalDocumentNumber' => 'SNV0003',
            'customerNumber' => 'CUS003018',
            'postingDate' => '2026-11-13',
            'salespersonCode' => 'SHERRY',
            'locationCode' => 'HQ',
            'lines' => [[
                'lineObjectNumber' => 'ITM00038',
                'unitOfMeasureCode' => 'PCS',
                'quantity' => 1,
                'unitPrice' => 6.05,
            ]],
        ]);

        $this->assertSame('INV-1', $result['number']);
        Http::assertSent(function ($request) {
            return $request->hasHeader(
                'SOAPAction',
                'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:PostSaleV4'
            )
                && str_contains($request->body(), '<saleJson>')
                && str_contains($request->body(), '"locationCode":"HQ"')
                && str_contains($request->body(), '"unitOfMeasureCode":"PCS"')
                && str_contains($request->body(), '"unitPrice":6.05');
        });
    }

    public function test_branch_routing_uses_the_versioned_sales_operation(): void
    {
        Http::fake([
            'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<?xml version="1.0" encoding="utf-8"?>'
                .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
                .'<soap:Body><PostSaleV5_Result xmlns="urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration">'
                .'<return_value>{"success":true,"id":"posted-id","number":"INV-1"}</return_value>'
                .'</PostSaleV5_Result></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);
        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration';

        $result = (new BusinessCentralClient($settings))->postSale(['locationCode' => 'HQ'], true);

        $this->assertSame('INV-1', $result['number']);
        Http::assertSent(fn ($request) => $request->hasHeader(
            'SOAPAction',
            'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:PostSaleV5'
        ));
    }

    public function test_bonus_sales_use_the_guarded_bonus_posting_operation(): void
    {
        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration';
        Http::fake([
            $settings->business_central_sales_codeunit_url => Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<return_value>{"success":true,"id":"posted-id","number":"INV-1"}</return_value>'
                .'</soap:Body></soap:Envelope>', 200
            ),
        ]);
        $client = new BusinessCentralClient($settings);
        $client->postSale(['lines' => [['quantity' => 5]]], true, true);
        Http::assertSent(fn ($request) => $request->hasHeader(
            'SOAPAction', 'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:PostSaleV7'
        ));
        $payload = ['lines' => [['quantity' => 5, 'bonusQuantity' => 1]]];
        $client->postSale($payload, true, true);
        Http::assertSent(fn ($request) => $request->hasHeader(
            'SOAPAction', 'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:PostSaleV8'
        ) && str_contains($request->body(), '"bonusQuantity":1'));
        $client->postSale(['lines' => [['quantity' => 5, 'expectedQtyPerUnit' => 10]]], true, true);
        Http::assertSent(fn ($request) => $request->hasHeader(
            'SOAPAction', 'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:PostSaleV8'
        ) && str_contains($request->body(), '"expectedQtyPerUnit":10'));
        $client->postSale(['lines' => [['quantity' => 5, 'expectedBaseQuantity' => 50]]], true, true);
        Http::assertSent(fn ($request) => $request->hasHeader(
            'SOAPAction', 'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:PostSaleV8'
        ) && str_contains($request->body(), '"expectedBaseQuantity":50'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('bonus sales require guarded posting');
        $client->postSale($payload);
    }

    public function test_expected_base_quantity_requires_guarded_posting(): void
    {
        $client = new BusinessCentralClient($this->settings());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('priced sales require guarded posting');
        $client->postSale(['lines' => [['quantity' => 5, 'expectedBaseQuantity' => 50]]]);
    }

    public function test_bc_errors_preserve_full_messages_from_soap_and_json_responses(): void
    {
        $message = str_repeat('Check the posting setup for this item. ', 45)
            ."\nField <Item No.> must match A&B. Exact BC error ends here.";
        $escaped = htmlspecialchars($message, ENT_XML1);
        $responses = [
            ['<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><soap:Fault><faultstring>'.$escaped.'</faultstring></soap:Fault></soap:Body></soap:Envelope>', 500],
            ['<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body><s:Fault><s:Reason><s:Text xml:lang="en">'.$escaped.'</s:Text></s:Reason></s:Fault></s:Body></s:Envelope>', 500],
            ['<Envelope><Body><return_value>'.htmlspecialchars(json_encode(['success' => false, 'message' => $message]), ENT_XML1).'</return_value></Body></Envelope>', 200],
            ['<Envelope><Body><return_value>'.htmlspecialchars(json_encode(['success' => false, 'error' => ['message' => ['value' => $message]]]), ENT_XML1).'</return_value></Body></Envelope>', 200],
            [json_encode(['error' => ['message' => ['value' => $message]]]), 500],
            [$message, 503],
        ];
        $sequence = Http::fakeSequence();
        foreach ($responses as [$body, $status]) {
            $sequence->push($body, $status);
        }
        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/Codeunit/Sales';
        $client = new BusinessCentralClient($settings);
        foreach ($responses as $index => [$body, $status]) {
            try {
                $client->postSale([]);
                $this->fail('A BC error response must not succeed.');
            } catch (\RuntimeException $e) {
                $prefix = 'Business Central could not post POS sale'
                    .($index >= 4 ? ' (HTTP '.$status.')' : '').': ';
                $this->assertSame($prefix.$message, $e->getMessage());
                $wrapped = new \App\Exceptions\BusinessCentralSaleSyncFailed('POS sale failed: '.$e->getMessage(), 0, $e);
                $this->assertSame($message, \App\Exceptions\BusinessCentralResponseException::messageForUser($wrapped));
            }
        }
        Http::assertSentCount(count($responses));
    }

    public function test_rest_errors_preserve_localized_bc_messages_without_truncation(): void
    {
        $message = str_repeat('The customer posting group is not configured. ', 35).'<Customer Posting Group>';
        Http::fake(fn () => Http::response(['error' => ['message' => ['lang' => 'en', 'value' => $message]]], 400));
        try {
            (new BusinessCentralClient($this->settings()))->getCollection('items');
            $this->fail('BC API failures must surface the BC error.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('Business Central could not ', $e->getMessage());
            $this->assertStringEndsWith($message, $e->getMessage());
            $this->assertStringContainsString('(HTTP 400)', $e->getMessage());
        }
    }

    public function test_malformed_codeunit_results_identify_bc_instead_of_a_generic_json_error(): void
    {
        Http::fake(fn () => Http::response('<Envelope><Body><return_value>{invalid</return_value></Body></Envelope>'));
        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/Codeunit/Sales';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Business Central returned invalid result JSON while attempting to post POS sale.');
        (new BusinessCentralClient($settings))->postSale([]);
    }

    public function test_branch_routing_does_not_retry_with_an_older_codeunit_operation(): void
    {
        Http::fake([
            'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration' => Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
                .'<soap:Fault><faultstring>Unknown operation PostSaleV5</faultstring></soap:Fault>'
                .'</soap:Body></soap:Envelope>',
                500,
                ['Content-Type' => 'text/xml']
            ),
        ]);
        $settings = $this->settings();
        $settings->business_central_sales_codeunit_url = 'https://bc.test/BC240/WS/TEST/Codeunit/BreMacPOSSalesIntegration';
        try {
            (new BusinessCentralClient($settings))->postSale(['locationCode' => 'HQ'], true);
            $this->fail('The old codeunit must not be used as a fallback.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Unknown operation PostSaleV5', $exception->getMessage());
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader(
            'SOAPAction',
            'urn:microsoft-dynamics-schemas/codeunit/BreMacPOSSalesIntegration:PostSaleV5'
        ));
    }

    public function test_it_resolves_item_units_from_the_custom_api_when_inventory_uses_odata(): void
    {
        Http::fake([
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posItemUnits*' => Http::response([
                'value' => [[
                    'itemNumber' => 'ITM00038',
                    'code' => 'WHL',
                    'qtyPerUnitOfMeasure' => 100,
                ]],
            ]),
        ]);

        $settings = $this->settings();
        $settings->business_central_inventory_url =
            "https://bc.test/BC240/ODataV4/Company('TEST')/BreMacPOSInventoryEntries";

        $rows = (new BusinessCentralClient($settings))->itemUnits();

        $this->assertSame('WHL', $rows[0]['code']);
        Http::assertSent(fn ($request) => str_starts_with(
            $request->url(),
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posItemUnits'
        ));
    }

    public function test_it_loads_location_branch_dimensions_from_the_custom_api(): void
    {
        Http::fake([
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posLocations*' => Http::response([
                'value' => [
                    ['id' => 'location-1', 'code' => 'HQ', 'name' => 'Head office', 'branchCode' => 'NAIROBI'],
                    ['id' => 'location-2', 'code' => 'STORE', 'name' => 'Store', 'branchCode' => ''],
                ],
            ]),
        ]);

        $rows = (new BusinessCentralClient($this->settings()))->locationsWithBranchDimensions();

        $this->assertSame('NAIROBI', $rows[0]['branchCode']);
        $this->assertSame('', $rows[1]['branchCode']);
        Http::assertSent(fn ($request) => str_contains(
            urldecode($request->url()),
            '/posLocations?$select=id,code,name,branchCode'
        ));
    }

    public function test_salespeople_prefer_the_custom_api_when_no_odata_url_is_configured(): void
    {
        Http::fake([
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posSalespeople*' => Http::response([
                'value' => [['code' => 'SP001', 'displayName' => 'Jane Seller', 'blocked' => false]],
            ]),
        ]);

        $rows = (new BusinessCentralClient($this->settings()))->salespeople();
        $this->assertSame('SP001', $rows[0]['code']);
        Http::assertSent(fn ($request) => str_starts_with(
            $request->url(),
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posSalespeople'
        ));
    }

    public function test_salespeople_fall_back_to_v2_when_the_custom_api_is_missing(): void
    {
        // Older extensions without posSalespeople keep the v2.0 fallback.
        Http::fake([
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posSalespeople*' => Http::response('Not Found', 404),
            'https://bc.test/BC240/api/v2.0/companies(company-id)/salespeoplePurchasers*' => Http::response([
                'value' => [['code' => 'SP002', 'displayName' => 'John Seller', 'blocked' => false]],
            ]),
        ]);

        $rows = (new BusinessCentralClient($this->settings()))->salespeople();
        $this->assertSame('SP002', $rows[0]['code']);
    }

    public function test_it_reresolves_a_stale_company_guid_by_name_and_retries(): void
    {
        Http::fake([
            'https://bc.test/BC240/api/v2.0/companies(company-id)/items*' => Http::response([
                'error' => ['code' => 'BadRequest_NotFound', 'message' => 'The specified company ID, company-id, does not exist.'],
            ], 404),
            'https://bc.test/BC240/api/v2.0/companies(new-company-id)/items*' => Http::response([
                'value' => [['number' => 'ITM00038']],
            ]),
            'https://bc.test/BC240/api/v2.0/companies?*' => Http::response([
                'value' => [['id' => 'new-company-id', 'name' => 'TEST', 'displayName' => 'TEST']],
            ]),
        ]);

        $settings = $this->settings();
        $settings->business_central_company_name = 'TEST';

        $rows = (new BusinessCentralClient($settings))->getCollection('items');

        $this->assertSame('ITM00038', $rows[0]['number']);
        $this->assertSame('new-company-id', $settings->business_central_company_id);
    }

    public function test_inventory_falls_back_to_the_extension_api_when_the_odata_service_is_gone(): void
    {
        Http::fake([
            'https://bc.test/BC240/ODataV4/*' => Http::response('Not Found', 404),
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posInventoryEntries*' => Http::response([
                'value' => [['itemNumber' => 'ITM00038', 'locationCode' => 'HQ', 'remainingQuantity' => 5]],
            ]),
        ]);

        $settings = $this->settings();
        $settings->business_central_inventory_url =
            "https://bc.test/BC240/ODataV4/Company('TEST')/BreMacPOSInventoryEntries";

        $rows = (new BusinessCentralClient($settings))->inventory('HQ');

        $this->assertSame('ITM00038', $rows[0]['itemNumber']);
        Http::assertSent(fn ($request) => str_starts_with(
            $request->url(),
            'https://bc.test/BC240/api/bremac/pos/v1.0/companies(company-id)/posInventoryEntries'
        ));
    }

    protected function settings(): AdminSetting
    {
        $settings = new AdminSetting();
        $settings->business_central_api_url = 'https://bc.test/BC240/api/v2.0';
        $settings->business_central_company_id = 'company-id';
        $settings->business_central_auth_type = 'basic';
        $settings->business_central_username = 'pos-user';
        $settings->business_central_secret = 'secret';

        return $settings;
    }
}
