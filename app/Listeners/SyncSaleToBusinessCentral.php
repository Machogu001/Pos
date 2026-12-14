<?php

namespace App\Listeners;

use App\Events\SellCreatedOrModified;
use App\Exceptions\BusinessCentralResponseException;
use App\Exceptions\BusinessCentralSaleReconciliationRequired;
use App\Services\BusinessCentralSyncService;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncSaleToBusinessCentral
{
    public function __construct(protected BusinessCentralSyncService $service)
    {
    }

    public function handle(SellCreatedOrModified $event): array
    {
        $businessId = (int) $event->transaction->business_id;
        $enabled = $this->service->enabledFor($businessId);
        if (! $enabled || $event->transaction->is_suspend) {
            return [
                'integration' => 'business_central',
                'enabled' => $enabled,
                'success' => null,
            ];
        }

        try {
            $this->service->syncSale($event->transaction);

            return [
                'integration' => 'business_central',
                'enabled' => true,
                'success' => true,
            ];
        } catch (Throwable $e) {
            $held = $e instanceof BusinessCentralSaleReconciliationRequired;
            $businessCentralError = $held ? $e->getMessage() : BusinessCentralResponseException::messageForUser($e);
            Log::warning($held
                ? 'Business Central sale sync requires reconciliation.'
                : 'Immediate Business Central sale sync failed; the scheduled sync will retry it.', [
                'transaction_id' => $event->transaction->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'integration' => 'business_central',
                'enabled' => true,
                'success' => false,
                'error' => $businessCentralError,
                'message' => $businessCentralError,
                'notice' => $held
                    ? 'Sale saved in POS. Business Central requires reconciliation; do not retry it.'
                    : 'Sale saved in POS. Business Central synchronization will retry automatically.',
            ];
        }
    }
}
