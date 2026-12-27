<?php

namespace App\Services;

use App\BusinessLocation;
use App\MpesaPayment;
use App\PosC2bParent;
use App\PosC2bParentConfirmation;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PosC2bParentReceiptService
{
    public function confirm(PosC2bParent $parent, array $data): void
    {
        try {
            $this->confirmOnce($parent, $data);
        } catch (QueryException $exception) {
            if (! app(MpesaReceiptGuard::class)->isUniqueViolation($exception)
                || (! MpesaPayment::where('mpesa_receipt_number', $data['TransID'])->exists()
                    && ! PosC2bParentConfirmation::where('receipt', $data['TransID'])->exists())) {
                throw $exception;
            }
            $this->confirmOnce($parent, $data);
        }
    }

    private function confirmOnce(PosC2bParent $parent, array $data): void
    {
        DB::transaction(function () use ($parent, $data) {
            $parent = PosC2bParent::whereKey($parent->id)->lockForUpdate()->firstOrFail();
            $payment = MpesaPayment::where('mpesa_receipt_number', $data['TransID'])->lockForUpdate()->first();
            $confirmation = PosC2bParentConfirmation::where('receipt', $data['TransID'])->lockForUpdate()->first();
            if ($confirmation) {
                $conflicts = (int) $confirmation->parent_id !== (int) $parent->id
                    || $confirmation->recipient !== (string) $data['BusinessShortCode']
                    || round((float) $confirmation->amount * 100) !== round((float) $data['TransAmount'] * 100)
                    || ! $confirmation->paid_at->equalTo(Carbon::createFromFormat('YmdHis', $data['TransTime']));
                if ($payment) {
                    if ($conflicts) {
                        Log::warning('Conflicting duplicate parent C2B confirmation ignored.', [
                            'parent_id' => $parent->id, 'confirmation_id' => $confirmation->id,
                        ]);
                    }
                    if ($confirmation->status === 'held') {
                        $this->markDuplicate($confirmation, $payment);
                    }

                    return;
                }
                if ($conflicts) {
                    Log::warning('Conflicting parent C2B confirmation.', ['parent_id' => $parent->id]);
                    throw ValidationException::withMessages(['receipt' => __('payment.c2b_receipt_conflict')]);
                }

                return;
            }

            $name = trim(implode(' ', array_filter([
                $data['FirstName'] ?? '', $data['MiddleName'] ?? '', $data['LastName'] ?? '',
            ])));
            $confirmation = PosC2bParentConfirmation::create([
                'parent_id' => $parent->id,
                'receipt' => $data['TransID'],
                'recipient' => $data['BusinessShortCode'],
                'amount' => $data['TransAmount'],
                'phone_number' => $data['MSISDN'] ?? null,
                'payer_name' => $name === '' ? null : $name,
                'paid_at' => Carbon::createFromFormat('YmdHis', $data['TransTime']),
                'status' => 'held',
            ]);
            if ($payment) {
                $this->markDuplicate($confirmation, $payment);

                return;
            }
            $mapping = $confirmation->recipient !== $parent->shortcode
                ? $parent->mappings()->where('shortcode', $confirmation->recipient)->first()
                : null;
            if ($mapping) {
                $location = BusinessLocation::where('business_id', $parent->business_id)
                    ->where('is_active', true)->find($mapping->location_id);
                if ($location) {
                    $this->release($parent, $confirmation, $location);
                }
            }
        }, 3);
    }

    public function assign(PosC2bParentConfirmation $confirmation, BusinessLocation $location, int $userId): void
    {
        try {
            $this->assignOnce($confirmation, $location, $userId);
        } catch (QueryException $exception) {
            if (! app(MpesaReceiptGuard::class)->isUniqueViolation($exception)
                || ! MpesaPayment::where('mpesa_receipt_number', $confirmation->receipt)->exists()) {
                throw $exception;
            }
            $this->assignOnce($confirmation, $location, $userId);
        }
    }

    private function assignOnce(PosC2bParentConfirmation $confirmation, BusinessLocation $location, int $userId): void
    {
        DB::transaction(function () use ($confirmation, $location, $userId) {
            MpesaPayment::where('mpesa_receipt_number', $confirmation->receipt)->lockForUpdate()->first();
            $confirmation = PosC2bParentConfirmation::whereKey($confirmation->id)->lockForUpdate()->firstOrFail();
            $parent = PosC2bParent::findOrFail($confirmation->parent_id);
            if ($confirmation->status !== 'held'
                || (int) $location->business_id !== (int) $parent->business_id || ! $location->is_active) {
                throw ValidationException::withMessages(['receipt' => __('payment.c2b_receipt_conflict')]);
            }
            $this->release($parent, $confirmation, $location);
            $confirmation->update(['assigned_by' => $userId, 'assigned_at' => now()]);
        }, 3);
    }

    private function release(PosC2bParent $parent, PosC2bParentConfirmation $confirmation, BusinessLocation $location): void
    {
        $payment = MpesaPayment::where('mpesa_receipt_number', $confirmation->receipt)->lockForUpdate()->first();
        if ($payment) {
            $this->markDuplicate($confirmation, $payment);

            return;
        }

        $payment = MpesaPayment::create([
            'business_id' => $parent->business_id,
            'pos_location_id' => $location->id,
            'c2b_receipt_id' => $confirmation->receipt,
            'mpesa_receipt_number' => $confirmation->receipt,
            'amount' => $confirmation->amount,
            'phone_number' => $confirmation->phone_number ?? '',
            'payer_name' => $confirmation->payer_name,
            'account_reference' => 'C2B-'.$confirmation->receipt,
            'payment_type' => MpesaPayment::TYPE_SELL,
            'transaction_status' => 'paid',
            'paid_at' => $confirmation->paid_at,
            'result_code' => '0',
            'result_desc' => 'Confirmed direct M-Pesa payment',
        ]);
        $confirmation->update([
            'status' => 'matched',
            'location_id' => $location->id,
            'mpesa_payment_id' => $payment->id,
        ]);

    }

    public function markHeldDuplicates(MpesaPayment $payment): void
    {
        if (empty($payment->mpesa_receipt_number)
            || ! \Illuminate\Support\Facades\Schema::hasTable('pos_c2b_parent_confirmations')) {
            return;
        }
        PosC2bParentConfirmation::where('receipt', $payment->mpesa_receipt_number)
            ->where('status', 'held')
            ->update(['status' => 'duplicate', 'mpesa_payment_id' => $payment->id]);
    }

    private function markDuplicate(PosC2bParentConfirmation $confirmation, MpesaPayment $payment): void
    {
        $confirmation->update(['status' => 'duplicate', 'mpesa_payment_id' => $payment->id]);
    }
}
