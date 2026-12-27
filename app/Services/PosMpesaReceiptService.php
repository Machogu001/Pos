<?php

namespace App\Services;

use App\MpesaPayment;
use App\Transaction;
use App\User;
use App\Utils\Util;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PosMpesaReceiptService
{
    public function validateUniquePayments(Transaction $transaction, array $payments): void
    {
        $payments = array_filter($payments, fn ($payment) => ($payment['method'] ?? '') === 'mpesa');
        if (empty($payments)) {
            return;
        }
        $paymentIds = array_filter(array_column($payments, 'payment_id'));
        $existing = empty($paymentIds) ? collect() : $transaction->payment_lines()
            ->whereIn('id', $paymentIds)->get(['id', 'method', 'transaction_no'])->keyBy('id');
        $references = [];
        $ids = [];
        $lines = [];
        foreach ($payments as $payment) {
            $stored = $existing->get($payment['payment_id'] ?? null);
            $reference = $payment['mpesa_receipt_number'] ?? '';
            $checkout = $payment['checkout_request_id'] ?? '';
            $id = $payment['mpesa_payment_id'] ?? null;
            if (empty($reference) && empty($checkout) && empty($id) && $stored && $stored->method === 'mpesa') {
                $reference = $stored->transaction_no;
            }
            $references = array_merge($references, array_filter([$reference, $checkout]));
            if (! empty($id)) {
                $ids[] = $id;
            }
            $lines[] = [$id, $reference, $checkout];
        }
        if (empty($references) && empty($ids)) {
            return;
        }
        $records = MpesaPayment::where(function ($query) use ($ids, $references) {
            $query->whereIn('id', $ids)->orWhereIn('mpesa_receipt_number', $references)
                ->orWhereIn('checkout_request_id', $references);
        })->get();
        $seen = [];
        foreach ($lines as [$id, $reference, $checkout]) {
            $record = ! empty($id) ? $records->firstWhere('id', $id) : null;
            if (! $record && ! empty($reference)) {
                $record = $records->first(fn ($item) => (! empty($item->mpesa_receipt_number)
                    && strcasecmp($item->mpesa_receipt_number, $reference) === 0)
                    || (! empty($item->checkout_request_id) && strcasecmp($item->checkout_request_id, $reference) === 0));
            }
            if (! $record && ! empty($checkout)) {
                $record = $records->first(fn ($item) => ! empty($item->checkout_request_id)
                    && strcasecmp($item->checkout_request_id, $checkout) === 0);
            }
            if ($record && isset($seen[$record->id])) {
                $this->fail(__('payment.mpesa_already_used'));
            }
            if ($record) {
                $seen[$record->id] = true;
            }
        }
    }

    public function validateAndConsume(Transaction $transaction, array $payments, bool $unformat = true): void
    {
        $context = $this->approvalContext($transaction, $payments, $unformat);
        if ($context === null) {
            return;
        }
        if ($context['mpesa_excess_cents'] > 0) {
            $token = request()->input('mpesa_change_approval');
            $approval = is_string($token) && preg_match('/^[A-Za-z0-9]{64}$/D', $token)
                ? session()->pull('pos_mpesa_approvals.'.$token) : null;
            $confirmed = $context['retain_excess']
                ? request()->boolean('mpesa_excess_retained') && ! request()->boolean('mpesa_change_given')
                : request()->boolean('mpesa_change_given') && ! request()->boolean('mpesa_excess_retained');
            if (! $confirmed || ! is_array($approval)
                || ($approval['cashier_id'] ?? null) !== auth()->id()
                || ($approval['expires_at'] ?? 0) < now()->timestamp
                || ! hash_equals($context['signature'], $approval['signature'] ?? '')
                || (! empty($approval['sale_id']) && (int) $approval['sale_id'] !== (int) $transaction->id)) {
                $this->fail(__('payment.c2b_change_approval_required'));
            }
            $supervisor = User::where('business_id', $transaction->business_id)
                ->where('status', 'active')->where('allow_login', 1)->find($approval['supervisor_id'] ?? null);
            $locations = $supervisor?->permitted_locations($transaction->business_id);
            if (! $supervisor || ! $supervisor->isPosSupervisor()
                || ($locations !== 'all' && ! in_array((int) $transaction->location_id, $locations))) {
                $this->fail(__('payment.c2b_change_approval_required'));
            }
            Log::info('POS manual M-Pesa overpayment authorized at finalization.', [
                'business_id' => $transaction->business_id, 'transaction_id' => $transaction->id,
                'cashier_id' => auth()->id(), 'supervisor_id' => $supervisor->id,
                'receipt_ids' => $context['receipt_ids'], 'change_cents' => $context['change_cents'],
                'retained_excess_cents' => $context['retained_excess_cents'],
            ]);
        }
        foreach ($context['receipt_ids'] as $id) {
            $receipt = $context['receipts']->firstWhere('id', $id);
            $receipt->update([
                'pos_location_id' => $receipt->pos_location_id ?: $transaction->location_id,
                'consumed_by_transaction_id' => $transaction->id,
                'consumed_at' => now(),
            ]);
        }
    }

    public function approvalContext(Transaction $transaction, array $payments, bool $unformat = true): ?array
    {
        $ids = array_filter(array_column($payments, 'mpesa_payment_id'));
        $references = array_filter(array_column($payments, 'mpesa_receipt_number'));
        if (empty($ids) && empty($references)) {
            return null;
        }
        $receipts = MpesaPayment::whereNotNull('c2b_receipt_id')
            ->where(function ($query) use ($ids, $references) {
                $query->whereIn('id', $ids)->orWhereIn('mpesa_receipt_number', $references);
            })->orderBy('id')->lockForUpdate()->get();
        if ($receipts->isEmpty() && empty($ids)) {
            return null;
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
        $grossPaid = 0;
        $cashPaid = 0;
        $manualPaid = 0;
        $fingerprintPayments = [];
        foreach ($payments as $payment) {
            $amount = $cents($payment['amount'] ?? 0);
            if ($amount < 0) {
                $this->fail(__('payment.c2b_amount_mismatch'));
            }
            $isReturn = ! empty($payment['is_return']);
            $netPaid += $isReturn ? -$amount : $amount;
            if (! $isReturn) {
                $grossPaid += $amount;
                if (($payment['method'] ?? '') === 'cash') {
                    $cashPaid += $amount;
                }
            }
            if ($isReturn && $amount > 0 && ($payment['method'] ?? '') !== 'cash') {
                $this->fail(__('payment.c2b_cash_change_only'));
            }
            $receipt = ! empty($payment['mpesa_payment_id'])
                ? $receipts->firstWhere('id', $payment['mpesa_payment_id'])
                : $receipts->firstWhere('mpesa_receipt_number', $payment['mpesa_receipt_number'] ?? '');
            if (! $receipt && ! empty($payment['mpesa_payment_id'])) {
                $this->fail(__('payment.mpesa_not_confirmed'));
            }
            $fingerprintPayments[] = [
                'method' => (string) ($payment['method'] ?? ''), 'cents' => $amount, 'return' => $isReturn,
                'payment_id' => (int) ($payment['payment_id'] ?? 0), 'receipt_id' => $receipt?->id,
                'receipt_number' => (string) ($payment['mpesa_receipt_number'] ?? ''),
                'checkout_request_id' => (string) ($payment['checkout_request_id'] ?? ''),
            ];
            if (! $receipt) {
                continue;
            }
            if ($isReturn || ($payment['method'] ?? '') !== 'mpesa' || isset($seen[$receipt->id])) {
                $this->fail(__('payment.mpesa_already_used'));
            }
            $seen[$receipt->id] = true;
            if ($receipt->c2b_shared) {
                $cashier = auth()->user();
                $locations = $cashier?->permitted_locations($transaction->business_id);
                if (! $cashier || (int) $cashier->business_id !== (int) $transaction->business_id
                    || ($locations !== 'all' && ! in_array((int) $transaction->location_id, $locations))
                    || ! \App\BusinessLocation::where('business_id', $transaction->business_id)
                        ->whereKey($transaction->location_id)->where('is_active', 1)->exists()) {
                    $this->fail(__('payment.pos_mpesa_wrong_branch'));
                }
            }
            if ((int) $receipt->business_id !== (int) $transaction->business_id
                || ((int) $receipt->pos_location_id !== (int) $transaction->location_id
                    && ! ($receipt->c2b_shared && $receipt->pos_location_id === null))) {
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
                || ! empty($payment['checkout_request_id']) || ! empty($receipt->checkout_request_id)) {
                $this->fail(__('payment.c2b_amount_mismatch'));
            }
            $manualPaid += $amount;
        }
        $total = (int) round((float) $transaction->final_total * 100);
        $retainExcess = app(BusinessCentralSyncService::class)->retainsManualMpesaExcessFor((int) $transaction->business_id);
        $mpesaExcess = max(0, min($manualPaid, $grossPaid - $total - $cashPaid));
        $retainedExcess = $retainExcess ? $mpesaExcess : 0;
        if ($netPaid - $retainedExcess !== $total) {
            $this->fail(__('payment.c2b_balance_required'));
        }
        usort($fingerprintPayments, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

        return [
            'signature' => hash('sha256', json_encode([
                (int) $transaction->business_id, (int) $transaction->location_id, (int) $transaction->contact_id,
                $total, $fingerprintPayments, $retainExcess,
            ], JSON_THROW_ON_ERROR)),
            'change_cents' => $grossPaid - $netPaid,
            'mpesa_excess_cents' => $mpesaExcess,
            'retained_excess_cents' => $retainedExcess, 'retain_excess' => $retainExcess,
            'receipts' => $receipts, 'receipt_ids' => array_keys($seen),
        ];
    }

    private function fail(string $message): void
    {
        throw ValidationException::withMessages(['payment' => $message]);
    }
}
