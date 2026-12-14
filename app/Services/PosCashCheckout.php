<?php

namespace App\Services;

use App\Business;
use App\Transaction;
use App\Utils\TransactionUtil;
use Illuminate\Validation\ValidationException;

class PosCashCheckout
{
    public function __construct(private TransactionUtil $transactionUtil)
    {
    }

    public function validateCreditSale(Transaction $transaction, array $payments, bool $isCreditSale = false, bool $unformat = true): void
    {
        if ($transaction->type !== 'sell' || $transaction->status !== 'final'
            || $transaction->is_direct_sale || $transaction->is_suspend) {
            return;
        }
        $settings = json_decode(Business::findOrFail($transaction->business_id)->pos_settings ?? '{}', true);
        $disabled = (bool) ($settings['disable_credit_sale_button'] ?? 1);
        $paid = 0;
        foreach ($payments as $payment) {
            $amount = $unformat ? $this->transactionUtil->num_uf($payment['amount'] ?? 0) : (float) ($payment['amount'] ?? 0);
            $paid += ! empty($payment['is_return']) ? -$amount : $amount;
        }
        if (($disabled && ($isCreditSale || round((float) $transaction->final_total - $paid, 8) > 0))
            || ($isCreditSale && auth()->user()->can('disable_credit_sale')
                && ! auth()->user()->can('admin') && ! auth()->user()->can('superadmin'))) {
            throw ValidationException::withMessages(['payment' => __('payment.pos_credit_sale_disabled')]);
        }
    }

    public function validateCardPayments(Transaction $transaction, array $payments, bool $unformat = true): void
    {
        if ($transaction->type !== 'sell' || $transaction->is_direct_sale) {
            return;
        }

        $settings = json_decode(Business::findOrFail($transaction->business_id)->pos_settings ?? '{}', true);
        if (empty($settings['disable_card'])) {
            return;
        }

        $existing = $transaction->payment_lines()->where('method', 'card')->get()->keyBy('id');
        $seen = [];
        foreach ($payments as $payment) {
            if (($payment['method'] ?? null) !== 'card') {
                continue;
            }
            $amount = $unformat ? $this->transactionUtil->num_uf($payment['amount'] ?? 0) : (float) ($payment['amount'] ?? 0);
            $id = $payment['payment_id'] ?? null;
            $previous = $id ? $existing->get($id) : null;
            if (! $previous || isset($seen[$id]) || ! is_finite($amount)
                || round($amount - (float) $previous->amount, 8) !== 0.0
                || (bool) ($payment['is_return'] ?? false) !== (bool) $previous->is_return) {
                throw ValidationException::withMessages(['payment' => __('payment.pos_card_disabled')]);
            }
            $seen[$id] = true;
        }
    }

    public function change(array $payments, float $total, string $changeMethod, bool $retainMpesaExcess = false): ?string
    {
        $cashRows = array_filter($payments, fn ($payment) => ($payment['method'] ?? null) === 'cash');
        if ($cashRows === []) {
            return $retainMpesaExcess ? '0' : null;
        }

        foreach ($cashRows as $payment) {
            $amount = $payment['amount'] ?? '';
            $currency = session('currency', []);
            $normalized = str_replace($currency['thousand_separator'] ?? '', '', (string) $amount);
            $normalized = str_replace($currency['decimal_separator'] ?? '', '.', $normalized);
            $tendered = $payment['cash_tendered'] ?? '';
            $normalizedTendered = str_replace($currency['thousand_separator'] ?? '', '', (string) $tendered);
            $normalizedTendered = str_replace($currency['decimal_separator'] ?? '', '.', $normalizedTendered);
            $amountValue = $this->transactionUtil->num_uf($amount);
            $tenderedValue = $this->transactionUtil->num_uf($tendered);
            if (! preg_match('/^\d+(?:\.\d{1,4})?$/D', $normalized)
                || ! preg_match('/^\d+(?:\.\d{1,4})?$/D', $normalizedTendered)
                || ! is_finite($amountValue) || ! is_finite($tenderedValue)
                || abs($amountValue - $tenderedValue) > 0.00000001
                || ($total > 0 && $amountValue <= 0)) {
                throw ValidationException::withMessages(['payment' => __('payment.cash_amount_required')]);
            }
        }

        $paid = 0.0;
        foreach ($payments as $payment) {
            $paid += $this->transactionUtil->num_uf($payment['amount'] ?? 0);
        }
        $difference = round($paid - $total, 8);
        if ($difference < 0) {
            throw ValidationException::withMessages(['payment' => __('payment.cash_balance_required')]);
        }
        if ($difference > 0 && $changeMethod !== 'cash') {
            throw ValidationException::withMessages(['payment' => __('payment.cash_change_only')]);
        }

        $change = max(0, $difference);
        if ($retainMpesaExcess) {
            $cash = array_sum(array_map(fn ($payment) => $this->transactionUtil->num_uf($payment['amount']), $cashRows));
            $change = min($change, $cash);
        }
        $fraction = explode('.', sprintf('%.4F', $change))[1];
        $precision = max((int) session('business.currency_precision', 2), strlen(rtrim($fraction, '0')));
        $currency = session('currency', []);

        return number_format($change, $precision, $currency['decimal_separator'] ?? '.', $currency['thousand_separator'] ?? ',');
    }
}
