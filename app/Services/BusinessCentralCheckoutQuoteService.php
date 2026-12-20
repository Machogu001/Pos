<?php

namespace App\Services;

use App\AdminSetting;
use App\Exceptions\BusinessCentralConfigurationException;

class BusinessCentralCheckoutQuoteService
{
    public function __construct(private BusinessCentralPosQuoteService $quotes)
    {
    }

    /**
     * Recalculate a submitted sale using server-owned item and unit data.
     * The returned pricing lines are internal values, not client-supplied fields.
     */
    public function validate(
        AdminSetting $settings,
        int $businessId,
        int $contactId,
        string $date,
        array $products,
        $submittedTotal,
        bool $canEditPrice,
        bool $canEditDiscount
    ): array {
        if ($products === []) {
            throw new BusinessCentralConfigurationException('A BC priced sale requires at least one item.');
        }
        $items = [];
        foreach ($products as $key => $product) {
            if (! is_array($product) || empty($product['variation_id']) || empty($product['product_id'])
                || empty($product['product_unit_id']) || ! array_key_exists('quantity', $product)
                || ! array_key_exists('unit_price', $product)) {
                throw new BusinessCentralConfigurationException('BC sale contains an invalid product or unit.');
            }
            $quantity = $this->number($product['quantity']);
            $unitPrice = $this->number($product['unit_price']);
            $discount = $this->number($product['line_discount_amount'] ?? 0);
            if ($quantity <= 0 || $unitPrice < 0 || $discount < 0) {
                throw new BusinessCentralConfigurationException('BC sale contains an invalid quantity, price or discount.');
            }
            $item = [
                'variation_id' => $product['variation_id'],
                'unit_id' => ! empty($product['sub_unit_id']) ? $product['sub_unit_id'] : $product['product_unit_id'],
                'quantity' => $quantity,
            ];
            if (! empty($product['bc_manual_price'])) {
                if (! $canEditPrice) {
                    throw new BusinessCentralConfigurationException('You are not allowed to edit the BC item price.');
                }
                $item['unit_price_override'] = $unitPrice;
            }
            if ($discount > 0) {
                if (empty($product['bc_manual_discount']) || ! $canEditDiscount) {
                    throw new BusinessCentralConfigurationException('A BC line discount requires an authorized manual edit.');
                }
                if (($product['line_discount_type'] ?? '') !== 'percentage') {
                    throw new BusinessCentralConfigurationException('Only percentage line discounts are supported for BC priced sales.');
                }
                $item['line_discount_percent'] = $discount;
            }
            $items[$key] = $item;
        }

        $quote = $this->quotes->quote($settings, $businessId, $contactId, $date, $items);
        if ($quote['giftEligibilityRequired']) {
            throw new BusinessCentralConfigurationException('BC gift eligibility is not yet available for checkout for this sale. Contact an administrator.');
        }
        $pricingLines = [];
        foreach ($products as $key => $product) {
            $line = $quote['lines'][$key];
            if ((int) $product['product_id'] !== $line['productId']
                || (int) $product['product_unit_id'] !== $line['baseUnitId']
                || ($product['product_type'] ?? null) !== $line['productType']
                || $line['productType'] === 'combo'
                || (bool) ($product['enable_stock'] ?? false) !== $line['enableStock']) {
                throw new BusinessCentralConfigurationException('A BC sale item changed. Remove and add it again.');
            }
            if (isset($product['base_unit_multiplier'])
                && abs($this->number($product['base_unit_multiplier']) - $line['multiplier']) > 0.00000001) {
                throw new BusinessCentralConfigurationException('A BC item unit conversion changed. Recalculate the sale.');
            }
            if (abs($this->number($product['unit_price']) - $line['unitPrice']) > 0.00001) {
                throw new BusinessCentralConfigurationException('A BC item price changed. Recalculate the sale before payment.');
            }
            $chargedBase = $line['quantity'] * $line['multiplier'];
            $bonusBase = $line['bonusQuantity'] * $line['multiplier'];
            if (! is_finite($chargedBase) || ! is_finite($bonusBase)
                || abs(round($chargedBase, 4) - $chargedBase) > 0.00000001
                || abs(round($bonusBase, 4) - $bonusBase) > 0.00000001) {
                throw new BusinessCentralConfigurationException(
                    'BC item '.$line['itemNumber'].' quantity cannot be represented in POS stock units'
                    .' (quantity: '.$line['quantity'].', unit: '.$line['unit'].', conversion: '.$line['multiplier']
                    .', bonus: '.$line['bonusQuantity'].'). Quantities must convert to at most four decimal places'
                    .' in base units. Check the quantity, BC unit conversion and bonus setup.'
                );
            }
            $pricingLines[$key] = [
                'multiplier' => $line['multiplier'],
                'bonusBaseQuantity' => round($bonusBase, 4),
            ];
        }
        if (abs($this->number($submittedTotal) - $quote['total']) > 0.00001) {
            throw new BusinessCentralConfigurationException('The BC sale total changed. Recalculate the sale before payment.');
        }

        return ['quote' => $quote, 'pricingLines' => $pricingLines];
    }

    public function validateVatAmounts(array $quote, array $products): void
    {
        $fields = [
            'bc_line_net_amount' => 'net',
            'bc_line_vat_amount' => 'vat',
            'bc_line_total' => 'gross',
            'bc_line_discount_amount' => 'discount',
        ];
        if (array_diff_key($products, $quote['lines']) || array_diff_key($quote['lines'], $products)) {
            throw new BusinessCentralConfigurationException('The BC price and VAT quotes have different sale lines. Synchronize and recalculate the sale.');
        }
        foreach ($products as $key => $product) {
            foreach ($fields as $field => $amount) {
                if (! array_key_exists($field, $product)
                    || abs($this->number($product[$field]) - $quote['lines'][$key]['amounts'][$amount]) > 0.00001) {
                    throw new BusinessCentralConfigurationException('BC price and VAT snapshots do not agree. Synchronize and recalculate the sale.');
                }
            }
        }
    }

    private function number($value): float
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new BusinessCentralConfigurationException('BC sale contains an invalid number.');
        }
        $currency = session('currency', []);
        $number = trim((string) $value);
        if (! empty($currency['thousand_separator'])) {
            $number = str_replace($currency['thousand_separator'], '', $number);
        }
        if (! empty($currency['decimal_separator'])) {
            $number = str_replace($currency['decimal_separator'], '.', $number);
        }
        if (! is_numeric($number) || ! is_finite((float) $number)) {
            throw new BusinessCentralConfigurationException('BC sale contains an invalid number.');
        }

        return (float) $number;
    }
}
