<?php

namespace App\Services;

use App\Exceptions\BusinessCentralConfigurationException;

class BusinessCentralRounding
{
    public function __construct(public array $settings)
    {
        foreach (['amountPrecision', 'unitAmountPrecision'] as $field) {
            if (! isset($settings[$field]) || ! is_numeric($settings[$field]) || $settings[$field] <= 0) {
                throw new BusinessCentralConfigurationException('Synchronize BC rounding settings using extension 1.11.0.0 or later.');
            }
        }
        foreach (['vatDirection', 'invoiceDirection'] as $field) {
            if (! in_array($settings[$field] ?? null, ['Nearest', 'Up', 'Down'], true)) {
                throw new BusinessCentralConfigurationException('BC returned an invalid rounding direction.');
            }
        }
        if (! isset($settings['invoiceEnabled']) || ! is_bool($settings['invoiceEnabled'])) {
            throw new BusinessCentralConfigurationException('BC returned invalid invoice rounding settings.');
        }
        if (! isset($settings['invoicePrecision']) || ! is_numeric($settings['invoicePrecision'])
            || $settings['invoicePrecision'] < 0 || ($settings['invoiceEnabled'] && $settings['invoicePrecision'] == 0)) {
            throw new BusinessCentralConfigurationException('BC returned invalid invoice rounding precision.');
        }
    }

    public static function amount(float $value, float $precision, string $direction = 'Nearest'): float
    {
        $units = round(abs($value) / $precision, 8);
        $rounded = $direction === 'Up' ? ceil($units) : ($direction === 'Down' ? floor($units) : round($units));

        return round(($value < 0 ? -1 : 1) * $rounded * $precision, 8);
    }

    public function lines(array $lines): array
    {
        $groups = [];
        $result = [];
        foreach ($lines as $key => $line) {
            if ($line['quantity'] <= 0 || $line['unitPrice'] < 0 || $line['discount'] < 0) {
                throw new BusinessCentralConfigurationException('BC VAT sale quantities must be positive and prices/discounts cannot be negative.');
            }
            $amount = self::amount($line['quantity'] * $line['unitPrice'], $this->settings['amountPrecision']);
            $discount = $line['discountType'] === 'percentage' ? $amount * $line['discount'] / 100 : $line['discount'] * $line['quantity'];
            $discount = self::amount($discount, $this->settings['amountPrecision']);
            if ($discount > $amount) {
                throw new BusinessCentralConfigurationException('The BC line discount exceeds the rounded line amount.');
            }
            $net = self::amount($amount - $discount, $this->settings['amountPrecision']);
            $group = $line['group'];
            $previous = $groups[$group] ?? ['net' => 0, 'vat' => 0];
            // BC rounds cumulative VAT for matching VAT identifier/tax-area/tax-group lines.
            $groupNet = $previous['net'] + $net;
            $groupVat = self::amount($groupNet * $line['rate'] / 100, $this->settings['amountPrecision'], $this->settings['vatDirection']);
            $vat = round($groupVat - $previous['vat'], 8);
            $groups[$group] = ['net' => $groupNet, 'vat' => $groupVat];
            $result[$key] = ['net' => $net, 'vat' => $vat, 'gross' => round($net + $vat, 8), 'discount' => $discount];
        }

        return $result;
    }

    public function total(float $subtotal): float
    {
        return $this->settings['invoiceEnabled']
            ? self::amount($subtotal, $this->settings['invoicePrecision'], $this->settings['invoiceDirection'])
            : $subtotal;
    }
}
