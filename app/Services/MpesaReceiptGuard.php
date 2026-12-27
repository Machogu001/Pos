<?php

namespace App\Services;

use App\MpesaPayment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MpesaReceiptGuard
{
    public function save(MpesaPayment $payment): bool
    {
        try {
            DB::transaction(function () use ($payment) {
                if ($payment->exists && ! MpesaPayment::whereKey($payment->id)->lockForUpdate()->first(['id'])) {
                    Log::warning('M-Pesa callback payment was deleted before it could be saved.', [
                        'payment_id' => $payment->id,
                    ]);
                    throw new RuntimeException('M-Pesa payment no longer exists; callback requires reconciliation.');
                }
                $payment->save();
            });
        } catch (QueryException $exception) {
            $receipt = $payment->mpesa_receipt_number;
            if (! $this->isUniqueViolation($exception) || empty($receipt)
                || ! MpesaPayment::where('mpesa_receipt_number', $receipt)
                ->where('id', '!=', $payment->id)->exists()) {
                throw $exception;
            }

            Log::warning('M-Pesa callback receipt belongs to another payment; manual reconciliation required.', [
                'payment_id' => $payment->id,
                'receipt' => $receipt,
            ]);

            return false;
        }

        app(PosC2bParentReceiptService::class)->markHeldDuplicates($payment);

        return true;
    }

    public function isUniqueViolation(QueryException $exception): bool
    {
        $state = $exception->errorInfo[0] ?? null;
        $code = (int) ($exception->errorInfo[1] ?? 0);

        return $state === '23505' || ($state === '23000' && in_array($code, [19, 1062, 2067], true));
    }
}
