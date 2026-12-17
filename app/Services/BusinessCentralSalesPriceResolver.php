<?php

namespace App\Services;

use App\Exceptions\BusinessCentralConfigurationException;

class BusinessCentralSalesPriceResolver
{
    /**
     * Resolve against the VAT and currency settings saved with the price snapshot.
     * A null result means no Sales Price row applies and the item price should be used.
     */
    public function resolveSnapshot(
        array $snapshot,
        string $item,
        string $customer,
        string $unit,
        float $quantity,
        float $unitMultiplier,
        string $date,
        float $lineDiscountPercent = 0.0
    ): ?array {
        return $this->resolveSnapshotPrice(
            $snapshot, $item, $customer, $unit, $quantity, $unitMultiplier, $date, $lineDiscountPercent, false
        );
    }

    /**
     * Return a matched sales price or the item price saved in the same snapshot.
     */
    public function quoteSnapshot(
        array $snapshot,
        string $item,
        string $customer,
        string $unit,
        float $quantity,
        float $unitMultiplier,
        string $date,
        float $lineDiscountPercent = 0.0
    ): array {
        return $this->resolveSnapshotPrice(
            $snapshot, $item, $customer, $unit, $quantity, $unitMultiplier, $date, $lineDiscountPercent, true
        );
    }

    private function resolveSnapshotPrice(
        array $snapshot,
        string $item,
        string $customer,
        string $unit,
        float $quantity,
        float $unitMultiplier,
        string $date,
        float $lineDiscountPercent,
        bool $useItemPrice
    ): ?array {
        $model = $snapshot['priceModel'] ?? null;
        if (! in_array($model, ['legacy', 'extended'], true)) {
            throw new BusinessCentralConfigurationException('BC pricing snapshot has an unknown calculation model.');
        }
        $configuration = $snapshot['vatConfiguration'];
        $vatItem = null;
        foreach ($configuration['items'] as $row) {
            if ($row['number'] === $item) {
                $vatItem = $row;
                break;
            }
        }
        if ($vatItem === null) {
            throw new BusinessCentralConfigurationException('BC item '.$item.' is missing from the pricing VAT snapshot. Synchronize BC prices again.');
        }
        if ($useItemPrice) {
            $this->validateSnapshotUnit($configuration, $vatItem, $item, $unit, $unitMultiplier);
        }

        $vatCustomer = null;
        foreach ($configuration['customers'] as $row) {
            if ($row['number'] === $customer) {
                $vatCustomer = $row;
                break;
            }
        }
        if ($vatCustomer === null) {
            throw new BusinessCentralConfigurationException('BC customer '.$customer.' is missing from the pricing VAT snapshot. Synchronize BC prices again.');
        }

        $currency = $vatCustomer['currencyCode'];
        $rounding = $configuration['rounding'];
        if ($currency !== '') {
            if ($currency !== $configuration['localCurrencyCode']) {
                throw new BusinessCentralConfigurationException('BC pricing supports only local currency '.$configuration['localCurrencyCode'].'. Customer document currency is '.$currency.'.');
            }
            $rounding = null;
            foreach ($configuration['currencies'] as $row) {
                if ($row['code'] === $currency) {
                    $rounding = $row['rounding'];
                    break;
                }
            }
            if ($rounding === null) {
                throw new BusinessCentralConfigurationException('BC currency '.$currency.' is missing from the pricing snapshot. Synchronize BC prices again.');
            }
        }

        $sourceVatRates = [];
        foreach ($configuration['setups'] as $row) {
            if ($row['productGroup'] === $vatItem['productGroup'] && $row['calculationType'] === 'Normal VAT') {
                $sourceVatRates[$row['businessGroup']] = $row['rate'];
            }
        }

        $resolver = $model === 'extended' ? 'resolveExtended' : 'resolve';

        $result = $this->{$resolver}(
            $snapshot, $item, $customer, $unit, $quantity, $unitMultiplier, $date,
            $currency, (float) $rounding['unitAmountPrecision'], $sourceVatRates, $lineDiscountPercent
        );
        if (! $useItemPrice) {
            return $result;
        }
        if ($result !== null) {
            return ['source' => 'sales_price'] + $result;
        }

        if (trim($unit) === '' || ! is_string($vatItem['baseUnitOfMeasureCode'] ?? null)
            || trim($vatItem['baseUnitOfMeasureCode']) === ''
            || ! isset($vatItem['unitPrice']) || ! is_numeric($vatItem['unitPrice'])
            || ! is_finite((float) $vatItem['unitPrice']) || (float) $vatItem['unitPrice'] < 0
            || ! is_bool($vatItem['priceIncludesVat'] ?? null)
            || ! is_string($vatItem['vatBusinessPostingGroupPrice'] ?? null)
            || ! is_bool($vatItem['allowInvoiceDiscount'] ?? null)) {
            throw new BusinessCentralConfigurationException('BC item '.$item.' has invalid default pricing. Synchronize BC prices again.');
        }
        $customerRow = $this->customer($snapshot['customers'], $customer);
        $billTo = trim($customerRow['billToCustomerNumber']) ?: $customerRow['number'];
        $billToRow = $this->customer($snapshot['customers'], $billTo);
        if (! is_bool($billToRow['allowLineDiscount'] ?? null)) {
            throw new BusinessCentralConfigurationException('BC customer '.$billTo.' has invalid discount settings. Synchronize BC prices again.');
        }
        $price = (float) $vatItem['unitPrice'];
        if ($vatItem['priceIncludesVat']) {
            $group = $vatItem['vatBusinessPostingGroupPrice'];
            if (! array_key_exists($group, $sourceVatRates) || ! is_numeric($sourceVatRates[$group])
                || ! is_finite((float) $sourceVatRates[$group]) || (float) $sourceVatRates[$group] < 0) {
                throw new BusinessCentralConfigurationException('No supported BC price VAT setup exists for item '.$item.' and group '.$group.'.');
            }
            $price /= 1 + (float) $sourceVatRates[$group] / 100;
        }

        return [
            'source' => 'item',
            'unitPrice' => BusinessCentralRounding::amount($price * $unitMultiplier, (float) $rounding['unitAmountPrecision']),
            'allowLineDiscount' => $billToRow['allowLineDiscount'],
            'allowInvoiceDiscount' => $vatItem['allowInvoiceDiscount'],
        ];
    }

    /**
     * Resolve legacy Sales Price rows for a local-currency, VAT-exclusive sale.
     * The caller supplies source VAT rates for this item's VAT product group.
     */
    public function resolve(
        array $snapshot,
        string $item,
        string $customer,
        string $unit,
        float $quantity,
        float $unitMultiplier,
        string $date,
        string $currency,
        float $unitPrecision,
        array $sourceVatRates,
        float $lineDiscountPercent = 0.0
    ): ?array {
        $this->validateInputs($quantity, $unitMultiplier, $unitPrecision, $lineDiscountPercent, $date);

        $customerRow = $this->customer($snapshot['customers'], $customer);
        $billTo = trim($customerRow['billToCustomerNumber']) ?: $customerRow['number'];
        $billToRow = $this->customer($snapshot['customers'], $billTo);
        $priceGroup = $billToRow['customerPriceGroup'];

        $rows = array_values(array_filter($snapshot['prices'], function ($row) use ($item, $unit, $quantity, $unitMultiplier, $date, $currency) {
            if ($row['itemNumber'] !== $item || $row['variantCode'] !== ''
                || ! in_array($row['currencyCode'], ['', $currency], true)
                || ! in_array($row['unitOfMeasureCode'], ['', $unit], true)
                || $row['startingDate'] > $date
                || ($row['endingDate'] !== '0001-01-01' && $row['endingDate'] < $date)) {
                return false;
            }

            $eligibleQuantity = $row['unitOfMeasureCode'] === '' ? $quantity * $unitMultiplier : $quantity;

            return (float) $row['minimumQuantity'] <= $eligibleQuantity;
        }));

        // BC's temporary Sales Price table uses its primary key when comparing equal candidates.
        usort($rows, function ($left, $right) {
            foreach (['itemNumber', 'salesTypeValue', 'salesCode', 'startingDate', 'currencyCode', 'variantCode', 'unitOfMeasureCode'] as $field) {
                $comparison = $field === 'salesTypeValue'
                    ? $left[$field] <=> $right[$field]
                    : strcmp($left[$field], $right[$field]);
                if ($comparison !== 0) {
                    return $comparison;
                }
            }

            return (float) $left['minimumQuantity'] <=> (float) $right['minimumQuantity'];
        });

        $best = null;
        foreach ($rows as $row) {
            $type = $row['salesTypeValue'];
            if ($type === 3 || ! in_array($type, [0, 1, 2], true)) {
                throw new BusinessCentralConfigurationException(
                    'BC campaign or custom sales price rules for item '.$item.' require supported campaign pricing.'
                );
            }
            $matches = ($type === 0 && $row['salesCode'] === $billTo)
                || ($type === 1 && $priceGroup !== '' && $row['salesCode'] === $priceGroup)
                || ($type === 2 && $row['salesCode'] === '');
            if (! $matches) {
                continue;
            }

            $price = (float) $row['unitPrice'];
            if ($row['priceIncludesVat']) {
                $group = $row['vatBusinessPostingGroupPrice'];
                if (! array_key_exists($group, $sourceVatRates) || ! is_numeric($sourceVatRates[$group])
                    || ! is_finite((float) $sourceVatRates[$group]) || (float) $sourceVatRates[$group] < 0) {
                    throw new BusinessCentralConfigurationException('No supported BC price VAT setup exists for item '.$item.' and group '.$group.'.');
                }
                $price /= 1 + (float) $sourceVatRates[$group] / 100;
            }
            if ($row['unitOfMeasureCode'] === '') {
                $price *= $unitMultiplier;
            }
            $price = BusinessCentralRounding::amount($price, $unitPrecision);
            $amount = $price * ($row['allowLineDiscount'] ? 1 - $lineDiscountPercent / 100 : 1);
            $currencySpecific = $row['currencyCode'] !== '';
            if ($best === null
                || (! $best['currencySpecific'] && $currencySpecific)
                || ((! $best['currencySpecific'] || $currencySpecific)
                    && ($best['unitPrice'] == 0 || $best['comparisonAmount'] > $amount))) {
                $best = [
                    'unitPrice' => $price,
                    'allowLineDiscount' => $row['allowLineDiscount'],
                    'allowInvoiceDiscount' => $row['allowInvoiceDiscount'],
                    'currencySpecific' => $currencySpecific,
                    'comparisonAmount' => $amount,
                ];
            }
        }

        if ($best === null) {
            return null;
        }
        unset($best['currencySpecific'], $best['comparisonAmount']);

        return $best;
    }

    private function resolveExtended(
        array $snapshot,
        string $item,
        string $customer,
        string $unit,
        float $quantity,
        float $unitMultiplier,
        string $date,
        string $currency,
        float $unitPrecision,
        array $sourceVatRates,
        float $lineDiscountPercent
    ): ?array {
        $this->validateInputs($quantity, $unitMultiplier, $unitPrecision, $lineDiscountPercent, $date);
        $customerRow = $this->customer($snapshot['customers'], $customer);
        $billTo = trim($customerRow['billToCustomerNumber']) ?: $customerRow['number'];
        $priceGroup = $this->customer($snapshot['customers'], $billTo)['customerPriceGroup'];
        $sources = [];
        foreach ($snapshot['prices'] as $row) {
            if ($row['variantCode'] !== '' || ! in_array($row['currencyCode'], ['', $currency], true)
                || ! in_array($row['unitOfMeasureCode'], ['', $unit], true)
                || $row['startingDate'] > $date
                || ($row['endingDate'] !== '0001-01-01' && $row['endingDate'] < $date)) {
                continue;
            }
            if ($row['assetTypeValue'] !== 10 || ! in_array($row['assetNumber'], ['', $item], true)) {
                if ($row['assetTypeValue'] === 20) {
                    throw new BusinessCentralConfigurationException('BC item discount group price lists require additional item pricing context.');
                }
                if (! in_array($row['assetTypeValue'], [10, 30, 40, 50, 60], true)) {
                    throw new BusinessCentralConfigurationException('BC custom price-list asset types require additional item pricing context.');
                }
                continue;
            }
            $type = $row['sourceTypeValue'];
            if (! in_array($type, [10, 11, 12], true)) {
                throw new BusinessCentralConfigurationException('BC campaign, contact, discount group or custom price lists require additional pricing context.');
            }
            if (($type === 10 && $row['sourceNumber'] !== '')
                || ($type === 11 && $row['sourceNumber'] !== $billTo)
                || ($type === 12 && ($priceGroup === '' || $row['sourceNumber'] !== $priceGroup))) {
                continue;
            }
            if (! in_array($row['amountTypeValue'], [0, 17, 20], true)) {
                throw new BusinessCentralConfigurationException('BC returned an unsupported price-list amount type.');
            }
            if ($row['amountTypeValue'] === 20 || ($row['amountTypeValue'] === 0 && (float) $row['lineDiscountPercent'] !== 0.0)) {
                throw new BusinessCentralConfigurationException('BC price-list line discounts require additional discount pricing context.');
            }
            $source = json_encode([$type, $row['sourceNumber']], JSON_THROW_ON_ERROR);
            $sources[$source][] = $row;
        }

        $candidates = [];
        foreach ($sources as $rows) {
            $hasSpecificItem = false;
            foreach ($rows as $row) {
                if ($row['assetNumber'] === $item) {
                    $hasSpecificItem = true;
                    break;
                }
            }
            foreach ($rows as $row) {
                if ($hasSpecificItem && $row['assetNumber'] === '') {
                    continue;
                }
                $eligibleQuantity = $row['unitOfMeasureCode'] === '' ? $quantity * $unitMultiplier : $quantity;
                if ((float) $row['minimumQuantity'] <= $eligibleQuantity) {
                    $candidates[] = $row;
                }
            }
        }
        usort($candidates, fn ($a, $b) => strcmp($a['priceListCode'], $b['priceListCode'])
            ?: $a['lineNumber'] <=> $b['lineNumber']);

        $best = null;
        foreach ($candidates as $row) {
            $price = (float) $row['unitPrice'];
            if ($price !== 0.0 && $row['priceIncludesVat']) {
                $group = $row['vatBusinessPostingGroupPrice'];
                if (! array_key_exists($group, $sourceVatRates) || ! is_numeric($sourceVatRates[$group])
                    || ! is_finite((float) $sourceVatRates[$group]) || (float) $sourceVatRates[$group] < 0) {
                    throw new BusinessCentralConfigurationException('No supported BC price VAT setup exists for item '.$item.' and group '.$group.'.');
                }
                $price /= 1 + (float) $sourceVatRates[$group] / 100;
            }
            if ($row['unitOfMeasureCode'] === '') {
                $price *= $unitMultiplier;
            }
            $price = BusinessCentralRounding::amount($price, $unitPrecision);
            $amount = $price * ($row['allowLineDiscount'] ? 1 - $lineDiscountPercent / 100 : 1);
            $currencySpecific = $row['currencyCode'] !== '';
            if ($best === null
                || (! $best['currencySpecific'] && $currencySpecific)
                || ((! $best['currencySpecific'] || $currencySpecific) && $best['comparisonAmount'] > $amount)) {
                $best = [
                    'unitPrice' => $price,
                    'allowLineDiscount' => $row['allowLineDiscount'],
                    'allowInvoiceDiscount' => $row['allowInvoiceDiscount'],
                    'currencySpecific' => $currencySpecific,
                    'comparisonAmount' => $amount,
                ];
            }
        }
        if ($best !== null) {
            unset($best['currencySpecific'], $best['comparisonAmount']);
        }

        return $best;
    }

    private function validateInputs(float $quantity, float $unitMultiplier, float $unitPrecision, float $lineDiscountPercent, string $date): void
    {
        if (! is_finite($quantity) || ! is_finite($unitMultiplier) || ! is_finite($unitPrecision)
            || ! is_finite($lineDiscountPercent) || $quantity <= 0 || $unitMultiplier <= 0 || $unitPrecision <= 0
            || $lineDiscountPercent < 0 || $lineDiscountPercent > 100
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            throw new BusinessCentralConfigurationException('Invalid BC sales price calculation inputs.');
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        if (! checkdate($month, $day, $year)) {
            throw new BusinessCentralConfigurationException('Invalid BC sales price calculation date.');
        }
    }

    private function validateSnapshotUnit(array $configuration, array $vatItem, string $item, string $unit, float $multiplier): void
    {
        if (trim($unit) === '' || ! is_finite($multiplier) || $multiplier <= 0
            || ! is_array($configuration['units'] ?? null)
            || ! is_string($vatItem['baseUnitOfMeasureCode'] ?? null)
            || trim($vatItem['baseUnitOfMeasureCode']) === '') {
            throw new BusinessCentralConfigurationException('BC unit settings for item '.$item.' are invalid. Synchronize BC prices again.');
        }
        foreach ($configuration['units'] as $row) {
            if ($row['itemNumber'] === $item && $row['code'] === $unit) {
                if (! is_numeric($row['qtyPerUnitOfMeasure']) || ! is_finite((float) $row['qtyPerUnitOfMeasure'])
                    || (float) $row['qtyPerUnitOfMeasure'] <= 0
                    || abs((float) $row['qtyPerUnitOfMeasure'] - $multiplier) > 0.00000001
                    || ($vatItem['baseUnitOfMeasureCode'] === $unit && $multiplier !== 1.0)) {
                    throw new BusinessCentralConfigurationException('BC unit conversion for item '.$item.' changed. Synchronize BC units and prices again.');
                }

                return;
            }
        }

        throw new BusinessCentralConfigurationException('BC unit '.$unit.' for item '.$item.' is missing from the price snapshot. Synchronize BC prices again.');
    }

    private function customer(array $customers, string $number): array
    {
        foreach ($customers as $customer) {
            if ($customer['number'] === $number) {
                return $customer;
            }
        }

        throw new BusinessCentralConfigurationException('BC customer '.$number.' is missing from the price snapshot. Synchronize BC prices again.');
    }
}
