<?php

namespace Tests\Unit;

use App\Exceptions\BusinessCentralConfigurationException;
use App\Services\BusinessCentralBonusResolver;
use App\Services\BusinessCentralCartQuoteService;
use App\Services\BusinessCentralSalesPriceResolver;
use PHPUnit\Framework\TestCase;

class BusinessCentralCartQuoteServiceTest extends TestCase
{
    public function test_quote_rounds_vat_across_lines_and_counts_bonus_only_in_stock(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['promotions']['giftRules'] = [['itemNumber' => 'GIFT']];
        $quote = $this->service()->quote($snapshot, 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 2, 'multiplier' => 1],
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 1, 'multiplier' => 1],
        ]);

        $this->assertSame(1.0, $quote['lines'][0]['bonusQuantity']);
        $this->assertSame(3.0, $quote['lines'][0]['baseQuantity']);
        $this->assertSame(0.06, $quote['lines'][0]['amounts']['net']);
        $this->assertSame(0.01, $quote['lines'][0]['amounts']['vat']);
        $this->assertSame(0.0, $quote['lines'][1]['amounts']['vat']);
        $this->assertSame(0.10, $quote['total']);
        $this->assertTrue($quote['giftEligibilityRequired']);
    }

    public function test_quote_fails_when_customer_vat_setup_is_missing(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['vatConfiguration']['setups'] = [];
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('No supported BC customer VAT setup');
        $this->service()->quote($snapshot, 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 1, 'multiplier' => 1],
        ]);
    }

    public function test_manual_price_is_quoted_with_vat_without_changing_bonus_quantity(): void
    {
        $quote = $this->service()->quote($this->snapshot(), 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 2, 'multiplier' => 1, 'unitPriceOverride' => 10],
        ]);

        $this->assertSame(0.03, $quote['lines'][0]['calculatedUnitPrice']);
        $this->assertSame(10.0, $quote['lines'][0]['unitPrice']);
        $this->assertTrue($quote['lines'][0]['manualPrice']);
        $this->assertSame(1.0, $quote['lines'][0]['bonusQuantity']);
        $this->assertSame(23.2, $quote['total']);
    }

    public function test_manual_price_must_be_finite_and_non_negative(): void
    {
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('invalid manual price');
        $this->service()->quote($this->snapshot(), 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 1, 'multiplier' => 1, 'unitPriceOverride' => -1],
        ]);
    }

    public function test_allowed_line_discount_is_included_in_the_quoted_vat_and_total(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['vatConfiguration']['items'][0]['unitPrice'] = 10;
        $quote = $this->service()->quote($snapshot, 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 2, 'multiplier' => 1, 'lineDiscountPercent' => 10],
        ]);

        $this->assertSame(10.0, $quote['lines'][0]['lineDiscountPercent']);
        $this->assertSame(2.0, $quote['lines'][0]['amounts']['discount']);
        $this->assertSame(20.88, $quote['total']);
    }

    public function test_a_line_discount_disallowed_by_bc_is_rejected(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['customers'][0]['allowLineDiscount'] = false;
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('does not allow a line discount');
        $this->service()->quote($snapshot, 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 1, 'multiplier' => 1, 'lineDiscountPercent' => 10],
        ]);
    }

    public function test_quote_does_not_infer_a_gift_without_live_confirmation(): void
    {
        $quote = $this->service()->quote($this->snapshot(), 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 1, 'multiplier' => 1],
        ]);
        $this->assertFalse($quote['giftEligibilityRequired']);
        $this->assertCount(1, $quote['lines']);
    }

    public function test_unknown_and_cash_gift_rules_still_block_checkout(): void
    {
        foreach ([
            [['unsupportedType' => 'itemGift']],
            [['unsupportedType' => 'itemGift', 'itemNumber' => '']],
            [['unsupportedType' => 'datedCashGift']],
        ] as $rules) {
            $snapshot = $this->snapshot();
            $snapshot['promotions']['giftRules'] = $rules;
            $quote = $this->service()->quote($snapshot, 'C1', '2026-12-16', [
                ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 2, 'multiplier' => 1],
            ]);
            $this->assertTrue($quote['giftEligibilityRequired']);
        }
    }

    public function test_quote_keeps_the_sale_unchanged_when_no_promotions_are_configured(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['promotions'] = ['items' => [], 'bonusRules' => [], 'giftRules' => []];
        $quote = $this->service()->quote($snapshot, 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 2, 'multiplier' => 1],
        ]);

        $this->assertFalse($quote['giftEligibilityRequired']);
        $this->assertSame(0.0, $quote['lines'][0]['bonusQuantity']);
        $this->assertSame(2.0, $quote['lines'][0]['baseQuantity']);
        $this->assertSame(0.07, $quote['total']);
    }

    public function test_quote_applies_quantity_break_and_selected_unit_bonus(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['vatConfiguration']['items'][0]['baseUnitOfMeasureCode'] = 'PCS';
        $snapshot['vatConfiguration']['units'][0]['qtyPerUnitOfMeasure'] = 10;
        $snapshot['prices'][] = [
            'itemNumber' => 'ITEM', 'salesTypeValue' => 2, 'salesCode' => '',
            'currencyCode' => '', 'startingDate' => '0001-01-01', 'endingDate' => '0001-01-01',
            'minimumQuantity' => 20, 'unitOfMeasureCode' => '', 'variantCode' => '', 'unitPrice' => 2,
            'priceIncludesVat' => false, 'vatBusinessPostingGroupPrice' => '',
            'allowLineDiscount' => true, 'allowInvoiceDiscount' => true,
        ];
        $quote = $this->service()->quote($snapshot, 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 2, 'multiplier' => 10],
        ]);

        $this->assertSame('sales_price', $quote['lines'][0]['source']);
        $this->assertSame(20.0, $quote['lines'][0]['unitPrice']);
        $this->assertSame(1.0, $quote['lines'][0]['bonusQuantity']);
        $this->assertSame(30.0, $quote['lines'][0]['baseQuantity']);
        $this->assertSame(46.4, $quote['total']);
    }

    public function test_litre_quantity_breaks_use_customer_currency_rounding(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['vatConfiguration']['localCurrencyCode'] = 'KSH';
        $snapshot['vatConfiguration']['customers'][0]['currencyCode'] = 'KSH';
        $snapshot['vatConfiguration']['currencies'][] = [
            'code' => 'KSH',
            'rounding' => ['currencyCode' => 'KSH', 'amountPrecision' => 1, 'unitAmountPrecision' => 0.01,
                'invoicePrecision' => 1, 'invoiceEnabled' => true, 'vatDirection' => 'Nearest', 'invoiceDirection' => 'Nearest'],
        ];
        $snapshot['vatConfiguration']['items'][0]['baseUnitOfMeasureCode'] = 'LTR';
        $snapshot['vatConfiguration']['units'][0]['code'] = 'LTR';
        foreach ([1 => 17.24138, 5 => 5.17241, 10 => 4.31034, 20 => 4.31034] as $minimum => $price) {
            $snapshot['prices'][] = [
                'itemNumber' => 'ITEM', 'salesTypeValue' => 2, 'salesCode' => '',
                'currencyCode' => '', 'startingDate' => '0001-01-01', 'endingDate' => '0001-01-01',
                'minimumQuantity' => $minimum, 'unitOfMeasureCode' => 'LTR', 'variantCode' => '', 'unitPrice' => $price,
                'priceIncludesVat' => false, 'vatBusinessPostingGroupPrice' => '',
                'allowLineDiscount' => true, 'allowInvoiceDiscount' => true,
            ];
        }
        foreach ([1 => 20.0, 5 => 30.0, 10 => 50.0, 20 => 100.0] as $quantity => $total) {
            $quote = $this->service()->quote($snapshot, 'C1', '2026-12-16', [
                ['itemNumber' => 'ITEM', 'unit' => 'LTR', 'quantity' => $quantity, 'multiplier' => 1],
            ]);
            $this->assertSame($total, $quote['total']);
        }
    }

    public function test_quote_keeps_the_sum_of_rounded_line_amounts_decimal(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['vatConfiguration']['items'][0]['unitPrice'] = 0.1;
        $snapshot['vatConfiguration']['setups'][0]['rate'] = 0;
        $snapshot['promotions']['bonusRules'] = [];
        $quote = $this->service()->quote($snapshot, 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 1, 'multiplier' => 1],
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 2, 'multiplier' => 1],
        ]);

        $this->assertSame(0.3, $quote['subtotal']);
        $this->assertSame(0.3, $quote['total']);
    }

    public function test_quote_rejects_overflowing_base_quantity(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['vatConfiguration']['items'][0]['baseUnitOfMeasureCode'] = 'PCS';
        $snapshot['vatConfiguration']['units'][0]['qtyPerUnitOfMeasure'] = 10;
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('invalid item or quantity');
        $this->service()->quote($snapshot, 'C1', '2026-12-16', [
            ['itemNumber' => 'ITEM', 'unit' => 'WHL', 'quantity' => 1e308, 'multiplier' => 10],
        ]);
    }

    private function service(): BusinessCentralCartQuoteService
    {
        return new BusinessCentralCartQuoteService(new BusinessCentralSalesPriceResolver(), new BusinessCentralBonusResolver());
    }

    private function snapshot(): array
    {
        return [
            'priceModel' => 'legacy', 'prices' => [], 'syncedAt' => '2026-12-16 12:00:00',
            'customers' => [['number' => 'C1', 'billToCustomerNumber' => '', 'customerPriceGroup' => '', 'allowLineDiscount' => true]],
            'vatConfiguration' => [
                'localCurrencyCode' => 'KES', 'currencies' => [],
                'rounding' => ['currencyCode' => '', 'amountPrecision' => 0.01, 'unitAmountPrecision' => 0.00001,
                    'invoicePrecision' => 0.01, 'invoiceEnabled' => false, 'vatDirection' => 'Nearest', 'invoiceDirection' => 'Nearest'],
                'customers' => [['number' => 'C1', 'businessGroup' => 'LOCAL', 'currencyCode' => '', 'taxAreaCode' => '']],
                'items' => [['number' => 'ITEM', 'productGroup' => 'STD', 'taxGroupCode' => '', 'unitPrice' => 0.03,
                    'baseUnitOfMeasureCode' => 'WHL', 'priceIncludesVat' => false,
                    'vatBusinessPostingGroupPrice' => '', 'allowInvoiceDiscount' => true]],
                'units' => [['itemNumber' => 'ITEM', 'code' => 'WHL', 'qtyPerUnitOfMeasure' => 1]],
                'setups' => [['businessGroup' => 'LOCAL', 'productGroup' => 'STD', 'rate' => 16,
                    'calculationType' => 'Normal VAT', 'vatIdentifier' => 'VAT16']],
            ],
            'promotions' => [
                'items' => [['number' => 'ITEM', 'allowBonus' => true]],
                'bonusRules' => [['itemNumber' => 'ITEM', 'entryNumber' => 1, 'minimumQuantity' => 2,
                    'maximumQuantity' => 2, 'bonusQuantity' => 1, 'unitOfMeasureCode' => 'WHL',
                    'startingDate' => '2026-12-01', 'endingDate' => '2026-12-31']],
                'giftRules' => [],
            ],
        ];
    }
}
