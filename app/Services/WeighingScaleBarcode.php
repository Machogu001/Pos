<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class WeighingScaleBarcode
{
    public function parse(string $barcode, array $settings, bool $allowDecimal = true): array
    {
        $prefix = (string) ($settings['label_prefix'] ?? '');
        $totalQuantityDigits = ! empty($settings['quantity_length_includes_decimals']);
        // Existing length dropdowns store zero-based option keys, not labels.
        $skuLength = $this->length($settings, 'product_sku_length', 0, 8);
        $quantityLength = $this->length($settings, 'qty_length', 0, $totalQuantityDigits ? 8 : 4);
        $decimalLength = $this->length($settings, 'qty_length_decimal', -1, 3);
        if ($skuLength === null || $quantityLength === null || $decimalLength === null
            || ! preg_match('/^[0-9]*$/D', $prefix)
            || ($totalQuantityDigits && $decimalLength > $quantityLength)) {
            $this->invalid($totalQuantityDigits ? 'weighing_scale_layout_invalid' : 'weighing_ean13_layout_invalid');
        }
        $quantityDigitsLength = $quantityLength + ($totalQuantityDigits ? 0 : $decimalLength);
        $dataLength = strlen($prefix) + $skuLength + $quantityDigitsLength;
        if (! $totalQuantityDigits && $dataLength !== 12) {
            $this->invalid('weighing_ean13_layout_invalid');
        }
        if (! preg_match('/^[0-9]+$/D', $barcode) || strlen($barcode) !== $dataLength + 1) {
            if (! $totalQuantityDigits) {
                $this->invalid('weighing_ean13_invalid');
            }
            throw ValidationException::withMessages([
                'weighing_scale_barcode' => __('lang_v1.weighing_scale_length_invalid', ['digits' => $dataLength + 1]),
            ]);
        }
        if (! str_starts_with($barcode, $prefix)) {
            throw ValidationException::withMessages(['weighing_scale_barcode' => __('lang_v1.prefix_did_not_match')]);
        }
        $sum = 0;
        for ($i = 0; $i < $dataLength; $i++) {
            $sum += (int) $barcode[$i] * (($dataLength - $i) % 2 === 0 ? 1 : 3);
        }
        if ((10 - $sum % 10) % 10 !== (int) $barcode[$dataLength]) {
            $this->invalid('weighing_ean13_checksum_invalid');
        }
        $sku = substr($barcode, strlen($prefix), $skuLength);
        $quantityDigits = substr($barcode, strlen($prefix) + $skuLength, $quantityDigitsLength);
        $quantity = (int) $quantityDigits / (10 ** ($totalQuantityDigits && ! $allowDecimal ? 0 : $decimalLength));
        if ($quantity <= 0) {
            $this->invalid('weighing_ean13_quantity_invalid');
        }

        $skuPrefix = trim((string) ($settings['product_sku_prefix'] ?? ''));

        return [
            'sku' => $skuPrefix.$sku,
            'unpadded_sku' => $skuPrefix.(ltrim($sku, '0') ?: '0'),
            'quantity' => $quantity,
        ];
    }

    private function length(array $settings, string $key, int $min, int $max): ?int
    {
        $value = filter_var($settings[$key] ?? null, FILTER_VALIDATE_INT);

        return $value !== false && $value >= $min && $value <= $max ? $value + 1 : null;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['weighing_scale_barcode' => __('lang_v1.'.$message)]);
    }
}
