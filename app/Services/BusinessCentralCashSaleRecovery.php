<?php

namespace App\Services;

use App\Utils\Util;
use App\Utils\TransactionUtil;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BusinessCentralCashSaleRecovery
{
    public function heldSubmission(string $reference, int $businessId): array
    {
        if (! preg_match('/\AP[0-9A-F]{40}\z/', $reference)) {
            throw new RuntimeException('Invalid original sale reference.');
        }

        $guard = DB::table('bc_sale_submission_guards')
            ->where('posting_key', $reference)->where('business_id', $businessId)->first();
        if (! $guard || $guard->status !== 'held' || $guard->transaction_id !== null
            || ! $guard->recovery_snapshot
            || DB::table('transactions')->where('bc_posting_key', $reference)->exists()) {
            throw new RuntimeException('The original submission is not an unsaved held sale.');
        }

        $snapshot = json_decode(Crypt::decryptString($guard->recovery_snapshot), true, 512, JSON_THROW_ON_ERROR);
        $products = array_values($snapshot['products'] ?? []);
        $payments = array_values(array_filter($snapshot['payment'] ?? [], fn ($payment) => isset($payment['amount'])));
        if (($snapshot['source'] ?? null) !== 'web' || ($snapshot['status'] ?? null) !== 'final'
            || count($products) !== 1 || ($products[0]['product_type'] ?? null) !== 'single'
            || count($payments) !== 1 || ($payments[0]['method'] ?? null) !== 'cash') {
            throw new RuntimeException('This recovery supports only a single-item cash sale. Reconcile this sale manually.');
        }
        $product = DB::table('products')->where('business_id', $businessId)->where('id', $products[0]['product_id'] ?? null)
            ->first(['type', 'unit_id', 'enable_stock', 'is_inactive']);
        if (! $product || $product->is_inactive || $product->type !== 'single'
            || (int) $product->unit_id !== (int) ($products[0]['product_unit_id'] ?? 0)
            || (int) $product->enable_stock !== (int) ($products[0]['enable_stock'] ?? -1)
            || (! empty($products[0]['sub_unit_id']) && (int) $products[0]['sub_unit_id'] !== (int) $product->unit_id)) {
            throw new RuntimeException('The original item or base unit is no longer available for automatic recovery.');
        }
        $this->assertNumberEquals($snapshot['change_return'] ?? null, '0', 'change');
        $this->assertNumberEquals($payments[0]['amount'] ?? null, $snapshot['final_total'] ?? null, 'cash amount');
        $this->assertNumberEquals($payments[0]['cash_tendered'] ?? null, $payments[0]['amount'] ?? null, 'cash tendered');

        return [$guard, $snapshot];
    }

    public function verifyInput(array $input, array $snapshot): void
    {
        if (($input['status'] ?? null) !== 'final' || ! empty($input['is_suspend'])
            || ! empty($input['is_credit_sale']) || ! empty($input['is_direct_sale'])) {
            throw new RuntimeException('Recovery requires a final, paid POS sale.');
        }
        foreach (['contact_id', 'location_id', 'discount_type', 'tax_rate_id', 'bc_routing_location_code', 'customer_kra_pin'] as $field) {
            if (trim((string) ($input[$field] ?? '')) !== trim((string) ($snapshot[$field] ?? ''))) {
                throw new RuntimeException('The recovered sale does not match the original '.$field.'.');
            }
        }
        foreach (['final_total', 'discount_amount', 'change_return'] as $field) {
            $this->assertNumberEquals($input[$field] ?? null, $snapshot[$field] ?? null, $field);
        }
        $lines = array_values($input['products'] ?? []);
        $original = array_values($snapshot['products'] ?? []);
        if (count($lines) !== 1 || count($original) !== 1) {
            throw new RuntimeException('The recovered sale must contain the original single item.');
        }
        foreach (['product_id', 'variation_id', 'product_unit_id', 'sub_unit_id', 'tax_id', 'line_discount_type', 'product_type', 'enable_stock'] as $field) {
            if ((string) ($lines[0][$field] ?? '') !== (string) ($original[0][$field] ?? '')) {
                throw new RuntimeException('The recovered item does not match the original '.$field.'.');
            }
        }
        foreach (['quantity', 'unit_price', 'unit_price_inc_tax', 'line_discount_amount', 'item_tax'] as $field) {
            $this->assertNumberEquals($lines[0][$field] ?? null, $original[0][$field] ?? null, $field);
        }
        if (! empty($lines[0]['combo']) || ! empty($lines[0]['modifier_price'])
            || ! empty($lines[0]['bonus_quantity'])) {
            throw new RuntimeException('Additional items or quantities cannot be added to this recovery.');
        }
        if (isset($lines[0]['base_unit_multiplier']) && $lines[0]['base_unit_multiplier'] !== '') {
            $this->assertNumberEquals($lines[0]['base_unit_multiplier'], '1', 'unit multiplier');
        }
        if (app(TransactionUtil::class)->calculateBonusQuantityForSellProduct(
            $lines[0], app(Util::class)->num_uf($lines[0]['quantity']), 1.0
        ) != 0) {
            throw new RuntimeException('Bonus quantities must be reconciled manually.');
        }
        foreach (['shipping_charges', 'packing_charge', 'additional_expense_value_1', 'additional_expense_value_2',
            'additional_expense_value_3', 'additional_expense_value_4', 'rp_redeemed'] as $field) {
            if (isset($input[$field]) && $input[$field] !== '') {
                $this->assertNumberEquals($input[$field], '0', $field);
            }
        }
        $payments = $this->nonzeroPayments($input['payment'] ?? []);
        $originalPayments = $this->nonzeroPayments($snapshot['payment'] ?? []);
        if (count($payments) !== 1 || count($originalPayments) !== 1 || ($payments[0]['method'] ?? null) !== 'cash') {
            throw new RuntimeException('The recovery must record the original cash payment only.');
        }
        foreach (['amount', 'cash_tendered'] as $field) {
            $this->assertNumberEquals($payments[0][$field] ?? null, $originalPayments[0][$field] ?? null, $field);
        }
    }

    public function complete(string $reference, int $businessId, int $adminId): void
    {
        DB::transaction(function () use ($reference, $businessId, $adminId) {
            $guard = DB::table('bc_sale_submission_guards')->where('posting_key', $reference)
                ->where('business_id', $businessId)->lockForUpdate()->first();
            if (! $guard) {
                throw new RuntimeException('The original sale guard is missing.');
            }

            $replacementKey = BusinessCentralSaleSubmission::recoverySaleKey($businessId, $reference);
            $sale = DB::table('transactions')->where('business_id', $businessId)
                ->where('bc_posting_key', $replacementKey)->first();
            if (! $sale) {
                return;
            }
            if ($guard->status === 'reconciled' && (int) $guard->transaction_id === (int) $sale->id) {
                return;
            }
            $mapping = DB::table('business_central_mappings')->where('business_id', $businessId)
                ->where('entity_type', 'sale')->where('local_id', $sale->id)->first();
            if ($guard->status !== 'held' || $guard->transaction_id !== null
                || ! $mapping || $mapping->status !== 'synced' || ! $mapping->bc_id || ! $mapping->bc_number) {
                throw new RuntimeException('The recovered sale must be reconciled before the original hold can be closed.');
            }

            DB::table('bc_sale_guard_resolutions')->insert([
                'posting_key' => $reference, 'business_id' => $businessId, 'admin_id' => $adminId,
                'transaction_id' => $sale->id,
                'reason' => 'Recovered as a new guarded sale after administrator confirmed BC posting had stopped, no invoice, shipment or payment existed for the original sale, and cash had already been collected.',
                'recovery_snapshot' => $guard->recovery_snapshot,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $changed = DB::table('bc_sale_submission_guards')->where('posting_key', $reference)
                ->where('status', 'held')->update([
                    'status' => 'reconciled', 'transaction_id' => $sale->id,
                    'last_error' => null, 'updated_at' => now(),
                ]);
            if ($changed !== 1) {
                throw new RuntimeException('The original hold changed during reconciliation.');
            }
        });
    }

    private function assertNumberEquals($actual, $expected, string $field): void
    {
        foreach ([$actual, $expected] as $value) {
            if (! is_scalar($value) || ! preg_match('/\A-?[0-9]+(?:[.,][0-9]+)*\z/', trim((string) $value))) {
                throw new RuntimeException('The recovery has an invalid '.$field.'.');
            }
        }
        $util = app(Util::class);
        if (abs($util->num_uf($actual) - $util->num_uf($expected)) > 0.000001) {
            throw new RuntimeException('The recovered sale does not match the original '.$field.'.');
        }
    }

    private function nonzeroPayments(array $payments): array
    {
        $result = [];
        foreach ($payments as $payment) {
            if (! is_array($payment)) {
                throw new RuntimeException('The recovery contains an invalid payment.');
            }
            if (! isset($payment['amount']) || $payment['amount'] === '') {
                continue;
            }
            $amount = $payment['amount'];
            if (! is_scalar($amount) || ! preg_match('/\A-?[0-9]+(?:[.,][0-9]+)*\z/', trim((string) $amount))) {
                throw new RuntimeException('The recovery contains an invalid payment amount.');
            }
            if (app(Util::class)->num_uf($amount) != 0) {
                $result[] = $payment;
            }
        }

        return $result;
    }
}
