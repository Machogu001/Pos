<?php

namespace App\Console\Commands;

use App\Services\BusinessCentralSyncService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncBusinessCentral extends Command
{
    protected $signature = 'business-central:sync {--full : Synchronize everything instead of only records changed since the last successful sync}';

    protected $description = 'Synchronize BC products, contacts, salespeople, inventory, and pending POS sales';

    public function handle(BusinessCentralSyncService $service): int
    {
        // One synchronization at a time: the every-minute scheduler and a
        // manual "Save and sync now" run must not work the same data twice.
        $lock = null;
        try {
            $lock = Cache::lock('business-central-sync-command', 1800);
            if (! $lock->get()) {
                $this->info('A Business Central synchronization is already running; skipping this run.');

                return self::SUCCESS;
            }
        } catch (Throwable $e) {
            $lock = null; // Lock storage unavailable; run without the guard.
        }

        try {
            $result = $service->syncAll((bool) $this->option('full'));
            if (! $result['enabled']) {
                $this->info('Business Central integration is disabled.');

                return self::SUCCESS;
            }

            $this->info(sprintf(
                'Synchronized %d items, %d customers, %d vendors, %d purchase invoices, %d salespeople, %d inventory rows, %d sales, and %d invoice balances.',
                $result['items'],
                $result['customers'],
                $result['vendors'],
                $result['purchases'],
                $result['salespeople'],
                $result['inventory'],
                $result['sales'],
                $result['invoice_payments']
            ));
            if ($result['invoice_payments_unresolved'] > 0) {
                $this->warn($result['invoice_payments_unresolved'].' invoice balance(s) remain unresolved. Check invoice settlement details or the synchronization log.');
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if ($lock instanceof Lock) {
                try {
                    $lock->release();
                } catch (Throwable $e) {
                    // The lock expires on its own; never fail the sync result.
                }
            }
        }
    }
}
