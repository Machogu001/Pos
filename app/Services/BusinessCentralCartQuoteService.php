<?php

namespace App\Services;

use App\Exceptions\BusinessCentralConfigurationException;

class BusinessCentralCartQuoteService
{
    public function __construct(
        private BusinessCentralSalesPriceResolver $prices,
        private BusinessCentralBonusResolver $bonuses
    ) {
    }

    /**
     * Quote charged quantities in selected units using one validated BC snapshot.
     */
    public function quote(array $snapshot, string $customerNumber, string $date, array $items): array
    {
        if ($items === []) {
            throw new BusinessCentralConfigurationException('A BC price quote requires at least one item.');
        }
        $configuration = $snapshot['vatConfiguration'];
        $customer = $this->find($configuration['customers'], 'number', $customerNumber);
        if (! $customer || ! is_string($customer['businessGroup'] ?? null)
            || ! is_string($customer['currencyCode'] ?? null) || ! is_string($customer['taxAreaCode'] ?? null)) {
            throw new BusinessCentralConfigurationException('BC customer '.$customerNumber.' has invalid quote VAT settings. Synchronize BC prices again.');
        }
        $roundingSettings = $configuration['rounding'];
        if ($customer['currencyCode'] !== '') {
            if ($customer['currencyCode'] !== $configuration['localCurrencyCode']) {
                throw new BusinessCentralConfigurationException('BC price quotes support only local currency.');
            }
            $currency = $this->find($configuration['currencies'], 'code', $customer['currencyCode']);
            if (! $currency || ! is_array($currency['rounding'] ?? null)) {
                throw new BusinessCentralConfigurationException('BC customer currency rounding is missing. Synchronize BC prices again.');
            }
            $roundingSettings = $currency['rounding'];
        }
        $rounding = new BusinessCentralRounding($roundingSettings);
        $lines = [];
        $roundingLines = [];
        foreach ($items as $key => $line) {
            if (! is_array($line) || ! is_string($line['itemNumber'] ?? null) || trim($line['itemNumber']) === ''
                || ! is_string($line['unit'] ?? null) || trim($line['unit']) === ''
                || ! isset($line['quantity'], $line['multiplier']) || ! is_numeric($line['quantity']) || ! is_numeric($line['multiplier'])) {
                throw new BusinessCentralConfigurationException('BC price quote contains an invalid item or quantity.');
            }
            $itemNumber = $line['itemNumber'];
            $unit = $line['unit'];
            $quantity = (float) $line['quantity'];
            $multiplier = (float) $line['multiplier'];
            if (! is_finite($quantity) || ! is_finite($multiplier)
                || ! is_finite($quantity * $multiplier)) {
                throw new BusinessCentralConfigurationException('BC price quote contains an invalid item or quantity.');
            }
            $item = $this->find($configuration['items'], 'number', $itemNumber);
            if (! $item || ! is_string($item['productGroup'] ?? null) || ! is_string($item['taxGroupCode'] ?? null)) {
                throw new BusinessCentralConfigurationException('BC item '.$itemNumber.' has invalid quote VAT settings. Synchronize BC prices again.');
            }
            $setup = null;
            foreach ($configuration['setups'] as $candidate) {
                if ($candidate['businessGroup'] === $customer['businessGroup'] && $candidate['productGroup'] === $item['productGroup']) {
                    $setup = $candidate;
                    break;
                }
            }
            if (! $setup || ($setup['calculationType'] ?? null) !== 'Normal VAT'
                || ! is_numeric($setup['rate'] ?? null) || ! is_string($setup['vatIdentifier'] ?? null)) {
                throw new BusinessCentralConfigurationException('No supported BC customer VAT setup exists for item '.$itemNumber.'.');
            }
            $discount = $line['lineDiscountPercent'] ?? 0;
            if (! is_numeric($discount) || ! is_finite((float) $discount)
                || (float) $discount < 0 || (float) $discount > 100) {
                throw new BusinessCentralConfigurationException('BC price quote contains an invalid line discount.');
            }
            $discount = (float) $discount;
            $price = $this->prices->quoteSnapshot($snapshot, $itemNumber, $customerNumber, $unit, $quantity, $multiplier, $date, $discount);
            if ($discount > 0 && ! $price['allowLineDiscount']) {
                throw new BusinessCentralConfigurationException('BC does not allow a line discount for item '.$itemNumber.'.');
            }
            if (array_key_exists('unitPriceOverride', $line)) {
                if (! is_numeric($line['unitPriceOverride']) || ! is_finite((float) $line['unitPriceOverride'])
                    || (float) $line['unitPriceOverride'] < 0) {
                    throw new BusinessCentralConfigurationException('BC price quote contains an invalid manual price.');
                }
                $price['calculatedUnitPrice'] = $price['unitPrice'];
                $price['unitPrice'] = (float) $line['unitPriceOverride'];
                $price['manualPrice'] = true;
            }
            $bonus = $this->bonuses->resolve($snapshot['promotions'], $itemNumber, $unit, $quantity, $date);
            $baseQuantity = ($quantity + $bonus) * $multiplier;
            if (! is_finite($baseQuantity) || ! is_finite($quantity * $price['unitPrice'])) {
                throw new BusinessCentralConfigurationException('BC price quote quantity or amount is too large.');
            }
            $group = json_encode([$setup['vatIdentifier'], $item['taxGroupCode'], $customer['taxAreaCode']], JSON_THROW_ON_ERROR);
            $roundingLines[$key] = [
                'quantity' => $quantity, 'unitPrice' => $price['unitPrice'],
                'discountType' => 'percentage', 'discount' => $discount, 'rate' => (float) $setup['rate'], 'group' => $group,
            ];
            $lines[$key] = $price + [
                'itemNumber' => $itemNumber, 'unit' => $unit, 'quantity' => $quantity, 'multiplier' => $multiplier,
                'bonusQuantity' => $bonus, 'baseQuantity' => $baseQuantity,
                'vatPercent' => (float) $setup['rate'], 'lineDiscountPercent' => $discount,
            ];
        }
        $amounts = $rounding->lines($roundingLines);
        foreach ($lines as $key => &$line) {
            $line['amounts'] = $amounts[$key];
        }
        unset($line);
        $subtotal = round(array_sum(array_column($amounts, 'gross')), 8);
        if (! is_finite($subtotal)) {
            throw new BusinessCentralConfigurationException('BC price quote total is too large.');
        }

        return [
            'lines' => $lines, 'subtotal' => $subtotal, 'total' => $rounding->total($subtotal),
            'giftEligibilityRequired' => $this->requiresGiftHandling($snapshot['promotions']['giftRules'], $items),
            'syncedAt' => $snapshot['syncedAt'],
        ];
    }

    private function requiresGiftHandling(array $rules, array $items): bool
    {
        foreach ($rules as $rule) {
            if (($rule['unsupportedType'] ?? null) !== 'itemGift'
                || ! is_string($rule['itemNumber'] ?? null) || trim($rule['itemNumber']) === '') {
                return true;
            }
            foreach ($items as $item) {
                if (mb_strtoupper(trim($item['itemNumber'])) === mb_strtoupper(trim($rule['itemNumber']))) {
                    return true;
                }
            }
        }

        return false;
    }

    private function find(array $rows, string $field, string $value): ?array
    {
        foreach ($rows as $row) {
            if (($row[$field] ?? null) === $value) {
                return $row;
            }
        }

        return null;
    }
}
