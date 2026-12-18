<?php

namespace Tests\Feature;

use App\AdminSetting;
use App\Services\BusinessCentralClient;
use App\Services\BusinessCentralCartQuoteService;
use App\Services\BusinessCentralPriceSnapshotService;
use App\Services\BusinessCentralSalesPriceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class BusinessCentralPriceSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_complete_empty_snapshot_replaces_deleted_prices(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->twice()->andReturn([$this->price()], []);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();

        $this->assertSame(1, $service->synchronize($settings, $client));
        $this->assertSame(0, $service->synchronize($settings, $client));
        $snapshot = DB::table('business_central_price_snapshots')->where('business_id', 1)->first();
        $this->assertSame([], json_decode($snapshot->prices, true));
        $this->assertSame('CUST1', json_decode($snapshot->customers, true)[0]['number']);
        $this->assertSame('company-a', $snapshot->company_id);
        $this->assertSame([], $service->current($settings)['prices']);
    }

    public function test_deleted_item_prices_fall_back_to_the_current_bc_item_price(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient([[
            'id' => 'unit-1', 'itemNumber' => 'ITEM1', 'code' => 'PCS', 'qtyPerUnitOfMeasure' => 1,
        ]]);
        $otherPrice = array_replace($this->price(), ['id' => 'price-2', 'itemNumber' => 'ITEM2']);
        $client->shouldReceive('salesPrices')->twice()->andReturn([$this->price(), $otherPrice], [$otherPrice]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $vat = $this->vatConfiguration();
        $vat['items'][] = [
            'number' => 'ITEM1', 'productGroup' => 'STD', 'unitPrice' => 50,
            'baseUnitOfMeasureCode' => 'PCS', 'priceIncludesVat' => false,
            'vatBusinessPostingGroupPrice' => '', 'allowInvoiceDiscount' => true,
        ];
        $vat['customers'][] = ['number' => 'CUST1', 'businessGroup' => 'LOCAL', 'currencyCode' => ''];
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($vat);
        $service = new BusinessCentralPriceSnapshotService();
        $resolver = new BusinessCentralSalesPriceResolver();

        $service->synchronize($settings, $client);
        $before = $resolver->quoteSnapshot($service->current($settings), 'ITEM1', 'CUST1', 'PCS', 1, 1, '2026-12-17');
        $this->assertSame('sales_price', $before['source']);
        $this->assertSame(10.0, $before['unitPrice']);

        $service->synchronize($settings, $client);
        $snapshot = $service->current($settings);
        $after = $resolver->quoteSnapshot($snapshot, 'ITEM1', 'CUST1', 'PCS', 1, 1, '2026-12-17');
        $this->assertSame([$otherPrice], $snapshot['prices']);
        $this->assertSame('item', $after['source']);
        $this->assertSame(50.0, $after['unitPrice']);
    }

    public function test_a_failed_or_invalid_sync_preserves_the_previous_snapshot(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->times(3)->andReturn([$this->price()], [], [['id' => 'broken']]);
        $client->shouldReceive('customerPriceContexts')->times(3)
            ->andReturnUsing(function () {
                static $call = 0;
                if (++$call === 2) {
                    throw new RuntimeException('Customer page failed.');
                }

                return [$this->customer()];
            });
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = DB::table('business_central_price_snapshots')->where('business_id', 1)->first();

        foreach (['Customer page failed.', 'invalid sales price'] as $message) {
            try {
                $service->synchronize($settings, $client);
                $this->fail('A failed synchronization must not replace the snapshot.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
            $current = DB::table('business_central_price_snapshots')->where('business_id', 1)->first();
            $this->assertSame($original->prices, $current->prices);
            $this->assertSame($original->customers, $current->customers);
            $this->assertSame($original->vat_configuration, $current->vat_configuration);
            $this->assertSame($original->synced_at, $current->synced_at);
        }
    }

    public function test_invalid_vat_configuration_does_not_replace_a_successful_snapshot(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->twice()->andReturn([$this->price()], []);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $invalid = $this->vatConfiguration();
        $invalid['setups'] = [['businessGroup' => 'VAT', 'productGroup' => 'STD', 'rate' => 'bad', 'calculationType' => 'Normal VAT']];
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration(), $invalid);
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);

        try {
            $service->synchronize($settings, $client);
            $this->fail('Invalid VAT data must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid pricing VAT setup', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_default_item_prices_are_snapshotted_and_invalid_refresh_preserves_them(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->twice()->andReturn([], []);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $valid = $this->vatConfiguration();
        $valid['items'][] = [
            'number' => 'ITEM1', 'productGroup' => 'STD', 'unitPrice' => 50,
            'baseUnitOfMeasureCode' => 'PCS', 'priceIncludesVat' => true,
            'vatBusinessPostingGroupPrice' => 'LOCAL', 'allowInvoiceDiscount' => false,
        ];
        $invalid = $valid;
        unset($invalid['items'][0]['priceIncludesVat']);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($valid, $invalid);
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);
        $this->assertSame(50, $original['vatConfiguration']['items'][0]['unitPrice']);

        try {
            $service->synchronize($settings, $client);
            $this->fail('Incomplete default item prices must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid item default pricing data', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_invalid_unit_conversion_does_not_replace_the_previous_snapshot(): void
    {
        $settings = $this->settings();
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('pricingCapabilities')->times(3)->andReturn([
            'success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false,
        ]);
        $client->shouldReceive('salesPrices')->twice()->andReturn([]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $unit = ['id' => 'unit-id', 'itemNumber' => 'ITEM1', 'code' => 'WHL', 'qtyPerUnitOfMeasure' => 12];
        $invalid = $unit;
        $invalid['qtyPerUnitOfMeasure'] = 0;
        $client->shouldReceive('itemUnits')->twice()->andReturn([$unit], [$invalid]);
        $client->shouldReceive('promotionConfiguration')->once()->andReturn($this->promotions());
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);
        $this->assertSame(12, $original['vatConfiguration']['units'][0]['qtyPerUnitOfMeasure']);

        try {
            $service->synchronize($settings, $client);
            $this->fail('Invalid unit conversion must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid pricing unit data', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_company_change_during_synchronization_does_not_store_mixed_data(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->once()->andReturnUsing(function () use ($settings) {
            AdminSetting::whereKey($settings->id)->update(['business_central_company_id' => 'company-b']);

            return [$this->price()];
        });
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->once()->andReturn($this->vatConfiguration());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('company settings changed');
        try {
            (new BusinessCentralPriceSnapshotService())->synchronize($settings, $client);
        } finally {
            $this->assertDatabaseCount('business_central_price_snapshots', 0);
        }
    }

    public function test_snapshot_cannot_be_used_for_a_different_bc_company(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->once()->andReturn([$this->price()]);
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->once()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $settings->business_central_company_id = 'company-b';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Synchronize Business Central sales prices');
        $service->current($settings);
    }

    public function test_snapshot_cannot_be_used_after_the_bc_endpoint_changes(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->once()->andReturn([$this->price()]);
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->once()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $settings->business_central_api_url = 'https://other-bc.test/api/v2.0';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Synchronize Business Central sales prices');
        $service->current($settings);
    }

    public function test_snapshot_cannot_be_used_after_the_bc_sales_codeunit_changes(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->once()->andReturn([$this->price()]);
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->once()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $settings->business_central_sales_codeunit_url = 'https://other-bc.test/sales';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Synchronize Business Central sales prices');
        $service->current($settings);
    }

    public function test_extended_price_list_is_stored_and_replaced_only_after_complete_validation(): void
    {
        $settings = $this->settings();
        $client = $this->priceClient();
        $client->shouldReceive('pricingCapabilities')->times(4)->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => true]);
        $client->shouldReceive('priceListLines')->twice()->andReturn([$this->priceListLine()], []);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();

        $this->assertSame(1, $service->synchronize($settings, $client));
        $this->assertSame('extended', $service->current($settings)['priceModel']);
        $this->assertSame(0, $service->synchronize($settings, $client));
        $this->assertSame([], $service->current($settings)['prices']);
    }

    public function test_a_change_of_pricing_engine_during_sync_preserves_previous_snapshot(): void
    {
        $settings = $this->settings();
        $client = $this->priceClient();
        $client->shouldReceive('pricingCapabilities')->times(4)->andReturn(
            ['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false],
            ['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false],
            ['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => true],
            ['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]
        );
        $client->shouldReceive('salesPrices')->once()->andReturn([$this->price()]);
        $client->shouldReceive('priceListLines')->once()->andReturn([]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);

        try {
            $service->synchronize($settings, $client);
            $this->fail('A pricing engine change must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('pricing calculation changed', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_an_active_extended_price_without_a_list_code_is_valid(): void
    {
        $settings = $this->settings();
        $client = $this->priceClient();
        $client->shouldReceive('pricingCapabilities')->twice()->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => true]);
        $line = $this->priceListLine();
        $line['priceListCode'] = '';
        $client->shouldReceive('priceListLines')->once()->andReturn([$line]);
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->once()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();

        $this->assertSame(1, $service->synchronize($settings, $client));
        $this->assertSame('', $service->current($settings)['prices'][0]['priceListCode']);
    }

    public function test_an_invalid_extended_line_does_not_replace_a_previous_snapshot(): void
    {
        $settings = $this->settings();
        $client = $this->priceClient();
        $client->shouldReceive('pricingCapabilities')->times(3)->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => true]);
        $invalid = $this->priceListLine();
        $invalid['unitPrice'] = 'invalid';
        $client->shouldReceive('priceListLines')->twice()->andReturn([$this->priceListLine()], [$invalid]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);

        try {
            $service->synchronize($settings, $client);
            $this->fail('Invalid price list data must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid price list unitPrice', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_a_sales_codeunit_connected_to_another_company_is_rejected(): void
    {
        $settings = $this->settings();
        $client = $this->priceClient();
        $client->shouldReceive('pricingCapabilities')->once()->andReturn([
            'success' => true, 'companyId' => 'company-b', 'extendedPriceCalculation' => false,
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('endpoints use different companies');
        try {
            (new BusinessCentralPriceSnapshotService())->synchronize($settings, $client);
        } finally {
            $this->assertDatabaseCount('business_central_price_snapshots', 0);
        }
    }

    public function test_sync_stores_bonus_and_gift_rules_and_clears_deleted_setup(): void
    {
        $settings = $this->settings();
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('itemUnits')->twice()->andReturn([]);
        $client->shouldReceive('pricingCapabilities')->times(4)->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);
        $client->shouldReceive('salesPrices')->twice()->andReturn([]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $promotionSetup = [
            'success' => true, 'hasBonusTable' => true, 'hasGiftTable' => true,
            'bonusRules' => [
                ['itemNumber' => 'ITEM1', 'entryNumber' => 1, 'minimumQuantity' => 5, 'maximumQuantity' => 0, 'bonusQuantity' => 1,
                    'unitOfMeasureCode' => 'WHL', 'startingDate' => '', 'endingDate' => ''],
                ['itemNumber' => 'ITEM1', 'entryNumber' => 2, 'minimumQuantity' => 5, 'maximumQuantity' => 10, 'bonusQuantity' => 1,
                    'unitOfMeasureCode' => 'WHL', 'startingDate' => '2026-12-01', 'endingDate' => ''],
            ],
            'giftRules' => [['itemNumber' => 'GIFT1', 'unitOfMeasureCode' => 'PCS', 'lineNumber' => 1, 'minimumAmount' => 3000, 'maximumAmount' => 5000, 'quantity' => 1]],
        ];
        $client->shouldReceive('promotionConfiguration')->twice()->andReturn($promotionSetup, $this->promotions());
        $items = [
            ['id' => 'item-id', 'number' => 'ITEM1', 'allowBonus' => true, 'gift' => false],
            ['id' => 'gift-id', 'number' => 'GIFT1', 'allowBonus' => false, 'gift' => true],
        ];
        $client->shouldReceive('itemPromotions')->once()->andReturn($items);
        $service = new BusinessCentralPriceSnapshotService();

        $service->synchronize($settings, $client);
        $this->assertSame($promotionSetup + ['items' => $items], $service->current($settings)['promotions']);
        $service->synchronize($settings, $client);
        $this->assertSame($this->promotions() + ['items' => []], $service->current($settings)['promotions']);
    }

    public function test_price_tiers_and_bonus_sync_with_unsupported_gifts_but_require_gift_checkout(): void
    {
        $settings = $this->settings();
        $units = [['id' => 'unit-id', 'itemNumber' => 'ITM017', 'code' => 'LTR', 'qtyPerUnitOfMeasure' => 1]];
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('itemUnits')->once()->andReturn($units);
        $client->shouldReceive('pricingCapabilities')->twice()->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);
        $prices = [];
        foreach ([1 => 17.24138, 5 => 5.17241, 10 => 4.31034, 20 => 4.31034] as $quantity => $price) {
            $prices[] = array_replace($this->price(), [
                'id' => 'price-'.$quantity, 'itemNumber' => 'ITM017', 'salesTypeValue' => 2,
                'salesCode' => '', 'unitOfMeasureCode' => 'LTR', 'minimumQuantity' => $quantity, 'unitPrice' => $price,
            ]);
        }
        $client->shouldReceive('salesPrices')->once()->andReturn($prices);
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $vat = $this->vatConfiguration();
        $vat['items'] = [[
            'number' => 'ITM017', 'productGroup' => 'STD', 'taxGroupCode' => '', 'unitPrice' => 20,
            'baseUnitOfMeasureCode' => 'LTR', 'priceIncludesVat' => false,
            'vatBusinessPostingGroupPrice' => '', 'allowInvoiceDiscount' => true,
        ]];
        $vat['customers'] = [['number' => 'CUST1', 'businessGroup' => 'LOCAL', 'currencyCode' => '', 'taxAreaCode' => '']];
        $vat['setups'] = [['businessGroup' => 'LOCAL', 'productGroup' => 'STD', 'rate' => 0,
            'calculationType' => 'Normal VAT', 'vatIdentifier' => 'ZERO']];
        $client->shouldReceive('vatConfiguration')->once()->andReturn($vat);
        $promotions = [
            'success' => true, 'hasBonusTable' => true, 'hasGiftTable' => true,
            'bonusRules' => [['itemNumber' => 'ITM017', 'entryNumber' => 1, 'minimumQuantity' => 5,
                'maximumQuantity' => 0, 'bonusQuantity' => 1, 'unitOfMeasureCode' => 'LTR']],
            'giftRules' => [['unsupportedType' => 'itemGift'], ['unsupportedType' => 'datedCashGift']],
        ];
        $client->shouldReceive('promotionConfiguration')->once()->andReturn($promotions);
        $client->shouldReceive('itemPromotions')->once()->andReturn([
            ['id' => 'item-id', 'number' => 'ITM017', 'allowBonus' => true, 'gift' => false],
        ]);
        $service = new BusinessCentralPriceSnapshotService();
        $this->assertSame(4, $service->synchronize($settings, $client));
        $snapshot = $service->current($settings);
        $this->assertSame($promotions['giftRules'], $snapshot['promotions']['giftRules']);

        foreach ([1 => 17.24138, 5 => 5.17241, 10 => 4.31034, 20 => 4.31034] as $quantity => $expected) {
            $quote = app(BusinessCentralCartQuoteService::class)->quote($snapshot, 'CUST1', '2026-12-18', [
                ['itemNumber' => 'ITM017', 'unit' => 'LTR', 'quantity' => $quantity, 'multiplier' => 1],
            ]);
            $this->assertEqualsWithDelta($expected, $quote['lines'][0]['unitPrice'], 0.000001);
            $this->assertSame($quantity >= 5 ? 1.0 : 0.0, $quote['lines'][0]['bonusQuantity']);
            $this->assertTrue($quote['giftEligibilityRequired']);
        }
    }

    public function test_gift_marker_without_bonus_does_not_require_promotion_item_fields(): void
    {
        $settings = $this->settings();
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('pricingCapabilities')->twice()->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);
        $client->shouldReceive('itemUnits')->once()->andReturn([]);
        $client->shouldReceive('salesPrices')->once()->andReturn([$this->price()]);
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->once()->andReturn($this->vatConfiguration());
        $promotions = $this->promotions();
        $promotions['hasGiftTable'] = true;
        $promotions['giftRules'] = [['unsupportedType' => 'itemGift', 'itemNumber' => 'OTHER']];
        $client->shouldReceive('promotionConfiguration')->once()->andReturn($promotions);
        $client->shouldNotReceive('itemPromotions');
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $this->assertSame($promotions + ['items' => []], $service->current($settings)['promotions']);
    }

    public function test_scoped_gift_markers_preserve_price_and_bonus_for_other_items(): void
    {
        $settings = $this->settings();
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('pricingCapabilities')->twice()->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);
        $client->shouldReceive('itemUnits')->once()->andReturn([
            ['id' => 'unit-id', 'itemNumber' => 'ITEM1', 'code' => 'WHL', 'qtyPerUnitOfMeasure' => 1],
        ]);
        $client->shouldReceive('salesPrices')->once()->andReturn([$this->price()]);
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $vat = $this->vatConfiguration();
        $vat['items'] = [['number' => 'ITEM1', 'productGroup' => 'STD', 'taxGroupCode' => '', 'unitPrice' => 20,
            'baseUnitOfMeasureCode' => 'WHL', 'priceIncludesVat' => false, 'vatBusinessPostingGroupPrice' => '',
            'allowInvoiceDiscount' => true]];
        $vat['customers'] = [['number' => 'CUST1', 'businessGroup' => 'LOCAL', 'currencyCode' => '', 'taxAreaCode' => '']];
        $vat['setups'] = [['businessGroup' => 'LOCAL', 'productGroup' => 'STD', 'rate' => 0,
            'calculationType' => 'Normal VAT', 'vatIdentifier' => 'ZERO']];
        $client->shouldReceive('vatConfiguration')->once()->andReturn($vat);
        $promotions = ['success' => true, 'hasBonusTable' => true, 'hasGiftTable' => true,
            'bonusRules' => [['itemNumber' => 'ITEM1', 'entryNumber' => 1, 'minimumQuantity' => 5,
                'maximumQuantity' => 0, 'bonusQuantity' => 1]],
            'giftRules' => [['unsupportedType' => 'itemGift', 'itemNumber' => 'OTHER']]];
        $client->shouldReceive('promotionConfiguration')->once()->andReturn($promotions);
        $client->shouldReceive('itemPromotions')->once()->andReturn([
            ['id' => 'item-id', 'number' => 'ITEM1', 'allowBonus' => true, 'gift' => false],
        ]);
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $quote = app(BusinessCentralCartQuoteService::class)->quote($service->current($settings), 'CUST1', '2026-12-19', [
            ['itemNumber' => 'ITEM1', 'unit' => 'WHL', 'quantity' => 5, 'multiplier' => 1],
        ]);
        $this->assertSame(10.0, $quote['lines'][0]['unitPrice']);
        $this->assertSame(1.0, $quote['lines'][0]['bonusQuantity']);
        $this->assertFalse($quote['giftEligibilityRequired']);
    }

    public function test_invalid_gift_marker_does_not_replace_the_snapshot(): void
    {
        $settings = $this->settings();
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('pricingCapabilities')->times(3)->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);
        $client->shouldReceive('itemUnits')->twice()->andReturn([]);
        $client->shouldReceive('salesPrices')->twice()->andReturn([$this->price()]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $invalid = $this->promotions();
        $invalid['hasGiftTable'] = true;
        $invalid['giftRules'] = [['unsupportedType' => 'unknown']];
        $client->shouldReceive('promotionConfiguration')->twice()->andReturn($this->promotions(), $invalid);
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);
        try {
            $service->synchronize($settings, $client);
            $this->fail('Invalid gift markers must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid unsupported gift rule marker', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_invalid_promotion_setup_preserves_the_previous_snapshot(): void
    {
        $settings = $this->settings();
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('itemUnits')->twice()->andReturn([]);
        $client->shouldReceive('pricingCapabilities')->times(3)->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);
        $client->shouldReceive('salesPrices')->twice()->andReturn([]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $invalid = $this->promotions();
        $invalid['hasGiftTable'] = true;
        $invalid['giftRules'] = [['itemNumber' => 'GIFT1', 'unitOfMeasureCode' => 'PCS', 'lineNumber' => 1, 'minimumAmount' => 5000, 'maximumAmount' => 3000, 'quantity' => 1]];
        $client->shouldReceive('promotionConfiguration')->twice()->andReturn($this->promotions(), $invalid);
        $client->shouldReceive('itemPromotions')->once()->andReturn([
            ['id' => 'gift-id', 'number' => 'GIFT1', 'allowBonus' => false, 'gift' => true],
        ]);
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);

        try {
            $service->synchronize($settings, $client);
            $this->fail('Invalid promotion rules must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid gift rule range', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_incomplete_promotion_items_preserve_the_previous_snapshot(): void
    {
        $settings = $this->settings();
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('itemUnits')->twice()->andReturn([]);
        $client->shouldReceive('pricingCapabilities')->times(3)->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);
        $client->shouldReceive('salesPrices')->twice()->andReturn([]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $rules = $this->promotions();
        $rules['hasBonusTable'] = true;
        $rules['bonusRules'] = [['itemNumber' => 'ITEM1', 'entryNumber' => 1, 'minimumQuantity' => 5, 'maximumQuantity' => 10, 'bonusQuantity' => 1]];
        $client->shouldReceive('promotionConfiguration')->twice()->andReturn($this->promotions(), $rules);
        $client->shouldReceive('itemPromotions')->once()->andReturn([]);
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);

        try {
            $service->synchronize($settings, $client);
            $this->fail('Missing promotion items must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('missing from promotion items', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_invalid_promotion_item_flags_preserve_the_previous_snapshot(): void
    {
        $settings = $this->settings();
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('itemUnits')->twice()->andReturn([]);
        $client->shouldReceive('pricingCapabilities')->times(3)->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);
        $client->shouldReceive('salesPrices')->twice()->andReturn([]);
        $client->shouldReceive('customerPriceContexts')->twice()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->twice()->andReturn($this->vatConfiguration());
        $rules = $this->promotions();
        $rules['hasBonusTable'] = true;
        $rules['bonusRules'] = [['itemNumber' => 'ITEM1', 'entryNumber' => 1, 'minimumQuantity' => 5, 'maximumQuantity' => 10, 'bonusQuantity' => 1]];
        $client->shouldReceive('promotionConfiguration')->twice()->andReturn($this->promotions(), $rules);
        $client->shouldReceive('itemPromotions')->once()->andReturn([
            ['id' => 'item-id', 'number' => 'ITEM1', 'allowBonus' => 'true', 'gift' => false],
        ]);
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $original = $service->current($settings);

        try {
            $service->synchronize($settings, $client);
            $this->fail('Invalid item flags must not replace the snapshot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid promotion item', $exception->getMessage());
        }
        $this->assertEquals($original, $service->current($settings));
    }

    public function test_corrupt_promotion_snapshot_is_not_read_as_an_empty_gift_setup(): void
    {
        $settings = $this->settings();
        $client = $this->legacyClient();
        $client->shouldReceive('salesPrices')->once()->andReturn([]);
        $client->shouldReceive('customerPriceContexts')->once()->andReturn([$this->customer()]);
        $client->shouldReceive('vatConfiguration')->once()->andReturn($this->vatConfiguration());
        $service = new BusinessCentralPriceSnapshotService();
        $service->synchronize($settings, $client);
        $bad = $this->promotions();
        $bad['giftRules'] = (object) [];
        $bad['items'] = [];
        DB::table('business_central_price_snapshots')->where('business_id', 1)->update([
            'promotion_configuration' => json_encode($bad, JSON_THROW_ON_ERROR),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('promotion snapshot is invalid');
        $service->current($settings);
    }

    private function legacyClient(array $units = [])
    {
        $client = $this->priceClient($units);
        $client->shouldReceive('pricingCapabilities')->zeroOrMoreTimes()->andReturn(['success' => true, 'companyId' => 'company-a', 'extendedPriceCalculation' => false]);

        return $client;
    }

    private function priceClient(array $units = [])
    {
        $client = Mockery::mock(BusinessCentralClient::class);
        $client->shouldReceive('promotionConfiguration')->zeroOrMoreTimes()->andReturn($this->promotions());
        $client->shouldReceive('itemUnits')->zeroOrMoreTimes()->andReturn($units);

        return $client;
    }

    private function settings(): AdminSetting
    {
        $settings = AdminSetting::firstOrFail();
        $settings->update([
            'business_central_enabled' => true,
            'business_central_business_id' => 1,
            'business_central_company_id' => 'company-a',
        ]);

        return $settings;
    }

    private function price(): array
    {
        return [
            'id' => 'price-1', 'itemNumber' => 'ITEM1', 'salesTypeValue' => 0,
            'salesCode' => 'CUST1', 'currencyCode' => '', 'startingDate' => '0001-01-01',
            'endingDate' => '0001-01-01', 'minimumQuantity' => 0, 'unitOfMeasureCode' => '',
            'variantCode' => '', 'unitPrice' => 10, 'priceIncludesVat' => false,
            'vatBusinessPostingGroupPrice' => '', 'allowLineDiscount' => false, 'allowInvoiceDiscount' => true,
        ];
    }

    private function customer(): array
    {
        return [
            'id' => 'customer-1', 'number' => 'CUST1', 'customerPriceGroup' => '',
            'billToCustomerNumber' => '', 'allowLineDiscount' => true,
        ];
    }

    private function priceListLine(): array
    {
        return [
            'id' => 'line-1', 'priceListCode' => 'SALES', 'lineNumber' => 10000,
            'sourceTypeValue' => 10, 'sourceNumber' => '', 'parentSourceNumber' => '', 'sourceId' => '',
            'sourceGroupValue' => 11, 'assetTypeValue' => 10, 'assetNumber' => 'ITEM1', 'assetId' => '',
            'variantCode' => '', 'currencyCode' => '', 'startingDate' => '0001-01-01', 'endingDate' => '0001-01-01',
            'minimumQuantity' => 0, 'unitOfMeasureCode' => '', 'amountTypeValue' => 17,
            'unitPrice' => 10, 'lineDiscountPercent' => 0, 'allowLineDiscount' => true,
            'allowInvoiceDiscount' => true, 'priceIncludesVat' => false, 'vatBusinessPostingGroupPrice' => '',
            'vatProductPostingGroup' => '',
        ];
    }

    private function vatConfiguration(): array
    {
        return [
            'success' => true,
            'localCurrencyCode' => 'KES',
            'items' => [], 'customers' => [], 'setups' => [], 'currencies' => [],
            'rounding' => [
                'currencyCode' => '',
                'amountPrecision' => 0.01, 'unitAmountPrecision' => 0.00001,
                'vatDirection' => 'Nearest', 'invoiceDirection' => 'Nearest',
                'invoiceEnabled' => false, 'invoicePrecision' => 0.01,
            ],
        ];
    }

    private function promotions(): array
    {
        return [
            'success' => true, 'hasBonusTable' => false, 'bonusRules' => [],
            'hasGiftTable' => false, 'giftRules' => [],
        ];
    }
}
