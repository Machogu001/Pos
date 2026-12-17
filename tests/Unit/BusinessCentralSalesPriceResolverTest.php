<?php

namespace Tests\Unit;

use App\Exceptions\BusinessCentralConfigurationException;
use App\Services\BusinessCentralSalesPriceResolver;
use PHPUnit\Framework\TestCase;

class BusinessCentralSalesPriceResolverTest extends TestCase
{
    public function test_bill_to_customer_and_group_compete_with_all_customer_prices(): void
    {
        $rows = [
            $this->price(['salesTypeValue' => 0, 'salesCode' => 'BILL', 'unitPrice' => 12]),
            $this->price(['salesTypeValue' => 1, 'salesCode' => 'GROUP', 'unitPrice' => 11]),
            $this->price(['salesTypeValue' => 2, 'salesCode' => '', 'unitPrice' => 10]),
            $this->price(['salesTypeValue' => 0, 'salesCode' => 'SELL', 'unitPrice' => 1]),
        ];

        $this->assertSame(10.0, $this->resolve($rows)['unitPrice']);
        $this->assertSame(11.0, $this->resolve(array_slice($rows, 0, 2))['unitPrice']);
        $this->assertSame(12.0, $this->resolve([$rows[0]])['unitPrice']);
    }

    public function test_quantity_date_unit_and_item_determine_applicability(): void
    {
        $rows = [
            $this->price(['unitPrice' => 1, 'itemNumber' => 'OTHER']),
            $this->price(['unitPrice' => 2, 'startingDate' => '2027-01-01']),
            $this->price(['unitPrice' => 3, 'endingDate' => '2026-01-01']),
            $this->price(['unitPrice' => 4, 'unitOfMeasureCode' => 'PCS']),
            $this->price(['unitPrice' => 5, 'unitOfMeasureCode' => 'WHL', 'minimumQuantity' => 3]),
            $this->price(['unitPrice' => 7, 'unitOfMeasureCode' => 'WHL', 'minimumQuantity' => 2]),
        ];
        $this->assertNull($this->resolve($rows, 1));
        $this->assertSame(7.0, $this->resolve($rows, 2)['unitPrice']);
        $this->assertSame(5.0, $this->resolve($rows, 3)['unitPrice']);

        $baseUnitPrice = $this->price(['unitPrice' => 1, 'unitOfMeasureCode' => '', 'minimumQuantity' => 20]);
        $this->assertNull($this->resolve([$baseUnitPrice], 1));
        $this->assertSame(10.0, $this->resolve([$baseUnitPrice], 2)['unitPrice']);
    }

    public function test_all_customer_litre_prices_apply_at_each_quantity_break(): void
    {
        $rows = [];
        foreach ([1 => 17.24138, 5 => 5.17241, 10 => 4.31034, 20 => 4.31034] as $minimum => $price) {
            $rows[] = $this->price(['salesTypeValue' => 2, 'salesCode' => '', 'unitOfMeasureCode' => 'LTR',
                'minimumQuantity' => $minimum, 'unitPrice' => $price]);
        }
        foreach ([1 => 17.24138, 4 => 17.24138, 5 => 5.17241, 9 => 5.17241, 10 => 4.31034, 20 => 4.31034] as $quantity => $expected) {
            $this->assertSame($expected, $this->resolve($rows, $quantity, 0, 'LTR')['unitPrice']);
        }
    }

    public function test_converts_inclusive_price_and_respects_discount_flags_when_comparing(): void
    {
        $rows = [
            $this->price(['unitPrice' => 116, 'unitOfMeasureCode' => 'WHL',
                'priceIncludesVat' => true, 'vatBusinessPostingGroupPrice' => 'LOCAL',
                'allowLineDiscount' => false, 'allowInvoiceDiscount' => false]),
            $this->price(['salesTypeValue' => 1, 'salesCode' => 'GROUP', 'unitPrice' => 105,
                'unitOfMeasureCode' => 'WHL', 'allowLineDiscount' => true]),
        ];
        $price = $this->resolve($rows, 1, 10);
        $this->assertSame(105.0, $price['unitPrice']);
        $this->assertTrue($price['allowInvoiceDiscount']);
        $this->assertSame(100.0, $this->resolve([$rows[0]])['unitPrice']);
        $this->assertFalse($this->resolve([$rows[0]])['allowInvoiceDiscount']);
    }

    public function test_specific_currency_wins_before_a_lower_blank_currency_price(): void
    {
        $rows = [
            $this->price(['unitPrice' => 1, 'unitOfMeasureCode' => 'WHL']),
            $this->price(['salesTypeValue' => 1, 'salesCode' => 'GROUP', 'currencyCode' => 'KES',
                'unitPrice' => 20, 'unitOfMeasureCode' => 'WHL']),
        ];
        $this->assertSame(20.0, $this->resolve($rows)['unitPrice']);
    }

    public function test_an_applicable_campaign_is_not_silently_ignored(): void
    {
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('campaign');
        $this->resolve([$this->price(['salesTypeValue' => 3, 'salesCode' => 'CAMPAIGN'])]);
    }

    public function test_inclusive_price_without_source_vat_setup_fails_explicitly(): void
    {
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('VAT setup');
        $this->resolve([$this->price(['priceIncludesVat' => true, 'vatBusinessPostingGroupPrice' => 'UNKNOWN'])]);
    }

    public function test_a_missing_bill_to_customer_is_not_treated_as_no_special_price(): void
    {
        $snapshot = [
            'prices' => [],
            'customers' => [
                ['number' => 'SELL', 'billToCustomerNumber' => 'MISSING', 'customerPriceGroup' => ''],
            ],
        ];
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('MISSING');
        (new BusinessCentralSalesPriceResolver())->resolve(
            $snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16', '', 0.00001, []
        );
    }

    public function test_snapshot_uses_the_customer_currency_rounding_and_item_vat_group(): void
    {
        $snapshot = $this->snapshot([
            $this->price([
                'salesTypeValue' => 1, 'salesCode' => 'GROUP', 'currencyCode' => 'KES',
                'unitPrice' => 11.65, 'priceIncludesVat' => true, 'vatBusinessPostingGroupPrice' => 'LOCAL',
            ]),
        ]);
        $snapshot['vatConfiguration']['customers'][0]['currencyCode'] = 'KES';
        $snapshot['vatConfiguration']['currencies'][] = [
            'code' => 'KES', 'rounding' => ['unitAmountPrecision' => 0.1],
        ];
        $result = (new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');

        $this->assertSame(10.0, $result['unitPrice']);
        $this->assertTrue($result['allowInvoiceDiscount']);
    }

    public function test_snapshot_returns_no_price_only_when_no_rule_applies(): void
    {
        $snapshot = $this->snapshot([$this->price(['itemNumber' => 'OTHER'])]);
        $this->assertNull((new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16'));
    }

    public function test_quote_falls_back_to_snapshotted_item_price_and_bill_to_discount_settings(): void
    {
        $snapshot = $this->snapshot([]);
        $snapshot['customers'][0]['allowLineDiscount'] = true;
        $snapshot['customers'][1]['allowLineDiscount'] = false;
        $snapshot['vatConfiguration']['items'][0] += [
            'unitPrice' => 11.6, 'baseUnitOfMeasureCode' => 'PCS',
            'priceIncludesVat' => true, 'vatBusinessPostingGroupPrice' => 'LOCAL',
            'allowInvoiceDiscount' => false,
        ];
        $quote = (new BusinessCentralSalesPriceResolver())->quoteSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');

        $this->assertSame([
            'source' => 'item', 'unitPrice' => 100.0,
            'allowLineDiscount' => false, 'allowInvoiceDiscount' => false,
        ], $quote);
    }

    public function test_quote_uses_a_matching_price_before_the_item_default(): void
    {
        $snapshot = $this->snapshot([$this->price(['salesTypeValue' => 0, 'salesCode' => 'BILL', 'unitPrice' => 7])]);
        $quote = (new BusinessCentralSalesPriceResolver())->quoteSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');

        $this->assertSame('sales_price', $quote['source']);
        $this->assertSame(7.0, $quote['unitPrice']);
    }

    public function test_quote_does_not_invent_a_missing_default_price(): void
    {
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('invalid default pricing');
        (new BusinessCentralSalesPriceResolver())->quoteSnapshot($this->snapshot([]), 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');
    }

    public function test_quote_requires_source_vat_for_an_inclusive_item_price(): void
    {
        $snapshot = $this->snapshot([]);
        $snapshot['customers'][1]['allowLineDiscount'] = true;
        $snapshot['vatConfiguration']['items'][0] += [
            'unitPrice' => 11.6, 'baseUnitOfMeasureCode' => 'PCS',
            'priceIncludesVat' => true, 'vatBusinessPostingGroupPrice' => 'MISSING',
            'allowInvoiceDiscount' => true,
        ];
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('No supported BC price VAT setup');
        (new BusinessCentralSalesPriceResolver())->quoteSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');
    }

    public function test_quote_rejects_a_unit_conversion_different_from_the_snapshot(): void
    {
        $snapshot = $this->snapshot([$this->price(['unitPrice' => 7])]);
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('unit conversion for item ITEM changed');
        (new BusinessCentralSalesPriceResolver())->quoteSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 12, '2026-12-16');
    }

    public function test_snapshot_rejects_foreign_customer_currency(): void
    {
        $snapshot = $this->snapshot([]);
        $snapshot['vatConfiguration']['customers'][0]['currencyCode'] = 'USD';
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('Customer document currency is USD');
        (new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');
    }

    public function test_extended_prices_match_customer_group_quantity_and_unit(): void
    {
        $snapshot = $this->snapshot([
            $this->extendedPrice(['sourceTypeValue' => 11, 'sourceNumber' => 'BILL', 'unitPrice' => 12]),
            $this->extendedPrice(['sourceTypeValue' => 12, 'sourceNumber' => 'GROUP', 'unitPrice' => 11]),
            $this->extendedPrice(['unitPrice' => 8, 'minimumQuantity' => 2]),
            $this->extendedPrice(['sourceTypeValue' => 11, 'sourceNumber' => 'SELL', 'unitPrice' => 1]),
        ]);
        $snapshot['priceModel'] = 'extended';
        $resolver = new BusinessCentralSalesPriceResolver();

        $this->assertSame(11.0, $resolver->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16')['unitPrice']);
        $this->assertSame(8.0, $resolver->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 2, 10, '2026-12-16')['unitPrice']);
    }

    public function test_extended_item_specific_lines_take_precedence_over_all_items_for_the_same_source(): void
    {
        $snapshot = $this->snapshot([
            $this->extendedPrice(['assetNumber' => '', 'unitPrice' => 1]),
            $this->extendedPrice(['assetNumber' => 'ITEM', 'unitPrice' => 5, 'minimumQuantity' => 3]),
        ]);
        $snapshot['priceModel'] = 'extended';
        $resolver = new BusinessCentralSalesPriceResolver();

        $this->assertNull($resolver->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16'));
        $this->assertSame(5.0, $resolver->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 3, 10, '2026-12-16')['unitPrice']);
    }

    public function test_extended_zero_price_is_not_replaced_by_a_higher_price(): void
    {
        $snapshot = $this->snapshot([
            $this->extendedPrice(['lineNumber' => 10000, 'unitPrice' => 0]),
            $this->extendedPrice(['lineNumber' => 20000, 'unitPrice' => 10]),
        ]);
        $snapshot['priceModel'] = 'extended';
        $this->assertSame(0.0, (new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16')['unitPrice']);
    }

    public function test_extended_price_uses_base_quantity_and_vat_exclusive_unit_price(): void
    {
        $snapshot = $this->snapshot([
            $this->extendedPrice([
                'unitOfMeasureCode' => '', 'unitPrice' => 11.6, 'minimumQuantity' => 20,
                'priceIncludesVat' => true, 'vatBusinessPostingGroupPrice' => 'LOCAL',
                'allowInvoiceDiscount' => false,
            ]),
        ]);
        $snapshot['priceModel'] = 'extended';
        $resolver = new BusinessCentralSalesPriceResolver();

        $this->assertNull($resolver->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16'));
        $price = $resolver->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 2, 10, '2026-12-16');
        $this->assertSame(100.0, $price['unitPrice']);
        $this->assertFalse($price['allowInvoiceDiscount']);
    }

    public function test_extended_currency_specific_price_takes_priority(): void
    {
        $snapshot = $this->snapshot([
            $this->extendedPrice(['lineNumber' => 10000, 'unitPrice' => 1]),
            $this->extendedPrice(['lineNumber' => 20000, 'currencyCode' => 'KES', 'unitPrice' => 15]),
        ]);
        $snapshot['priceModel'] = 'extended';
        $snapshot['vatConfiguration']['customers'][0]['currencyCode'] = 'KES';
        $snapshot['vatConfiguration']['currencies'][] = ['code' => 'KES', 'rounding' => ['unitAmountPrecision' => 0.00001]];
        $this->assertSame(15.0, (new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16')['unitPrice']);
    }

    public function test_extended_discount_rules_are_not_silently_ignored(): void
    {
        $snapshot = $this->snapshot([$this->extendedPrice(['amountTypeValue' => 20, 'lineDiscountPercent' => 5])]);
        $snapshot['priceModel'] = 'extended';
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('line discounts');
        (new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');
    }

    public function test_extended_campaign_rules_are_not_silently_ignored(): void
    {
        $snapshot = $this->snapshot([$this->extendedPrice(['sourceTypeValue' => 50])]);
        $snapshot['priceModel'] = 'extended';
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('campaign');
        (new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');
    }

    public function test_snapshot_rejects_missing_item_vat_context_even_without_a_price(): void
    {
        $snapshot = $this->snapshot([]);
        $snapshot['vatConfiguration']['items'] = [];
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('item ITEM is missing');
        (new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');
    }

    public function test_snapshot_rejects_unsupported_source_vat_calculation(): void
    {
        $snapshot = $this->snapshot([$this->price([
            'unitPrice' => 116, 'priceIncludesVat' => true, 'vatBusinessPostingGroupPrice' => 'LOCAL',
        ])]);
        $snapshot['vatConfiguration']['setups'][0]['calculationType'] = 'Unsupported';
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('VAT setup');
        (new BusinessCentralSalesPriceResolver())->resolveSnapshot($snapshot, 'ITEM', 'SELL', 'WHL', 1, 10, '2026-12-16');
    }

    private function snapshot(array $prices): array
    {
        return [
            'priceModel' => 'legacy',
            'prices' => $prices,
            'customers' => [
                ['number' => 'SELL', 'billToCustomerNumber' => 'BILL', 'customerPriceGroup' => 'OTHER'],
                ['number' => 'BILL', 'billToCustomerNumber' => '', 'customerPriceGroup' => 'GROUP'],
            ],
            'vatConfiguration' => [
                'localCurrencyCode' => 'KES',
                'rounding' => ['unitAmountPrecision' => 0.00001],
                'currencies' => [],
                'customers' => [['number' => 'SELL', 'currencyCode' => '']],
                'items' => [['number' => 'ITEM', 'productGroup' => 'GOODS', 'baseUnitOfMeasureCode' => 'PCS']],
                'units' => [['itemNumber' => 'ITEM', 'code' => 'WHL', 'qtyPerUnitOfMeasure' => 10]],
                'setups' => [['businessGroup' => 'LOCAL', 'productGroup' => 'GOODS', 'rate' => 16, 'calculationType' => 'Normal VAT']],
            ],
        ];
    }

    private function resolve(array $rows, float $quantity = 1, float $discount = 0, string $unit = 'WHL'): ?array
    {
        $snapshot = [
            'prices' => $rows,
            'customers' => [
                ['number' => 'SELL', 'billToCustomerNumber' => 'BILL', 'customerPriceGroup' => 'OTHER'],
                ['number' => 'BILL', 'billToCustomerNumber' => '', 'customerPriceGroup' => 'GROUP'],
            ],
        ];

        return (new BusinessCentralSalesPriceResolver())->resolve(
            $snapshot, 'ITEM', 'SELL', $unit, $quantity, 10, '2026-12-16', 'KES', 0.00001, ['LOCAL' => 16], $discount
        );
    }

    private function price(array $overrides = []): array
    {
        return array_replace([
            'itemNumber' => 'ITEM', 'salesTypeValue' => 0, 'salesCode' => 'BILL',
            'currencyCode' => '', 'startingDate' => '0001-01-01', 'endingDate' => '0001-01-01',
            'minimumQuantity' => 0, 'unitOfMeasureCode' => 'WHL', 'variantCode' => '', 'unitPrice' => 0,
            'priceIncludesVat' => false, 'vatBusinessPostingGroupPrice' => '',
            'allowLineDiscount' => true, 'allowInvoiceDiscount' => true,
        ], $overrides);
    }

    private function extendedPrice(array $overrides = []): array
    {
        return array_replace([
            'priceListCode' => 'SALES', 'lineNumber' => 10000, 'sourceTypeValue' => 10,
            'sourceNumber' => '', 'assetTypeValue' => 10, 'assetNumber' => 'ITEM',
            'variantCode' => '', 'currencyCode' => '', 'startingDate' => '0001-01-01',
            'endingDate' => '0001-01-01', 'minimumQuantity' => 0, 'unitOfMeasureCode' => 'WHL',
            'amountTypeValue' => 17, 'unitPrice' => 0, 'lineDiscountPercent' => 0,
            'allowLineDiscount' => true, 'allowInvoiceDiscount' => true, 'priceIncludesVat' => false,
            'vatBusinessPostingGroupPrice' => '',
        ], $overrides);
    }
}
