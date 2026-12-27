<?php

namespace App\Console\Commands;

use App\Services\FailedMpesaPaymentDeletion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PruneFailedMpesaPayments extends Command
{
    protected $signature = 'mpesa:prune-failed';

    protected $description = 'Delete eligible failed M-Pesa payments after the business retention period';

    public function handle(FailedMpesaPaymentDeletion $deletion): int
    {
        $lock = Cache::lock('mpesa-failed-payment-cleanup', 600);
        if (! $lock->get()) {
            Log::warning('Skipped failed M-Pesa cleanup because another run is active.');
            return self::SUCCESS;
        }

        try {
            DB::table('business')->select('id')->where('mpesa_failed_cleanup_enabled', true)->orderBy('id')
                ->chunkById(100, function ($businesses) use ($deletion) {
                    foreach ($businesses as $business) {
                        $this->pruneBusiness($business->id, $deletion);
                    }
                });
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function pruneBusiness(int $businessId, FailedMpesaPaymentDeletion $deletion): void
    {
        $lastId = 0;
        do {
            $batch = DB::transaction(function () use ($businessId, $lastId, $deletion) {
                $business = DB::table('business')->where('id', $businessId)->lockForUpdate()->first([
                    'mpesa_failed_cleanup_enabled', 'mpesa_failed_cleanup_minutes',
                ]);
                if (! $business || ! $business->mpesa_failed_cleanup_enabled) {
                    return ['last_id' => null, 'count' => 0, 'deleted' => []];
                }
                $minutes = (int) $business->mpesa_failed_cleanup_minutes;
                if ($minutes < 30) {
                    throw new \RuntimeException('Invalid failed M-Pesa cleanup retention for business '.$businessId);
                }
                $payments = DB::table('mpesa_payments as p')
                    ->where('p.business_id', $businessId)->where('p.id', '>', $lastId)
                    ->whereRaw('LOWER(p.transaction_status) = ?', ['failed'])
                    ->where('p.updated_at', '<=', now()->subMinutes($minutes))
                    ->orderBy('p.id')->limit(100)->lockForUpdate()->get([
                        'p.id', 'p.transaction_status', 'p.mpesa_receipt_number', 'p.c2b_receipt_id',
                        'p.paid_at', 'p.consumed_by_transaction_id', 'p.consumed_at',
                        'p.subscription_id', 'p.checkout_request_id',
                    ]);
                $ids = $deletion->eligible($payments)->pluck('id')->all();
                if ($ids) {
                    DB::table('mpesa_payments')->where('business_id', $businessId)->whereIn('id', $ids)->delete();
                }

                return ['last_id' => $payments->last()?->id, 'count' => $payments->count(), 'deleted' => $ids];
            }, 3);

            if ($batch['deleted']) {
                Log::notice('Failed M-Pesa transactions automatically deleted.', [
                    'business_id' => $businessId, 'payment_ids' => $batch['deleted'],
                ]);
            }
            $lastId = $batch['last_id'];
        } while ($batch['count'] === 100 && $lastId !== null);
    }
}
