<?php

namespace App\Services;

use App\AdminSetting;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BusinessCentralPriceSnapshotService
{
    public function current(AdminSetting $settings): array
    {
        $businessId = (int) $settings->business_central_business_id;
        $companyId = trim((string) $settings->business_central_company_id);
        if (! $settings->business_central_enabled || $businessId <= 0 || $companyId === '') {
            throw new RuntimeException('Business Central price synchronization is not configured.');
        }

        $row = DB::table('business_central_price_snapshots')
            ->where('business_id', $businessId)
            ->where('company_id', $companyId)
            ->where('connection_key', $this->connectionKey($settings))
            ->first();
        if (! $row) {
            throw new RuntimeException('Synchronize Business Central sales prices before selling.');
        }
        if (! is_array(json_decode($row->prices, false, 512, JSON_THROW_ON_ERROR))
            || ! is_array(json_decode($row->customers, false, 512, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('The Business Central price snapshot is invalid. Synchronize again.');
        }
        $vatEnvelope = json_decode($row->vat_configuration, false, 512, JSON_THROW_ON_ERROR);
        $promotionEnvelope = json_decode($row->promotion_configuration, false, 512, JSON_THROW_ON_ERROR);
        foreach (['items', 'customers', 'setups', 'currencies', 'units'] as $field) {
            if (! is_object($vatEnvelope) || ! isset($vatEnvelope->{$field}) || ! is_array($vatEnvelope->{$field})) {
                throw new RuntimeException('The Business Central price VAT snapshot is invalid. Synchronize again.');
            }
        }
        foreach (['bonusRules', 'giftRules', 'items'] as $field) {
            if (! is_object($promotionEnvelope) || ! isset($promotionEnvelope->{$field}) || ! is_array($promotionEnvelope->{$field})) {
                throw new RuntimeException('The Business Central promotion snapshot is invalid. Synchronize again.');
            }
        }
        $prices = json_decode($row->prices, true, 512, JSON_THROW_ON_ERROR);
        $customers = json_decode($row->customers, true, 512, JSON_THROW_ON_ERROR);
        $vatConfiguration = json_decode($row->vat_configuration, true, 512, JSON_THROW_ON_ERROR);
        $promotions = json_decode($row->promotion_configuration, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($vatConfiguration)) {
            throw new RuntimeException('The Business Central price VAT snapshot is invalid. Synchronize again.');
        }
        if (! is_array($promotions)) {
            throw new RuntimeException('The Business Central promotion snapshot is invalid. Synchronize again.');
        }
        $this->validatePriceRows($row->price_model, $prices);
        $this->validateCustomers($customers);
        $this->validateVatConfiguration($vatConfiguration);
        $this->validatePromotions($promotions);

        return [
            'prices' => $prices,
            'priceModel' => $row->price_model,
            'customers' => $customers,
            'vatConfiguration' => $vatConfiguration,
            'promotions' => $promotions,
            'syncedAt' => $row->synced_at,
        ];
    }

    public function synchronize(AdminSetting $settings, BusinessCentralClient $client): int
    {
        $businessId = (int) $settings->business_central_business_id;
        $companyId = trim((string) $settings->business_central_company_id);
        $connectionKey = $this->connectionKey($settings);
        if (! $settings->business_central_enabled || $businessId <= 0 || $companyId === '') {
            throw new RuntimeException('Configure Business Central and its company before synchronizing sales prices.');
        }

        $priceModel = $this->priceModel($client->pricingCapabilities(), $companyId);
        $prices = $priceModel === 'extended' ? $client->priceListLines() : $client->salesPrices();
        $customers = $client->customerPriceContexts();
        $vatConfiguration = $client->vatConfiguration();
        $vatConfiguration['units'] = $client->itemUnits();
        $this->validatePriceRows($priceModel, $prices);
        $this->validateCustomers($customers);
        $this->validateVatConfiguration($vatConfiguration);
        $promotions = $client->promotionConfiguration();
        $needsPromotionItems = ! empty($promotions['bonusRules']);
        foreach (($promotions['giftRules'] ?? []) as $rule) {
            if (! is_array($rule) || ! array_key_exists('unsupportedType', $rule)) {
                $needsPromotionItems = true;
                break;
            }
        }
        $promotions['items'] = $needsPromotionItems ? $client->itemPromotions() : [];
        $this->validatePromotions($promotions);
        if ($this->priceModel($client->pricingCapabilities(), $companyId) !== $priceModel) {
            throw new RuntimeException('Business Central pricing calculation changed during synchronization. Synchronize again.');
        }
        $encodedPrices = json_encode($prices, JSON_THROW_ON_ERROR);
        $encodedCustomers = json_encode($customers, JSON_THROW_ON_ERROR);
        $encodedVatConfiguration = json_encode($vatConfiguration, JSON_THROW_ON_ERROR);
        $encodedPromotions = json_encode($promotions, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($settings, $businessId, $companyId, $connectionKey, $priceModel, $encodedPrices, $encodedCustomers, $encodedVatConfiguration, $encodedPromotions) {
            $current = AdminSetting::whereKey($settings->id)->lockForUpdate()->firstOrFail();
            if (! $current->business_central_enabled
                || (int) $current->business_central_business_id !== $businessId
                || trim((string) $current->business_central_company_id) !== $companyId
                || trim((string) $settings->business_central_company_id) !== $companyId
                || $this->connectionKey($current) !== $connectionKey
                || $this->connectionKey($settings) !== $connectionKey) {
                throw new RuntimeException('Business Central company settings changed during price synchronization. Synchronize again.');
            }

            DB::table('business_central_price_snapshots')->updateOrInsert(
                ['business_id' => $businessId],
                [
                    'company_id' => $companyId,
                    'connection_key' => $connectionKey,
                    'price_model' => $priceModel,
                    'prices' => $encodedPrices,
                    'customers' => $encodedCustomers,
                    'vat_configuration' => $encodedVatConfiguration,
                    'promotion_configuration' => $encodedPromotions,
                    'synced_at' => now(),
                ]
            );
        });

        return count($prices);
    }

    private function priceModel(array $capabilities, string $companyId): string
    {
        if (($capabilities['success'] ?? null) !== true || ! is_bool($capabilities['extendedPriceCalculation'] ?? null)
            || ! is_string($capabilities['companyId'] ?? null) || trim($capabilities['companyId']) === '') {
            throw new RuntimeException('Business Central returned invalid pricing calculation capabilities.');
        }
        if (strcasecmp(trim($capabilities['companyId'], "{} \t\n\r\0\x0B"), trim($companyId, "{} \t\n\r\0\x0B")) !== 0) {
            throw new RuntimeException('Business Central pricing and sales codeunit endpoints use different companies.');
        }

        return $capabilities['extendedPriceCalculation'] ? 'extended' : 'legacy';
    }

    private function validatePriceRows(string $model, array $prices): void
    {
        if ($model === 'legacy') {
            $this->validatePrices($prices);
            return;
        }
        if ($model !== 'extended') {
            throw new RuntimeException('Business Central price snapshot has an unknown calculation model.');
        }
        $ids = [];
        foreach ($prices as $price) {
            if (! is_array($price)) {
                throw new RuntimeException('Business Central returned an invalid price list line.');
            }
            foreach (['id', 'priceListCode', 'sourceNumber', 'parentSourceNumber', 'sourceId', 'assetNumber',
                'assetId', 'variantCode', 'currencyCode', 'startingDate', 'endingDate', 'unitOfMeasureCode',
                'vatBusinessPostingGroupPrice', 'vatProductPostingGroup'] as $field) {
                if (! array_key_exists($field, $price) || ! is_string($price[$field])) {
                    throw new RuntimeException('Business Central returned an invalid price list '.$field.'.');
                }
            }
            if (trim($price['id']) === '' || isset($ids[$price['id']])) {
                throw new RuntimeException('Business Central returned an invalid or duplicate price list line.');
            }
            $ids[$price['id']] = true;
            foreach (['lineNumber', 'sourceTypeValue', 'sourceGroupValue', 'assetTypeValue', 'amountTypeValue'] as $field) {
                if (! isset($price[$field]) || ! is_int($price[$field]) || ($field === 'lineNumber' && $price[$field] <= 0)) {
                    throw new RuntimeException('Business Central returned an invalid price list '.$field.'.');
                }
            }
            foreach (['minimumQuantity', 'unitPrice', 'lineDiscountPercent'] as $field) {
                if (! isset($price[$field]) || ! is_numeric($price[$field]) || ! is_finite((float) $price[$field])
                    || (float) $price[$field] < 0 || ($field === 'lineDiscountPercent' && (float) $price[$field] > 100)) {
                    throw new RuntimeException('Business Central returned an invalid price list '.$field.'.');
                }
            }
            foreach (['priceIncludesVat', 'allowLineDiscount', 'allowInvoiceDiscount'] as $field) {
                if (! array_key_exists($field, $price) || ! is_bool($price[$field])) {
                    throw new RuntimeException('Business Central returned an invalid price list '.$field.'.');
                }
            }
            foreach (['startingDate', 'endingDate'] as $field) {
                $this->validateDate($price[$field], 'price list '.$field);
            }
        }
    }

    private function connectionKey(AdminSetting $settings): string
    {
        return hash('sha256', json_encode([
            trim((string) $settings->business_central_api_url),
            trim((string) $settings->business_central_inventory_url),
            trim((string) $settings->business_central_sales_codeunit_url),
            trim((string) $settings->business_central_company_id),
        ], JSON_THROW_ON_ERROR));
    }

    private function validatePrices(array $prices): void
    {
        $ids = [];
        foreach ($prices as $price) {
            if (! is_array($price)) {
                throw new RuntimeException('Business Central returned an invalid sales price.');
            }
            foreach (['id', 'itemNumber', 'salesCode', 'currencyCode', 'startingDate', 'endingDate',
                'unitOfMeasureCode', 'variantCode', 'vatBusinessPostingGroupPrice'] as $field) {
                if (! array_key_exists($field, $price) || ! is_string($price[$field])) {
                    throw new RuntimeException('Business Central returned an invalid sales price '.$field.'.');
                }
            }
            if (trim($price['id']) === '' || trim($price['itemNumber']) === '' || isset($ids[$price['id']])
                || ! is_int($price['salesTypeValue'] ?? null)) {
                throw new RuntimeException('Business Central returned an invalid or duplicate sales price.');
            }
            $ids[$price['id']] = true;
            foreach (['minimumQuantity', 'unitPrice'] as $field) {
                if (! isset($price[$field]) || ! is_numeric($price[$field])
                    || ! is_finite((float) $price[$field]) || (float) $price[$field] < 0) {
                    throw new RuntimeException('Business Central returned an invalid sales price '.$field.'.');
                }
            }
            foreach (['priceIncludesVat', 'allowLineDiscount', 'allowInvoiceDiscount'] as $field) {
                if (! array_key_exists($field, $price) || ! is_bool($price[$field])) {
                    throw new RuntimeException('Business Central returned an invalid sales price '.$field.'.');
                }
            }
            foreach (['startingDate', 'endingDate'] as $field) {
                $this->validateDate($price[$field], 'sales price '.$field);
            }
        }
    }

    private function validateDate(string $date, string $field): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            throw new RuntimeException('Business Central returned an invalid '.$field.'.');
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        if (! checkdate($month, $day, $year)) {
            throw new RuntimeException('Business Central returned an invalid '.$field.'.');
        }
    }

    private function validateCustomers(array $customers): void
    {
        $numbers = [];
        foreach ($customers as $customer) {
            if (! is_array($customer)) {
                throw new RuntimeException('Business Central returned invalid customer pricing data.');
            }
            foreach (['id', 'number', 'customerPriceGroup', 'billToCustomerNumber'] as $field) {
                if (! isset($customer[$field]) || ! is_string($customer[$field])) {
                    throw new RuntimeException('Business Central returned invalid customer pricing '.$field.'.');
                }
            }
            if (! is_bool($customer['allowLineDiscount'] ?? null)) {
                throw new RuntimeException('Business Central returned invalid customer pricing allowLineDiscount.');
            }
            $number = mb_strtoupper(trim($customer['number']));
            if ($number === '' || trim($customer['id']) === '' || isset($numbers[$number])) {
                throw new RuntimeException('Business Central returned an invalid or duplicate customer pricing record.');
            }
            $numbers[$number] = true;
        }
    }

    private function validateVatConfiguration(array $configuration): void
    {
        if (($configuration['success'] ?? null) !== true
            || ! isset($configuration['localCurrencyCode']) || ! is_string($configuration['localCurrencyCode'])
            || ! isset($configuration['rounding']) || ! is_array($configuration['rounding'])
            || ($configuration['rounding']['currencyCode'] ?? null) !== '') {
            throw new RuntimeException('Business Central returned invalid pricing VAT and currency configuration.');
        }
        new BusinessCentralRounding($configuration['rounding']);
        foreach (['items', 'customers', 'setups', 'currencies', 'units'] as $field) {
            if (! isset($configuration[$field]) || ! is_array($configuration[$field])
                || array_values($configuration[$field]) !== $configuration[$field]) {
                throw new RuntimeException('Business Central returned invalid pricing '.$field.' configuration.');
            }

        }
        foreach (['items' => 'productGroup', 'customers' => 'businessGroup'] as $collection => $field) {
            $seen = [];
            foreach ($configuration[$collection] as $entry) {
                if (! is_array($entry) || ! isset($entry['number'], $entry[$field])
                    || ! is_string($entry['number']) || trim($entry['number']) === ''
                    || ! is_string($entry[$field]) || isset($seen[$entry['number']])
                    || ($collection === 'customers' && (! isset($entry['currencyCode']) || ! is_string($entry['currencyCode'])))) {
                    throw new RuntimeException('Business Central returned invalid pricing '.$collection.' data.');
                }
                if ($collection === 'items'
                    && (! isset($entry['unitPrice']) || ! is_numeric($entry['unitPrice'])
                        || ! is_finite((float) $entry['unitPrice']) || (float) $entry['unitPrice'] < 0
                        || ! is_string($entry['baseUnitOfMeasureCode'] ?? null)
                        || ! is_string($entry['vatBusinessPostingGroupPrice'] ?? null)
                        || ! is_bool($entry['priceIncludesVat'] ?? null) || ! is_bool($entry['allowInvoiceDiscount'] ?? null))) {
                    throw new RuntimeException('Business Central returned invalid item default pricing data.');
                }
                $seen[$entry['number']] = true;
            }
        }
        $seen = [];
        foreach ($configuration['setups'] as $setup) {
            if (! is_array($setup) || ! isset($setup['businessGroup'], $setup['productGroup'], $setup['rate'], $setup['calculationType'])
                || ! is_string($setup['businessGroup']) || ! is_string($setup['productGroup'])
                || ! is_string($setup['calculationType']) || ! is_numeric($setup['rate'])
                || ! is_finite((float) $setup['rate']) || (float) $setup['rate'] < 0 || (float) $setup['rate'] > 100) {
                throw new RuntimeException('Business Central returned invalid pricing VAT setup.');
            }
            $key = json_encode([$setup['businessGroup'], $setup['productGroup']], JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                throw new RuntimeException('Business Central returned duplicate pricing VAT setup.');
            }
            $seen[$key] = true;
        }
        $seen = [];
        foreach ($configuration['currencies'] as $currency) {
            if (! is_array($currency) || ! isset($currency['code'], $currency['rounding'])
                || ! is_string($currency['code']) || $currency['code'] === ''
                || ! is_array($currency['rounding'])
                || ($currency['rounding']['currencyCode'] ?? null) !== $currency['code']
                || isset($seen[$currency['code']])) {
                throw new RuntimeException('Business Central returned invalid pricing currency data.');
            }
            new BusinessCentralRounding($currency['rounding']);
            $seen[$currency['code']] = true;
        }
        $seen = [];
        $ids = [];
        foreach ($configuration['units'] as $unit) {
            if (! is_array($unit) || ! is_string($unit['id'] ?? null) || trim($unit['id']) === ''
                || ! is_string($unit['itemNumber'] ?? null) || trim($unit['itemNumber']) === ''
                || ! is_string($unit['code'] ?? null) || trim($unit['code']) === ''
                || ! isset($unit['qtyPerUnitOfMeasure']) || ! is_numeric($unit['qtyPerUnitOfMeasure'])
                || ! is_finite((float) $unit['qtyPerUnitOfMeasure']) || (float) $unit['qtyPerUnitOfMeasure'] <= 0) {
                throw new RuntimeException('Business Central returned invalid pricing unit data.');
            }
            $id = mb_strtoupper(trim($unit['id']));
            $key = json_encode([mb_strtoupper(trim($unit['itemNumber'])), mb_strtoupper(trim($unit['code']))], JSON_THROW_ON_ERROR);
            if (isset($seen[$key]) || isset($ids[$id])) {
                throw new RuntimeException('Business Central returned duplicate pricing units.');
            }
            $seen[$key] = true;
            $ids[$id] = true;
        }
    }

    private function validatePromotions(array $configuration): void
    {
        if (($configuration['success'] ?? null) !== true) {
            throw new RuntimeException('Business Central returned invalid promotion setup.');
        }
        if (! isset($configuration['items']) || ! is_array($configuration['items'])
            || array_values($configuration['items']) !== $configuration['items']) {
            throw new RuntimeException('Business Central returned invalid promotion item data.');
        }
        $itemNumbers = [];
        $itemIds = [];
        foreach ($configuration['items'] as $item) {
            if (! is_array($item) || ! is_string($item['id'] ?? null) || trim($item['id']) === ''
                || ! is_string($item['number'] ?? null) || trim($item['number']) === ''
                || ! is_bool($item['allowBonus'] ?? null) || ! is_bool($item['gift'] ?? null)) {
                throw new RuntimeException('Business Central returned an invalid promotion item.');
            }
            $number = mb_strtoupper(trim($item['number']));
            $id = mb_strtoupper(trim($item['id']));
            if (isset($itemNumbers[$number]) || isset($itemIds[$id])) {
                throw new RuntimeException('Business Central returned a duplicate promotion item.');
            }
            $itemNumbers[$number] = true;
            $itemIds[$id] = true;
        }
        foreach (['bonus' => 'Bonus', 'gift' => 'Gift'] as $name => $label) {
            $available = 'has'.$label.'Table';
            $rules = $name.'Rules';
            if (! is_bool($configuration[$available] ?? null) || ! isset($configuration[$rules])
                || ! is_array($configuration[$rules]) || array_values($configuration[$rules]) !== $configuration[$rules]
                || (! $configuration[$available] && $configuration[$rules] !== [])) {
                throw new RuntimeException('Business Central returned invalid '.$name.' setup.');
            }
            $seen = [];
            foreach ($configuration[$rules] as $rule) {
                if ($name === 'gift' && is_array($rule) && array_key_exists('unsupportedType', $rule)) {
                    $type = $rule['unsupportedType'];
                    $item = $rule['itemNumber'] ?? null;
                    if (! in_array($type, ['itemGift', 'datedCashGift'], true)
                        || (array_key_exists('itemNumber', $rule)
                            && ($type !== 'itemGift' || ! is_string($item) || count($rule) !== 2))
                        || (! array_key_exists('itemNumber', $rule) && count($rule) !== 1)) {
                        throw new RuntimeException('Business Central returned an invalid unsupported gift rule marker.');
                    }
                    $key = 'unsupported:'.json_encode([$type, $item === null ? null : mb_strtoupper(trim($item))], JSON_THROW_ON_ERROR);
                    if (isset($seen[$key])) {
                        throw new RuntimeException('Business Central returned a duplicate unsupported gift rule marker.');
                    }
                    $seen[$key] = true;
                    continue;
                }
                $numberField = $name === 'bonus' ? 'entryNumber' : 'lineNumber';
                $lowerField = $name === 'bonus' ? 'minimumQuantity' : 'minimumAmount';
                $upperField = $name === 'bonus' ? 'maximumQuantity' : 'maximumAmount';
                $quantityField = $name === 'bonus' ? 'bonusQuantity' : 'quantity';
                if (! is_array($rule) || ! is_string($rule['itemNumber'] ?? null) || trim($rule['itemNumber']) === ''
                    || ! is_int($rule[$numberField] ?? null) || $rule[$numberField] <= 0
                    || ($name === 'gift' && (! is_string($rule['unitOfMeasureCode'] ?? null) || trim($rule['unitOfMeasureCode']) === ''))) {
                    throw new RuntimeException('Business Central returned an invalid '.$name.' rule.');
                }
                if ($name === 'bonus') {
                    if (isset($rule['unitOfMeasureCode']) && ! is_string($rule['unitOfMeasureCode'])) {
                        throw new RuntimeException('Business Central returned an invalid bonus rule unit.');
                    }
                    foreach (['startingDate', 'endingDate'] as $field) {
                        if (array_key_exists($field, $rule)) {
                            if (! is_string($rule[$field])) {
                                throw new RuntimeException('Business Central returned an invalid bonus rule '.$field.'.');
                            }
                            if ($rule[$field] !== '') {
                                $this->validateDate($rule[$field], 'bonus rule '.$field);
                            }
                        }
                    }
                    $startingDate = $rule['startingDate'] ?? null;
                    $endingDate = $rule['endingDate'] ?? null;
                    if (is_string($startingDate) && is_string($endingDate)
                        && ! in_array($startingDate, ['', '0001-01-01'], true)
                        && ! in_array($endingDate, ['', '0001-01-01'], true)
                        && $startingDate > $endingDate) {
                        throw new RuntimeException('Business Central returned an invalid bonus rule date range.');
                    }
                }
                if (! isset($itemNumbers[mb_strtoupper(trim($rule['itemNumber']))])) {
                    throw new RuntimeException('Business Central '.$name.' rule item '.$rule['itemNumber'].' is missing from promotion items.');
                }
                foreach ([$lowerField, $upperField, $quantityField] as $field) {
                    if (! isset($rule[$field]) || ! is_numeric($rule[$field]) || ! is_finite((float) $rule[$field])
                        || (float) $rule[$field] < 0) {
                        throw new RuntimeException('Business Central returned an invalid '.$name.' rule '.$field.'.');
                    }
                }
                $hasUpperLimit = $name !== 'bonus' || (float) $rule[$upperField] > 0;
                if (($hasUpperLimit && (float) $rule[$lowerField] > (float) $rule[$upperField])
                    || ($name === 'gift' && (float) $rule[$quantityField] <= 0)) {
                    throw new RuntimeException('Business Central returned an invalid '.$name.' rule range or quantity.');
                }
                $key = $name === 'bonus'
                    ? [$rule['itemNumber'], $rule[$numberField]]
                    : [(float) $rule[$lowerField], (float) $rule[$upperField], $rule[$numberField]];
                $key = json_encode($key, JSON_THROW_ON_ERROR);
                if (isset($seen[$key])) {
                    throw new RuntimeException('Business Central returned duplicate '.$name.' rules.');
                }
                $seen[$key] = true;
            }
        }
    }
}
