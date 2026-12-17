<?php

namespace App\Services;

use App\AdminSetting;
use App\BusinessCentralMapping;
use App\Contact;
use App\Exceptions\BusinessCentralConfigurationException;
use App\ProductUnitConversion;
use App\Unit;
use App\Utils\ProductUtil;
use App\Variation;
use Illuminate\Database\QueryException;
use JsonException;
use RuntimeException;

class BusinessCentralPosQuoteService
{
    public function __construct(
        private BusinessCentralPriceSnapshotService $snapshots,
        private BusinessCentralCartQuoteService $quotes,
        private ProductUtil $products
    ) {
    }

    /**
     * Quote POS variation IDs and quantities expressed in the selected unit.
     */
    public function quote(AdminSetting $settings, int $businessId, int $contactId, string $date, array $items): array
    {
        if (! $settings->business_central_enabled
            || (int) $settings->business_central_business_id !== $businessId) {
            throw new BusinessCentralConfigurationException('Business Central is not enabled for this business.');
        }
        if (! $settings->business_central_price_snapshot_sync_enabled) {
            throw new BusinessCentralConfigurationException('Business Central price synchronization is disabled.');
        }
        $contact = Contact::where('business_id', $businessId)
            ->whereIn('type', ['customer', 'both'])
            ->find($contactId);
        if (! $contact) {
            throw new BusinessCentralConfigurationException('The selected customer was not found in this business.');
        }
        $mapping = BusinessCentralMapping::where('business_id', $businessId)
            ->where('entity_type', 'customer')
            ->where('local_id', $contactId)
            ->where('status', 'synced')
            ->value('bc_number');
        $customerNumber = trim((string) ($mapping ?: $contact->custom_field1));
        if ($customerNumber === '') {
            throw new BusinessCentralConfigurationException('The selected customer has no Business Central customer number.');
        }

        try {
            $snapshot = $this->snapshots->current($settings);
        } catch (QueryException $exception) {
            throw $exception;
        } catch (JsonException $exception) {
            throw new BusinessCentralConfigurationException(
                'The Business Central price snapshot is invalid. Synchronize again.', 0, $exception
            );
        } catch (RuntimeException $exception) {
            throw new BusinessCentralConfigurationException($exception->getMessage(), 0, $exception);
        }
        $quoteItems = [];
        $posLines = [];
        foreach ($items as $key => $line) {
            if (! is_array($line) || empty($line['variation_id']) || ! isset($line['quantity'])
                || ! is_numeric($line['quantity'])) {
                throw new BusinessCentralConfigurationException('BC price quote contains an invalid POS item or quantity.');
            }
            $variation = Variation::with('product')->whereHas('product', fn ($query) =>
                $query->where('business_id', $businessId))->find($line['variation_id']);
            if (! $variation || ! $variation->product) {
                throw new BusinessCentralConfigurationException('A selected POS item was not found in this business.');
            }
            $product = $variation->product;
            $itemNumber = trim((string) ($variation->sub_sku ?? $product->sku ?? ''));
            if ($itemNumber === '') {
                throw new BusinessCentralConfigurationException('A selected POS item has no Business Central item number.');
            }
            $unitId = $line['unit_id'] ?? $product->unit_id;
            $unit = Unit::where('business_id', $businessId)->find($unitId);
            if (! $unit || trim((string) $unit->short_name) === '') {
                throw new BusinessCentralConfigurationException('The selected POS unit was not found in this business.');
            }
            if ((int) $unit->id !== (int) $product->unit_id) {
                $conversion = ProductUnitConversion::where('business_id', $businessId)
                    ->where('product_id', $product->id)->where('unit_id', $unit->id)->first();
                if (! $conversion && (int) $unit->base_unit_id !== (int) $product->unit_id) {
                    throw new BusinessCentralConfigurationException('The selected unit is not available for item '.$itemNumber.'.');
                }
                $configuredMultiplier = $conversion ? $conversion->qty_per_base : $unit->base_unit_multiplier;
                if (! is_numeric($configuredMultiplier) || ! is_finite((float) $configuredMultiplier)
                    || (float) $configuredMultiplier <= 0) {
                    throw new BusinessCentralConfigurationException('The selected unit conversion is invalid for item '.$itemNumber.'.');
                }
            }
            $quoteItems[$key] = [
                'itemNumber' => $itemNumber,
                'unit' => trim((string) $unit->short_name),
                'quantity' => $line['quantity'],
                'multiplier' => $this->products->getProductUnitMultiplier(
                    $businessId, $product->id, $unit->id, $product->unit_id
                ),
            ];
            if (array_key_exists('unit_price_override', $line)) {
                $quoteItems[$key]['unitPriceOverride'] = $line['unit_price_override'];
            }
            if (array_key_exists('line_discount_percent', $line)) {
                $quoteItems[$key]['lineDiscountPercent'] = $line['line_discount_percent'];
            }
            $posLines[$key] = [
                'productId' => (int) $product->id,
                'variationId' => (int) $variation->id,
                'unitId' => (int) $unit->id,
                'baseUnitId' => (int) $product->unit_id,
                'productType' => $product->type,
                'enableStock' => (bool) $product->enable_stock,
            ];
        }

        $quote = $this->quotes->quote($snapshot, $customerNumber, $date, $quoteItems);
        foreach ($quote['lines'] as $key => &$line) {
            $line += $posLines[$key];
        }
        unset($line);
        $quote['warning'] = $settings->business_central_price_sync_failed
            ? 'Business Central price synchronization failed. Prices are from the last successful synchronization.'
            : null;

        return $quote;
    }
}
