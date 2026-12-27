<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class FailedMpesaPaymentDeletion
{
    public function assertDeletable(Collection $payments): void
    {
        if ($payments->contains(fn ($payment) => ! $this->hasNoPaymentDetails($payment))) {
            throw ValidationException::withMessages(['ids' => __('payment.mpesa_transactions_delete_invalid')]);
        }
        if ($this->unlinked($payments)->count() !== $payments->count()) {
            throw ValidationException::withMessages(['ids' => __('payment.mpesa_transactions_delete_linked')]);
        }
    }

    public function eligible(Collection $payments): Collection
    {
        return $this->unlinked($payments->filter(fn ($payment) => $this->hasNoPaymentDetails($payment)));
    }

    private function hasNoPaymentDetails(object $payment): bool
    {
        return strtolower((string) $payment->transaction_status) === 'failed'
            && ($payment->mpesa_receipt_number === null || $payment->mpesa_receipt_number === '')
            && ($payment->c2b_receipt_id === null || $payment->c2b_receipt_id === '')
            && $payment->paid_at === null && $payment->consumed_by_transaction_id === null
            && $payment->consumed_at === null && $payment->subscription_id === null;
    }

    private function unlinked(Collection $payments): Collection
    {
        if ($payments->isEmpty()) {
            return $payments;
        }
        $ids = $payments->pluck('id')->all();
        $linkedIds = collect();
        if (Schema::hasColumn('subscriptions', 'pending_mpesa_payment_id')) {
            $linkedIds = $linkedIds->merge(DB::table('subscriptions')->whereIn('pending_mpesa_payment_id', $ids)->pluck('pending_mpesa_payment_id'));
        }
        if (Schema::hasTable('pos_c2b_parent_confirmations')) {
            $linkedIds = $linkedIds->merge(DB::table('pos_c2b_parent_confirmations')->whereIn('mpesa_payment_id', $ids)->pluck('mpesa_payment_id'));
        }
        $linkedIds = $linkedIds->merge(DB::table('mpesa_payments as p')->whereIn('p.id', $ids)
            ->whereNotNull('p.checkout_request_id')->where('p.checkout_request_id', '!=', '')
            ->whereExists(function ($query) {
                $query->selectRaw('1')->from('transaction_payments as t')
                    ->whereColumn('t.transaction_no', 'p.checkout_request_id');
            })->pluck('p.id'));

        return $payments->reject(fn ($payment) => $linkedIds->contains($payment->id));
    }
}
