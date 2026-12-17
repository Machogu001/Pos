<?php

namespace App\Console\Commands;

use App\AdminSetting;
use App\Services\BusinessCentralSyncService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncBusinessCentral extends Command
{
    protected $signature = 'business-central:sync {--full : Synchronize everything instead of only records changed since the last successful sync} {--scheduled : Respect the automatic sync schedule}';

    protected $description = 'Synchronize BC products, contacts, salespeople, inventory, and pending POS sales';

    public function handle(BusinessCentralSyncService $service): int
    {
        // One synchronization at a time: the every-minute scheduler and a
        // manual "Save and sync now" run must not work the same data twice.
        $lock = null;
        $file = null;
        try {
            $file = fopen(storage_path('framework/cache/business-central-sync.lock'), 'c');
            if ($file === false) {
                throw new \RuntimeException('Unable to open the Business Central synchronization lock file.');
            }
            $wouldBlock = 0;
            if (! flock($file, LOCK_EX | LOCK_NB, $wouldBlock)) {
                fclose($file);
                $file = null;
                if (! $wouldBlock) {
                    throw new \RuntimeException('Unable to acquire the Business Central synchronization file lock.');
                }
                $this->info('A Business Central synchronization is already running; skipping this run.');

                return self::SUCCESS;
            }
            $lock = Cache::lock('business-central-sync-command', 1800);
            if (! $lock->get()) {
                flock($file, LOCK_UN);
                fclose($file);
                $this->info('A Business Central synchronization is already running; skipping this run.');

                return self::SUCCESS;
            }
        } catch (Throwable $e) {
            if (is_resource($file)) {
                flock($file, LOCK_UN);
                fclose($file);
            }
            $this->error('Unable to acquire the Business Central synchronization lock: '.$e->getMessage());

            return self::FAILURE;
        }

        try {
            if ($this->option('scheduled') && ! $this->scheduledRunIsDue()) {
                $this->info('The Business Central automatic synchronization is disabled or not due.');

                return self::SUCCESS;
            }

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
            if (! empty($result['price_sync_warning'])) {
                $this->warn($result['price_sync_warning']);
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
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    private function scheduledRunIsDue(): bool
    {
        // Keep the existing schedule running until the settings migration is applied.
        if (! Schema::hasColumn('admin_settings', 'business_central_sync_schedule_enabled')) {
            return true;
        }
        $settings = AdminSetting::first();
        if (! $settings || ! $settings->business_central_sync_schedule_enabled) {
            return false;
        }
        if (! $settings->business_central_enabled) {
            return true;
        }
        if ($this->option('full')) {
            return true;
        }

        $interval = (int) $settings->business_central_sync_interval_minutes;
        if ($interval < 1) {
            throw new \RuntimeException('The Business Central synchronization interval must be at least one minute.');
        }
        $lastRun = $settings->business_central_sync_scheduled_at;
        $now = now();
        if ($lastRun && $now->getTimestamp() - $lastRun->getTimestamp() < $interval * 60) {
            return false;
        }

        $query = AdminSetting::whereKey($settings->getKey())
            ->where('business_central_enabled', true)
            ->where('business_central_sync_schedule_enabled', true)
            ->where('business_central_sync_interval_minutes', $interval);
        if ($lastRun) {
            $query->where('business_central_sync_scheduled_at', $settings->getRawOriginal('business_central_sync_scheduled_at'));
        } else {
            $query->whereNull('business_central_sync_scheduled_at');
        }

        return $query->update(['business_central_sync_scheduled_at' => $now]) === 1;
    }
}
