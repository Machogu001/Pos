<?php

namespace App\Services;

use App\AdminSetting;
use App\BusinessCentralMapping;
use App\Contact;
use App\Exceptions\BusinessCentralConfigurationException;
use App\Product;
use App\TaxRate;
use App\Utils\Util;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BusinessCentralVatService
{
    public function __construct(protected AdminSetting $settings)
    {
    }

    public static function forCurrentSettings(): self
    {
        return new self(AdminSetting::first() ?? new AdminSetting());
    }

    public function enabledFor(int $businessId): bool
    {
        return $this->settings->business_central_enabled
            && $this->settings->business_central_vat_enabled
            && (int) $this->settings->business_central_business_id === $businessId;
    }

    public function import(BusinessCentralClient $client, int $creatorId): void
    {
        $configuration = $client->vatConfiguration();
        foreach (['items', 'customers', 'setups'] as $collection) {
            if (! isset($configuration[$collection]) || ! is_array($configuration[$collection])) {
                throw new BusinessCentralConfigurationException('BC returned invalid VAT configuration. Publish extension 1.10.0.0 or later.');
            }
            new BusinessCentralRounding($configuration['rounding'] ?? []);
            if (! isset($configuration['currencies'], $configuration['localCurrencyCode'])
                || ! is_array($configuration['currencies']) || ! is_string($configuration['localCurrencyCode'])
                || ($configuration['rounding']['currencyCode'] ?? null) !== '') {
                throw new BusinessCentralConfigurationException('Synchronize customer currency rounding using extension 1.12.0.0 or later.');
            }
            $currencyCodes = [];
            foreach ($configuration['currencies'] as $currency) {
                if (! isset($currency['code'], $currency['rounding']) || ! is_string($currency['code'])
                    || $currency['code'] === '' || isset($currencyCodes[$currency['code']])
                    || ($currency['rounding']['currencyCode'] ?? null) !== $currency['code']) {
                    throw new BusinessCentralConfigurationException('BC returned invalid or duplicate currency rounding settings.');
                }
                new BusinessCentralRounding($currency['rounding']);
                $currencyCodes[$currency['code']] = true;
            }
        }
        $previous = $this->settings->business_central_vat_configuration;
        $sameCompany = $this->matchesCompany($previous);
        $configuration['businessId'] = (int) $this->settings->business_central_business_id;
        $configuration['companyId'] = (string) $this->settings->business_central_company_id;
        DB::transaction(function () use (&$configuration, $previous, $sameCompany, $creatorId) {
            $pairs = [];
            foreach ($configuration['setups'] as &$setup) {
                if (! isset($setup['businessGroup'], $setup['productGroup'], $setup['rate'], $setup['calculationType'])
                    || ! is_string($setup['businessGroup']) || ! is_string($setup['productGroup'])
                    || ! is_numeric($setup['rate']) || $setup['rate'] < 0 || $setup['rate'] > 100
                    || ! isset($setup['vatIdentifier']) || ! is_string($setup['vatIdentifier'])) {
                    throw new BusinessCentralConfigurationException('BC returned an invalid VAT Posting Setup row.');
                }
                $key = json_encode([$setup['businessGroup'], $setup['productGroup']]);
                if (isset($pairs[$key])) {
                    throw new BusinessCentralConfigurationException('BC returned duplicate VAT Posting Setup combinations.');
                }
                $pairs[$key] = true;
                $old = $sameCompany ? collect($previous['setups'] ?? [])->first(fn ($row) =>
                    $row['businessGroup'] === $setup['businessGroup'] && $row['productGroup'] === $setup['productGroup']) : null;
                $tax = ! empty($old['taxId'])
                    ? TaxRate::where('business_id', $configuration['businessId'])->find($old['taxId'])
                    : null;
                $tax = $tax ?: new TaxRate();
                $tax->fill([
                    'business_id' => $configuration['businessId'],
                    'name' => $setup['productGroup'] === '' ? '(blank BC VAT group)' : $setup['productGroup'],
                    'amount' => $setup['rate'],
                    'is_tax_group' => 0,
                    'for_tax_group' => 0,
                    'created_by' => $tax->created_by ?: $creatorId,
                ])->save();
                $setup['taxId'] = $tax->id;
            }
            unset($setup);
            foreach (['items' => 'productGroup', 'customers' => 'businessGroup'] as $collection => $field) {
                $seen = [];
                foreach ($configuration[$collection] as $row) {
                    if (! isset($row['number'], $row[$field]) || ! is_string($row['number'])
                        || $row['number'] === '' || ! is_string($row[$field]) || isset($seen[$row['number']])) {
                        throw new BusinessCentralConfigurationException('BC returned invalid or duplicate VAT '.$collection.'.');
                    }
                    if ($collection === 'customers' && (! isset($row['currencyCode']) || ! is_string($row['currencyCode']))) {
                        throw new BusinessCentralConfigurationException('BC returned an invalid customer document currency. Publish extension 1.12.0.0 or later.');
                    }
                    if ($collection === 'items' && array_key_exists('lastDirectCost', $row)
                        && (! is_numeric($row['lastDirectCost']) || ! is_finite((float) $row['lastDirectCost']))) {
                        throw new BusinessCentralConfigurationException('BC returned an invalid last purchase cost for item '.$row['number'].'.');
                    }
                    $seen[$row['number']] = true;
                }
            }
            $this->settings->business_central_vat_configuration = $configuration;
            $this->settings->save();
        });
    }

    public function lastPurchaseCostFor(string $itemNumber, int $businessId): ?float
    {
        $configuration = $this->settings->business_central_vat_configuration;
        if (! $this->enabledFor($businessId) || ! $this->matchesCompany($configuration)) {
            return null;
        }
        $item = collect($configuration['items'])->firstWhere('number', $itemNumber);

        return isset($item['lastDirectCost']) ? (float) $item['lastDirectCost'] : null;
    }

    public function taxFor(string $itemNumber, ?int $customerId = null): array
    {
        $configuration = $this->settings->business_central_vat_configuration;
        if (! $this->matchesCompany($configuration)) {
            throw new BusinessCentralConfigurationException('Synchronize BC VAT Posting Setup before adding or posting sale items.');
        }
        $item = collect($configuration['items'])->firstWhere('number', $itemNumber);
        if (! $item) {
            throw new BusinessCentralConfigurationException('Synchronize BC VAT: item '.$itemNumber.' has no imported VAT Prod. Posting Group.');
        }
        $businessGroup = (string) $this->settings->business_central_vat_catalog_group;
        $taxAreaCode = '';
        if ($customerId !== null) {
            $customer = $this->customerFor($customerId);
            $businessGroup = $customer['businessGroup'];
            $taxAreaCode = $customer['taxAreaCode'] ?? '';
        }
        $setup = collect($configuration['setups'])->first(fn ($row) =>
            $row['businessGroup'] === $businessGroup && $row['productGroup'] === $item['productGroup']);
        if (! $setup) {
            $product = Product::where('business_id', $configuration['businessId'])->where('sku', $itemNumber)->first(['name']);
            $itemLabel = 'Item '.$itemNumber.($product ? ' ('.$product->name.')' : '');
            $productGroup = $item['productGroup'] === '' ? '(blank)' : $item['productGroup'];
            $businessGroupLabel = $businessGroup === '' ? '(blank)' : $businessGroup;
            if ($customerId !== null) {
                $contact = Contact::where('business_id', $configuration['businessId'])->find($customerId, ['name']);
                $groupSource = 'Customer '.($contact ? $contact->name.' ' : '').'(BC '.$customer['number'].')';
            } else {
                $groupSource = 'POS catalog setting (not a customer)';
            }
            throw new BusinessCentralConfigurationException(
                'No BC VAT Posting Setup exists for '.$itemLabel.': VAT product group '.$productGroup
                .'; '.$groupSource.' VAT business group '.$businessGroupLabel
                .'. Check these groups and the matching VAT Posting Setup in Business Central, then synchronize VAT.'
            );
        }
        if ($setup['calculationType'] !== 'Normal VAT') {
            throw new BusinessCentralConfigurationException('BC VAT calculation '.$setup['calculationType'].' is not supported for POS item '.$itemNumber.'.');
        }
        $tax = TaxRate::where('business_id', $configuration['businessId'])->find($setup['taxId']);
        if (! $tax || (float) $tax->amount !== (float) $setup['rate'] || $tax->is_tax_group) {
            throw new BusinessCentralConfigurationException('The imported BC Tax rate was changed or removed. Synchronize BC VAT again.');
        }

        $setup['group'] = json_encode([$setup['vatIdentifier'] ?? '', $item['taxGroupCode'] ?? '', $taxAreaCode]);

        return $setup;
    }

    protected function customerFor(int $customerId): array
    {
        $configuration = $this->settings->business_central_vat_configuration;
        if (! $this->matchesCompany($configuration)) {
            throw new BusinessCentralConfigurationException('Synchronize BC VAT Posting Setup before adding or posting sale items.');
        }
        $contact = Contact::where('business_id', $configuration['businessId'])->find($customerId);
        if (! $contact) {
            throw new BusinessCentralConfigurationException('Selected customer ID '.$customerId.' was not found in this business. Select an active customer before selling.');
        }
        $mappedNumber = BusinessCentralMapping::where('business_id', $configuration['businessId'])
            ->where('entity_type', 'customer')->where('local_id', $contact->id)
            ->where('status', 'synced')->value('bc_number');
        $number = trim((string) ($mappedNumber ?: $contact->custom_field1));
        if ($number === '') {
            throw new BusinessCentralConfigurationException('Customer '.$contact->name.' (POS ID '.$contact->id.') has no BC customer number. Synchronize BC customers and select a mapped customer.');
        }
        $customer = collect($configuration['customers'])->firstWhere('number', $number);
        if (! $customer) {
            throw new BusinessCentralConfigurationException('Customer '.$contact->name.' (BC '.$number.') has no imported BC VAT business group. Synchronize BC VAT configuration before selling to this customer.');
        }

        return $customer;
    }

    public function rounding(?int $customerId = null): BusinessCentralRounding
    {
        $configuration = $this->settings->business_central_vat_configuration;
        if (! $this->matchesCompany($configuration) || ! isset($configuration['currencies'], $configuration['localCurrencyCode'])) {
            throw new BusinessCentralConfigurationException('Synchronize customer currency rounding using extension 1.12.0.0 or later.');
        }
        if ($customerId === null) {
            return new BusinessCentralRounding($configuration['rounding'] ?? []);
        }
        $customer = $this->customerFor($customerId);
        if (! isset($customer['currencyCode']) || ! is_string($customer['currencyCode'])) {
            throw new BusinessCentralConfigurationException('Synchronize BC customer currency settings before selling.');
        }
        $code = $customer['currencyCode'];
        if ($code === '') {
            return new BusinessCentralRounding($configuration['rounding']);
        }
        if ($code !== $configuration['localCurrencyCode']) {
            throw new BusinessCentralConfigurationException('POS VAT sales support only BC local currency '.$configuration['localCurrencyCode'].'. Customer document currency is '.$code.'.');
        }
        $currency = collect($configuration['currencies'])->firstWhere('code', $code);
        if (! $currency) {
            throw new BusinessCentralConfigurationException('Synchronize BC currency rounding for '.$code.' before selling.');
        }

        return new BusinessCentralRounding($currency['rounding']);
    }

    public function validateSaleInput(int $businessId, array &$input): ?array
    {
        if (! $this->enabledFor($businessId)) {
            foreach ($input['products'] as &$line) {
                $line['bc_line_net_amount'] = null;
                $line['bc_line_vat_amount'] = null;
                $line['bc_line_total'] = null;
                $line['bc_line_discount_amount'] = null;
            }
            unset($line);

            return null;
        }
        try {
            $util = new Util();
            $rounding = $this->rounding((int) $input['contact_id']);
            if (! empty($input['tax_rate_id'])) {
                throw new BusinessCentralConfigurationException('BC VAT uses item taxes. Remove the additional invoice-level tax.');
            }
            foreach (['discount_amount', 'rp_redeemed_amount', 'shipping_charges', 'packing_charge',
                'additional_expense_value_1', 'additional_expense_value_2', 'additional_expense_value_3', 'additional_expense_value_4'] as $field) {
                if (abs($util->num_uf($input[$field] ?? 0)) > 0.00001) {
                    throw new BusinessCentralConfigurationException('BC VAT sales do not support additional invoice discounts, rewards or charges. Use item-line discounts.');
                }
            }
            $lines = [];
            $setups = [];
            foreach ($input['products'] as $key => $line) {
                $product = Product::where('business_id', $businessId)->findOrFail($line['product_id']);
                $setup = $this->taxFor($product->sku, (int) $input['contact_id']);
                $setups[$key] = $setup;
                $lines[$key] = [
                    'unitPrice' => $util->num_uf($line['unit_price']),
                    'quantity' => $util->num_uf($line['quantity'] ?? 0),
                    'discount' => $util->num_uf($line['line_discount_amount'] ?? 0),
                    'discountType' => $line['line_discount_type'] ?? 'fixed',
                    'rate' => $setup['rate'], 'group' => $setup['group'],
                ];
            }
            $amounts = $rounding->lines($lines);
            foreach ($input['products'] as $key => &$line) {
                $quantity = $lines[$key]['quantity'];
                if ((int) ($line['tax_id'] ?? 0) !== (int) $setups[$key]['taxId']
                    || abs($util->num_uf($line['unit_price_inc_tax']) - $amounts[$key]['gross'] / $quantity) > 0.00006
                    || abs($util->num_uf($line['item_tax'] ?? 0) - $amounts[$key]['vat'] / $quantity) > 0.00006
                    || ! isset($line['bc_line_total'])
                    || abs($util->num_uf($line['bc_line_total']) - $amounts[$key]['gross']) > 0.00001) {
                    $product = Product::findOrFail($line['product_id']);
                    throw new BusinessCentralConfigurationException('VAT or inclusive price for '.$product->sku.' does not match the customer BC VAT setup. Remove and add the item again.');
                }
                $line['bc_line_net_amount'] = $amounts[$key]['net'];
                $line['bc_line_vat_amount'] = $amounts[$key]['vat'];
                $line['bc_line_total'] = $amounts[$key]['gross'];
                $line['bc_line_discount_amount'] = $amounts[$key]['discount'];
            }
            unset($line);
            $subtotal = array_sum(array_column($amounts, 'gross'));
            $total = $rounding->total($subtotal);
            if (isset($input['final_total']) && abs($util->num_uf($input['final_total']) - $total) > 0.00001) {
                throw new BusinessCentralConfigurationException('POS total does not match BC rounding. Remove invoice-level discounts, charges or rewards, then recalculate the sale.');
            }
            if (isset($input['round_off_amount']) && abs($util->num_uf($input['round_off_amount']) - ($total - $subtotal)) > 0.00001) {
                throw new BusinessCentralConfigurationException('POS invoice rounding does not match BC. Recalculate the sale.');
            }

            return ['total_before_tax' => $subtotal, 'tax' => 0, 'discount' => 0, 'final_total' => $subtotal];
        } catch (BusinessCentralConfigurationException $e) {
            throw ValidationException::withMessages(['products' => $e->getMessage()]);
        }
    }

    protected function matchesCompany(?array $configuration): bool
    {
        return $configuration !== null
            && ($configuration['businessId'] ?? null) === (int) $this->settings->business_central_business_id
            && ($configuration['companyId'] ?? null) === (string) $this->settings->business_central_company_id;
    }
}
