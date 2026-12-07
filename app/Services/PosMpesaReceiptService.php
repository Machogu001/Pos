<?php

namespace App\Services;

use App\MpesaPayment;
use App\Transaction;
use App\Utils\Util;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosMpesaReceiptService
{
    public function validateAndConsume(Transaction $transaction, array $payments, bool $unformat = true): void
    {
        $ids = array_filter(array_column($payments, 'mpesa_payment_id'));
        $references = array_filter(array_column($payments, 'mpesa_receipt_number'));
        if (empty($ids) && empty($references)) {
            return;
        }
        $receipts = MpesaPayment::whereNotNull('c2b_receipt_id')
            ->where(function ($query) use ($ids, $references) {
                $query->whereIn('id', $ids)->orWhereIn('mpesa_receipt_number', $references);
            })->orderBy('id')->lockForUpdate()->get();
        if ($receipts->isEmpty() && empty($ids)) {
            return;
        }
        if ($transaction->type !== 'sell' || $transaction->is_suspend) {
            $this->fail(__('payment.c2b_receipts_sale_only'));
        }
        if (DB::transactionLevel() === 0) {
            throw new \RuntimeException('M-Pesa receipt finalization requires a database transaction.');
        }
        $util = app(Util::class);
        $cents = fn ($amount) => (int) round(($unformat ? $util->num_uf($amount) : (float) $amount) * 100);
        $seen = [];
        $netPaid = 0;
        foreach ($payments as $payment) {
            $amount = $cents($payment['amount'] ?? 0);
            if ($amount < 0) {
                $this->fail(__('payment.c2b_amount_mismatch'));
            }
            $isReturn = ! empty($payment['is_return']);
            $netPaid += $isReturn ? -$amount : $amount;
            if ($isReturn && $amount > 0 && ($payment['method'] ?? '') !== 'cash') {
                $this->fail(__('payment.c2b_cash_change_only'));
            }
            $receipt = ! empty($payment['mpesa_payment_id'])
                ? $receipts->firstWhere('id', $payment['mpesa_payment_id'])
                : $receipts->firstWhere('mpesa_receipt_number', $payment['mpesa_receipt_number'] ?? '');
            if (! $receipt && ! empty($payment['mpesa_payment_id'])) {
                $this->fail(__('payment.mpesa_not_confirmed'));
            }
            if (! $receipt) {
                continue;
            }
            if ($isReturn || ($payment['method'] ?? '') !== 'mpesa' || isset($seen[$receipt->id])) {
                $this->fail(__('payment.mpesa_already_used'));
            }
            $seen[$receipt->id] = true;
            if ((int) $receipt->business_id !== (int) $transaction->business_id
                || (int) $receipt->pos_location_id !== (int) $transaction->location_id) {
                $this->fail(__('payment.pos_mpesa_wrong_branch'));
            }
            if ($receipt->transaction_status !== 'paid' || $receipt->payment_type !== MpesaPayment::TYPE_SELL) {
                $this->fail(__('payment.mpesa_not_confirmed'));
            }
            if ($receipt->consumed_by_transaction_id && (int) $receipt->consumed_by_transaction_id !== (int) $transaction->id) {
                $this->fail(__('payment.mpesa_already_used'));
            }
            if ($amount !== (int) round((float) $receipt->amount * 100)
                || ($payment['mpesa_receipt_number'] ?? '') !== $receipt->mpesa_receipt_number
                || ! empty($payment['checkout_request_id'])) {
                $this->fail(__('payment.c2b_amount_mismatch'));
            }
        }
        if ($netPaid !== (int) round((float) $transaction->final_total * 100)) {
            $this->fail(__('payment.c2b_balance_required'));
        }
        foreach (array_keys($seen) as $id) {
            $receipts->firstWhere('id', $id)->update([
                'consumed_by_transaction_id' => $transaction->id,
                'consumed_at' => now(),
            ]);
        }
    }

    private function fail(string $message): void
    {
        throw ValidationException::withMessages(['payment' => $message]);
    }
}
