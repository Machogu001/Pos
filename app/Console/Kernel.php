<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\MpesaPayment;
use App\Http\Controllers\MpesaController;
use App\Http\Controllers\SubscriptionController;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        \App\Console\Commands\CheckSubscriptions::class,
        \App\Console\Commands\SimulateMpesaFlow::class,
        \App\Console\Commands\ListUnconsumedMpesaPayments::class,
        \App\Console\Commands\SetDefaultLeave::class,
        \App\Console\Commands\SendSubscriptionReminders::class,
        \App\Console\Commands\BackfillDefaultAccountTransactions::class,
        \App\Console\Commands\AuditSellPostings::class,
        \App\Console\Commands\FixNegativeStockMismatches::class,
        \App\Console\Commands\BackfillStockCostingLayers::class,
        \App\Console\Commands\BackfillStockCostingScope::class,
        \App\Console\Commands\RealignPaymentAccountMappings::class,
        \App\Console\Commands\AutoCloseRegister::class,
        \App\Console\Commands\FetchRemoteVersion::class,
        \App\Console\Commands\PullUpdateCommand::class,
        \App\Console\Commands\PackageReleaseCommand::class,
        \App\Console\Commands\SyncBusinessCentral::class,
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $env = config('app.env');
        $email = config('mail.username');

        $schedule->command('business-central:sync --scheduled')->everyMinute()->withoutOverlapping(10);
        $schedule->command('mpesa:prune-failed')->everyFiveMinutes()->withoutOverlapping(10);
        // Delta runs skip BC records deleted or missed between syncs; one
        // nightly full pass reconciles everything.
        $fullSyncTime = '03:15';
        try {
            $configuredTime = \App\AdminSetting::first()?->business_central_sync_full_time;
            if ($configuredTime !== null) {
                if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $configuredTime)) {
                    throw new \RuntimeException('Invalid Business Central full sync time.');
                }
                $fullSyncTime = $configuredTime;
            }
        } catch (\Throwable $e) {
            \Log::warning('Could not load Business Central full sync time; using 03:15 EAT.', ['error' => $e->getMessage()]);
        }
        $schedule->command('business-central:sync --full --scheduled')
            ->dailyAt($fullSyncTime)->timezone('Africa/Nairobi')->withoutOverlapping(60);

        if ($env === 'live') {
            //Scheduling backup, specify the time when the backup will get cleaned & time when it will run.
            $schedule->command('backup:clean')->daily()->at('01:00');
            $schedule->command('backup:run')->daily()->at('01:30');

            //Schedule to create recurring invoices
            $schedule->command('pos:generateSubscriptionInvoices')->dailyAt('23:30');
            $schedule->command('pos:updateRewardPoints')->dailyAt('23:45');

            $schedule->command('pos:autoSendPaymentReminder')->dailyAt('8:00');
        }

        if ($env === 'demo') {
            //IMPORTANT NOTE: This command will delete all business details and create dummy business, run only in demo server.
            $schedule->command('pos:dummyBusiness')
                ->cron('0 */3 * * *')
                ->emailOutputTo($email);
        }

        // Check for expired subscriptions - runs daily in all environments
        $schedule->command('subscriptions:check')->dailyAt('00:00');

        // Auto-close open cash registers at admin-configured time (respects admin toggle)
        try {
            $closeTime = \App\AdminSetting::first()?->auto_close_register_time ?? '23:59';
            // Validate HH:MM format; fall back to midnight on bad data
            if (! preg_match('/^\d{2}:\d{2}$/', $closeTime)) {
                $closeTime = '00:00';
            }
        } catch (\Throwable $e) {
            $closeTime = '00:00';
        }
        $schedule->command('pos:autoCloseRegister --scheduled')->dailyAt($closeTime)->withoutOverlapping(10);

        // Fetch latest available version from the update server every 6 hours
        $schedule->command('pos:fetchRemoteVersion')->everySixHours();

        // Generate subscription pre-expiry invoice notices and reminders (14d & 7d)
        $schedule->command('subscriptions:send_reminders')->dailyAt('09:00');

        // Alert on fast-moving products that are already low or out of stock.
        try {
            $adminSettings = \App\AdminSetting::first();
            if (! empty($adminSettings) && (bool) $adminSettings->top_selling_low_stock_alert_enabled) {
                $frequency = (string) ($adminSettings->top_selling_low_stock_alert_frequency ?? 'every_thirty_minutes');
                $time = (string) ($adminSettings->top_selling_low_stock_alert_time ?? '08:00');
                $weekdayOne = (int) ($adminSettings->top_selling_low_stock_alert_weekday_1 ?? 1);
                $weekdayTwo = (int) ($adminSettings->top_selling_low_stock_alert_weekday_2 ?? 4);
                if (! preg_match('/^\d{2}:\d{2}$/', $time)) {
                    $time = '08:00';
                }

                switch ($frequency) {
                    case 'every_fifteen_minutes':
                        $schedule->command('inventory:notify-top-selling-low-stock')->everyFifteenMinutes()->withoutOverlapping();
                        break;
                    case 'hourly':
                        $schedule->command('inventory:notify-top-selling-low-stock')->hourly()->withoutOverlapping();
                        break;
                    case 'daily':
                        $schedule->command('inventory:notify-top-selling-low-stock')->dailyAt($time)->withoutOverlapping();
                        break;
                    case 'twice_weekly':
                        $weekdays = collect([$weekdayOne, $weekdayTwo])
                            ->map(function ($day) {
                                return (int) $day;
                            })
                            ->filter(function ($day) {
                                return $day >= 0 && $day <= 6;
                            })
                            ->unique()
                            ->values();

                        if ($weekdays->isEmpty()) {
                            $weekdays = collect([1, 4]);
                        }

                        foreach ($weekdays as $day) {
                            $schedule->command('inventory:notify-top-selling-low-stock')->weeklyOn($day, $time)->withoutOverlapping();
                        }
                        break;
                    case 'every_thirty_minutes':
                    default:
                        $schedule->command('inventory:notify-top-selling-low-stock')->everyThirtyMinutes()->withoutOverlapping();
                        break;
                }
            }
        } catch (\Throwable $e) {
            // Avoid failing the full scheduler because of setting lookup issues.
        }

        // Backfill missing account transactions based on superadmin-configured schedule.
        try {
            $adminSettings = \App\AdminSetting::first();
            if (! empty($adminSettings) && (bool) $adminSettings->accounting_backfill_enabled) {
                $frequency = (string) ($adminSettings->accounting_backfill_frequency ?? 'hourly');
                $time = (string) ($adminSettings->accounting_backfill_time ?? '02:00');
                if (! preg_match('/^\d{2}:\d{2}$/', $time)) {
                    $time = '02:00';
                }

                $backfillCommand = $schedule->command('accounting:backfill-default-accounts')->withoutOverlapping();

                switch ($frequency) {
                    case 'every_fifteen_minutes':
                        $backfillCommand->everyFifteenMinutes();
                        break;
                    case 'every_thirty_minutes':
                        $backfillCommand->everyThirtyMinutes();
                        break;
                    case 'daily':
                        $backfillCommand->dailyAt($time);
                        break;
                    case 'hourly':
                    default:
                        $backfillCommand->hourly();
                        break;
                }
            }
        } catch (\Throwable $e) {
            // Avoid failing the full scheduler because of setting lookup issues.
        }

        // Backfill missing stock costing layers (no qty_available change) on admin-configured schedule.
        try {
            $adminSettings = \App\AdminSetting::first();
            if (! empty($adminSettings) && (bool) $adminSettings->stock_costing_backfill_enabled) {
                $frequency = (string) ($adminSettings->stock_costing_backfill_frequency ?? 'daily');
                $time = (string) ($adminSettings->stock_costing_backfill_time ?? '01:30');
                if (! preg_match('/^\d{2}:\d{2}$/', $time)) {
                    $time = '01:30';
                }

                $businessIdValue = $adminSettings->stock_costing_backfill_business_id;
                $locationIdValue = $adminSettings->stock_costing_backfill_location_id;
                if ($businessIdValue !== null && $locationIdValue !== null) {
                    $businessId = (int) $businessIdValue;
                    $locationId = (int) $locationIdValue;
                    $commandString = sprintf(
                        'stock:backfill-costing-scope --business-id=%d --location-id=%d',
                        $businessId,
                        $locationId
                    );

                    $stockBackfillCommand = $schedule->command($commandString)->withoutOverlapping();

                    switch ($frequency) {
                        case 'every_fifteen_minutes':
                            $stockBackfillCommand->everyFifteenMinutes();
                            break;
                        case 'every_thirty_minutes':
                            $stockBackfillCommand->everyThirtyMinutes();
                            break;
                        case 'daily':
                            $stockBackfillCommand->dailyAt($time);
                            break;
                        case 'hourly':
                        default:
                            $stockBackfillCommand->hourly();
                            break;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Avoid failing the full scheduler because of setting lookup issues.
        }

        // Audit finalized item sells and auto-backfill any missing COGS/inventory postings.
        $schedule->command('accounting:audit-sell-postings --fix')->hourly()->withoutOverlapping();

        // Prune Telescope entries older than 48 hours to keep the DB lean
        $schedule->command('telescope:prune --hours=48')->dailyAt('03:00');

        // Check pending Mpesa payments every 5 minutes
        $schedule->call(function () {
            $pendingPayments = MpesaPayment::where('transaction_status', 'pending')
                ->where('created_at', '>', now()->subHours(24))
                ->get();

            foreach ($pendingPayments as $payment) {
                if (empty($payment->checkout_request_id)) {
                    continue;
                }

                $status = app(MpesaController::class)->queryMpesaPaymentStatus($payment->checkout_request_id);

                if (in_array($status['transaction_status'] ?? null, ['paid', 'success'], true)
                    && MpesaPayment::normalizePaymentType($payment) === MpesaPayment::TYPE_SUBSCRIPTION) {
                    app(SubscriptionController::class)->activateSubscription($payment->fresh());
                }
            }
        })->everyFiveMinutes()->name('mpesa-query-pending-subscription-payments')->withoutOverlapping();

        // Retry activation when payment confirmation succeeded but activation did not.
        $schedule->call(function () {
            $controller = app(SubscriptionController::class);

            MpesaPayment::where('transaction_status', 'paid')
                ->where(function ($query) {
                    $query->where('payment_type', MpesaPayment::TYPE_SUBSCRIPTION)
                        ->orWhereNotNull('subscription_id')
                        ->orWhere('account_reference', 'like', 'SUB%')
                        ->orWhere('account_reference', 'like', 'RENEW%');
                })
                ->where(function ($query) {
                    $query->whereDoesntHave('subscription')
                        ->orWhereHas('subscription', function ($subscription) {
                            $subscription->where('status', '!=', 'active')
                                ->orWhereNull('activated_at');
                        });
                })
                ->orderBy('id')
                ->chunkById(100, function ($payments) use ($controller) {
                    foreach ($payments as $payment) {
                        $controller->activateSubscription($payment);
                    }
                });
        })->everyFiveMinutes()->name('mpesa-retry-subscription-activation')->withoutOverlapping();
    }

    /**
     * Register the Closure based commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
    
}