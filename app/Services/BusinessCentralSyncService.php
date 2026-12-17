<?php

namespace App\Services;

use App\AdminSetting;
use App\BusinessCentralMapping;
use App\BusinessCentralLocationMapping;
use App\BusinessCentralSalesperson;
use App\BusinessLocation;
use App\Contact;
use App\Exceptions\BusinessCentralConfigurationException;
use App\Exceptions\BusinessCentralResponseException;
use App\Exceptions\BusinessCentralSaleReconciliationRequired;
use App\Product;
use App\ProductUnitConversion;
use App\PurchaseLine;
use App\Transaction;
use App\TransactionPayment;
use App\TransactionSellLine;
use App\Unit;
use App\User;
use App\VariationLocationDetails;
use App\Utils\ProductUtil;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class BusinessCentralSyncService
{
    protected const INVENTORY_BRIDGE_NOTE = 'Business Central inventory bridge';

    protected const WALK_IN_CUSTOMER_ID = 'CO0001';

    public const SYNC_STATUS_CACHE_KEY = 'business_central_sync_status';

    /**
     * Relative share of a full synchronization each step represents, used to
     * report an overall progress percentage. Items dominate the runtime.
     */
    protected const SYNC_STEP_WEIGHTS = [
        'items' => 68,
        'customers' => 4,
        'vendors' => 2,
        'purchases' => 4,
        'salespeople' => 3,
        'inventory' => 12,
        'sales' => 5,
        'invoice_payments' => 2,
    ];

    protected int $syncProgressBase = 0;

    protected int $syncCurrentStepWeight = 0;

    protected float $lastStepFractionReportAt = 0.0;

    protected bool $forceFullSync = false;

    protected array $invoicePaymentWarnings = [];

    /**
     * Cache token under which the current sale posting reports live status,
     * polled by the POS page while the cashier waits. Static so the finalize
     * request can hand it to whichever service instance performs the sync.
     */
    public static ?string $salePostStatusToken = null;

    protected ?AdminSetting $settings;

    public function __construct(protected ProductUtil $productUtil)
    {
        $this->settings = AdminSetting::first();
    }

    public function enabledFor(?int $businessId = null): bool
    {
        return ! empty($this->settings)
            && (bool) $this->settings->business_central_enabled
            && ($businessId === null || (int) $this->settings->business_central_business_id === $businessId);
    }

    public function requiresSuccessfulSaleSyncFor(?int $businessId = null): bool
    {
        return $this->enabledFor($businessId)
            && (bool) $this->settings->business_central_require_sale_sync;
    }

    public function capturesCustomerKraPinFor(?int $businessId = null): bool
    {
        return $this->enabledFor($businessId)
            && (bool) ($this->settings->business_central_customer_kra_pin_enabled ?? false);
    }

    protected function recoversHeldSales(): bool
    {
        return (bool) ($this->settings->business_central_recover_held_sales
            ?? config('services.business_central_recover_held_sales', false));
    }

    public function retainsManualMpesaExcessFor(int $businessId): bool
    {
        return $this->enabledFor($businessId)
            && (bool) $this->settings->business_central_mpesa_auto_post_enabled
            && empty($this->settings->business_central_change_methods['mpesa']['enabled']);
    }

    public function routesCustomerLocationsFor(?int $businessId = null): bool
    {
        return $this->enabledFor($businessId)
            && (bool) ($this->settings->business_central_branch_routing_enabled ?? false);
    }

    public function syncsItemBarcodesFor(?int $businessId = null): bool
    {
        return $this->enabledFor($businessId)
            && (bool) $this->settings->business_central_item_barcodes_enabled;
    }

    public function mappedSaleLocationCode(int $businessId, int $locationId): ?string
    {
        return BusinessCentralLocationMapping::where('business_id', $businessId)
            ->where('pos_location_id', $locationId)
            ->where('enabled', true)
            ->value('bc_location_code');
    }

    public function saleLocationOptions(int $businessId, array|string $permittedLocations): array
    {
        $options = [];
        $mappings = BusinessCentralLocationMapping::where('business_central_location_mappings.business_id', $businessId)
            ->where('business_central_location_mappings.enabled', true)
            ->join('business_locations', 'business_locations.id', '=', 'business_central_location_mappings.pos_location_id')
            ->where('business_locations.business_id', $businessId)
            ->where('business_locations.is_active', true)
            ->select('business_central_location_mappings.bc_location_code', 'business_locations.id', 'business_locations.name')
            ->get();

        foreach ($mappings as $mapping) {
            $code = mb_strtoupper(trim((string) $mapping->bc_location_code));
            if ($code === '') {
                continue;
            }
            if (isset($options[$code])) {
                throw new BusinessCentralConfigurationException('Business Central location '.$code.' is mapped to more than one POS branch.');
            }
            $options[$code] = [
                'id' => (int) $mapping->id,
                'name' => $mapping->name,
                'allowed' => $permittedLocations === 'all' || in_array((int) $mapping->id, array_map('intval', $permittedLocations), true),
            ];
        }

        return $options;
    }

    public function saleLocationError(int $businessId, int $contactId, int $locationId, array|string $permittedLocations, ?string $expectedCode = null): ?string
    {
        try {
            $this->saleLocationOptions($businessId, $permittedLocations);
        } catch (BusinessCentralConfigurationException $e) {
            Log::warning('Invalid Business Central sale location setup.', [
                'business_id' => $businessId,
                'error' => $e->getMessage(),
            ]);
            return $e->getMessage();
        }
        if (! Contact::where('business_id', $businessId)->whereIn('type', ['customer', 'both'])
            ->where('id', $contactId)->exists()) {
            return 'The selected customer does not belong to this business.';
        }
        $location = BusinessLocation::where('business_id', $businessId)
            ->where('is_active', true)
            ->find($locationId);
        if (! $location || ($permittedLocations !== 'all'
            && ! in_array($locationId, array_map('intval', $permittedLocations), true))) {
            return 'You do not have access to the selected sale location.';
        }

        $customerLocationId = $this->posLocationIdForContact($businessId, $contactId);
        if ($customerLocationId !== null && $customerLocationId !== $locationId) {
            return 'The customer’s mapped sale location changed. Reload the sale and select the customer again before adding items.';
        }
        $mappedCode = $this->mappedSaleLocationCode($businessId, $locationId);
        if (empty($mappedCode)) {
            return 'The selected sale location is not mapped to an enabled Business Central location.';
        }
        if ($expectedCode !== null && strcasecmp(trim($expectedCode), trim($mappedCode)) !== 0) {
            return 'The BC location mapping changed. Reload the sale and add the items again.';
        }

        return null;
    }

    /**
     * Whether BC posting should allocate lot/serial/package tracking (FEFO)
     * for tracked items before posting. Off by default so environments
     * without BC item tracking keep posting exactly as before.
     */
    public function allocatesItemTracking(): bool
    {
        return ! empty($this->settings)
            && (bool) $this->settings->business_central_enabled
            && (bool) ($this->settings->business_central_item_tracking_enabled ?? false);
    }

    /**
     * POS location mapped to the customer's BC Location Code, so a sale can be
     * booked (and its stock reduced) at the location/branch the customer
     * belongs to on the BC side. Null when BC is disabled, the customer has no
     * BC location, or no enabled mapping matches it.
     */
    public function posLocationIdForContact(int $businessId, int $contactId): ?int
    {
        if ($contactId <= 0 || ! $this->enabledFor($businessId)) {
            return null;
        }

        $bcLocationCode = trim((string) Contact::where('business_id', $businessId)
            ->where('id', $contactId)
            ->value('bc_location_code'));
        if ($bcLocationCode === '') {
            return null;
        }

        $query = BusinessCentralLocationMapping::where('business_id', $businessId)
            ->where('enabled', true)
            ->when($this->routesCustomerLocationsFor($businessId), fn ($query) => $query->whereHas(
                'posLocation',
                fn ($location) => $location->where('business_id', $businessId)->where('is_active', true)
            ));
        $mapping = $query->get()
            ->first(fn ($candidate) => strcasecmp(trim((string) $candidate->bc_location_code), $bcLocationCode) === 0);

        return $mapping ? (int) $mapping->pos_location_id : null;
    }

    public function syncAll(bool $fullSync = false): array
    {
        $this->forceFullSync = $fullSync;
        $this->invoicePaymentWarnings = [];
        if (! $this->enabledFor()) {
            if (! empty($this->settings?->business_central_business_id)) {
                $this->ensureDefaultWalkInCustomer((int) $this->settings->business_central_business_id);
            }

            $this->reportSyncProgress([
                'state' => 'skipped',
                'step' => null,
                'message' => 'Business Central integration is disabled.',
                'counts' => [],
                'finished_at' => now()->toDateTimeString(),
            ]);

            return [
                'enabled' => false,
                'items' => 0,
                'customers' => 0,
                'vendors' => 0,
                'purchases' => 0,
                'salespeople' => 0,
                'inventory' => 0,
                'sales' => 0,
                'invoice_payments' => 0,
                'invoice_payments_unresolved' => 0,
            ];
        }

        $priceSyncCompleted = false;
        try {
            $this->reportSyncProgress([
                'state' => 'running',
                'step' => 'Connecting to Business Central',
                'message' => null,
                'counts' => [],
                'progress' => 0,
                'invoice_payments_unresolved' => 0,
                'mode' => $this->deltaCutoffUtc() !== null ? 'changes' : 'full',
                'started_at' => now()->toDateTimeString(),
                'finished_at' => null,
            ]);

            $steps = [
                'items' => ['Synchronizing items', 'syncItems'],
                'customers' => ['Synchronizing customers', 'syncCustomers'],
                'vendors' => ['Synchronizing vendors', 'syncVendors'],
                'purchases' => ['Importing purchase invoices', 'syncPurchaseInvoices'],
                'salespeople' => ['Synchronizing salespeople', 'syncSalespeople'],
                'inventory' => ['Synchronizing inventory', 'syncInventory'],
                'sales' => ['Posting pending POS sales', 'syncPendingSales'],
                'invoice_payments' => ['Checking BC invoice balances', 'syncInvoicePayments'],
            ];
            $weights = self::SYNC_STEP_WEIGHTS;
            if ($this->settings->business_central_price_snapshot_sync_enabled) {
                $steps = array_slice($steps, 0, 2, true)
                    + ['prices' => ['Synchronizing sales prices and promotions', 'syncPrices']]
                    + array_slice($steps, 2, null, true);
                $weights['items'] -= 5;
                $weights['prices'] = 5;
            }
            $result = ['enabled' => true];
            $counts = [];
            $priceSyncWarning = null;
            $progressBase = 0;
            foreach ($steps as $key => [$label, $method]) {
                $this->syncProgressBase = $progressBase;
                $this->syncCurrentStepWeight = $weights[$key];
                $this->lastStepFractionReportAt = 0.0;
                $this->reportSyncProgress(['step' => $label, 'step_key' => $key, 'counts' => $counts, 'progress' => $progressBase]);
                try {
                    $result[$key] = $this->{$method}();
                    $counts[$key] = $result[$key];
                    if ($key === 'prices') {
                        $this->settings->update(['business_central_price_sync_failed' => false]);
                        $priceSyncCompleted = true;
                    }
                } catch (\Exception $e) {
                    if ($key !== 'prices') {
                        throw $e;
                    }
                    $this->settings->update(['business_central_price_sync_failed' => true]);
                    $priceSyncCompleted = true;
                    $result[$key] = null;
                    $priceSyncWarning = 'Business Central price synchronization failed; the last successful price snapshot was retained if available. '
                        .BusinessCentralResponseException::messageForUser($e);
                    Log::warning('Business Central price synchronization failed.', ['exception' => $e]);
                }
                $progressBase += $weights[$key];
            }

            $result['invoice_payments_unresolved'] = count($this->invoicePaymentWarnings);
            if ($this->settings->business_central_price_snapshot_sync_enabled) {
                $result['price_sync_warning'] = $priceSyncWarning;
            }
            $warnings = [];
            if ($priceSyncWarning !== null) {
                $warnings[] = $priceSyncWarning;
            }
            if ($this->invoicePaymentWarnings) {
                $warnings[] = count($this->invoicePaymentWarnings).' invoice balance(s) unresolved: '.implode(' ', array_slice($this->invoicePaymentWarnings, 0, 3));
            }
            if (BusinessCentralSaleSubmission::available()) {
                $businessId = (int) $this->settings->business_central_business_id;
                $heldSales = BusinessCentralMapping::where('business_id', $businessId)
                    ->where('entity_type', 'sale')
                    ->where(function ($query) {
                        $query->where('status', 'held')
                            ->orWhere(fn ($posting) => $posting->where('status', 'posting')->where('updated_at', '<', now()->subMinutes(5)));
                    })->count();
                $heldSubmissions = DB::table('bc_sale_submission_guards')
                    ->where('business_id', $businessId)
                    ->where(function ($query) {
                        $query->where('status', 'held')
                            ->orWhere(fn ($processing) => $processing->where('status', 'processing')->where('updated_at', '<', now()->subMinutes(5)));
                    })->count();
                $result['sales_requiring_reconciliation'] = $heldSales + $heldSubmissions;
                if ($result['sales_requiring_reconciliation'] > 0) {
                    $warnings[] = $result['sales_requiring_reconciliation'].' sale posting(s) require Business Central reconciliation. Do not retry them.';
                }
            }
            $warningMessage = $warnings ? implode(' ', $warnings) : null;
            $this->settings->update([
                'business_central_last_sync_at' => now(),
                'business_central_last_error' => $warningMessage,
            ]);
            $this->reportSyncProgress([
                'state' => $warningMessage === null ? 'succeeded' : 'warning',
                'step' => null,
                'step_key' => null,
                'counts' => $counts,
                'invoice_payments_unresolved' => $result['invoice_payments_unresolved'],
                'progress' => 100,
                'message' => sprintf(
                    'Synchronized %d items, %d customers, %d vendors, %d purchase invoices, %d salespeople, %d inventory rows, %d sales, and %d invoice balances.',
                    $result['items'],
                    $result['customers'],
                    $result['vendors'],
                    $result['purchases'],
                    $result['salespeople'],
                    $result['inventory'],
                    $result['sales'],
                    $result['invoice_payments']
                ).($warningMessage === null ? '' : ' '.$warningMessage),
                'finished_at' => now()->toDateTimeString(),
            ]);

            return $result;
        } catch (Throwable $e) {
            if ($this->settings->business_central_price_snapshot_sync_enabled && ! $priceSyncCompleted) {
                $this->settings->update(['business_central_price_sync_failed' => true]);
            }
            $this->recordFailure($e);
            $this->reportSyncProgress([
                'state' => 'failed',
                'message' => BusinessCentralResponseException::messageForUser($e),
                'finished_at' => now()->toDateTimeString(),
            ]);
            throw $e;
        }
    }

    public function syncPrices(): int
    {
        if (! $this->enabledFor() || ! $this->settings->business_central_price_snapshot_sync_enabled) {
            return 0;
        }

        return app(BusinessCentralPriceSnapshotService::class)->synchronize($this->settings, $this->client());
    }

    /**
     * Last reported synchronization status, polled by the Operations Hub so
     * administrators can watch a background "Save and sync now" run.
     */
    public static function syncStatus(): array
    {
        $status = Cache::get(self::SYNC_STATUS_CACHE_KEY);

        return is_array($status) && ! empty($status) ? $status : ['state' => 'idle'];
    }

    /**
     * Merges fresh attributes over the cached status so each step update
     * keeps the run's started_at and accumulated counts. Status reporting
     * must never break synchronization itself.
     */
    protected function reportSyncProgress(array $attributes): void
    {
        try {
            // Heartbeat lets the UI detect a stalled or dead run.
            $attributes['business_id'] = (int) ($this->settings?->business_central_business_id);
            $attributes['updated_at'] = now()->toDateTimeString();
            $status = Cache::get(self::SYNC_STATUS_CACHE_KEY);
            Cache::put(
                self::SYNC_STATUS_CACHE_KEY,
                array_merge(is_array($status) ? $status : [], $attributes),
                now()->addHours(6)
            );
        } catch (Throwable $e) {
            Log::warning('Failed to record Business Central sync progress.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Reports fractional progress inside the current step, throttled so long
     * loops do not hammer the cache. The fraction maps into the step's share
     * of the overall percentage.
     */
    protected function reportStepFraction(int $done, int $total): void
    {
        if ($total <= 0 || $this->syncCurrentStepWeight <= 0) {
            return;
        }
        $now = microtime(true);
        if ($now - $this->lastStepFractionReportAt < 2) {
            return;
        }
        $this->lastStepFractionReportAt = $now;
        $progress = $this->syncProgressBase + $this->syncCurrentStepWeight * min($done / $total, 1);
        $this->reportSyncProgress(['progress' => (int) round($progress)]);
    }

    /**
     * Live status of one sale posting, shown on the POS page so cashiers see
     * what Business Central is doing instead of a silent spinner.
     */
    public static function salePostStatus(string $token): array
    {
        $token = preg_replace('/[^A-Za-z0-9_\-]/', '', $token);
        $status = $token === '' ? null : Cache::get('bc_sale_post_status_'.$token);

        return is_array($status) && ! empty($status) ? $status : ['state' => 'idle'];
    }

    protected function reportSalePostStatus(array $attributes): void
    {
        $token = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) self::$salePostStatusToken);
        if ($token === '') {
            return;
        }
        try {
            $key = 'bc_sale_post_status_'.$token;
            $attributes['updated_at'] = now()->toDateTimeString();
            Cache::put($key, array_merge((array) Cache::get($key, []), $attributes), now()->addMinutes(15));
        } catch (Throwable $e) {
            // Status display must never break the sale itself.
        }
    }

    public function syncInvoicePayments(): int
    {
        $this->invoicePaymentWarnings = [];
        if (! $this->enabledFor()) {
            return 0;
        }
        $businessId = (int) $this->settings->business_central_business_id;
        $count = 0;
        $client = $this->client();
        $enrollPosSales = $this->settings->business_central_pos_balance_sync_enabled
            ?? config('services.business_central_pos_balance_sync', false);
        $transactions = Transaction::where('business_id', $businessId)
            ->where('type', 'sell')->where('status', 'final')
            ->where(function ($query) use ($enrollPosSales) {
                $query->where('is_direct_sale', true)
                    ->orWhere(function ($pos) use ($enrollPosSales) {
                        $pos->where('is_direct_sale', false)
                            ->where('is_suspend', false)
                            ->where(function ($balance) use ($enrollPosSales) {
                                $balance->whereNotNull('bc_invoice_payment_synced_at')
                                    ->when($enrollPosSales, fn ($query) => $query->orWhereIn('payment_status', ['due', 'partial']));
                            });
                    });
            })
            ->where(fn ($query) => $query->whereNull('sub_type')->orWhere('sub_type', '!=', 'subscription_invoice'))
            ->whereIn('id', BusinessCentralMapping::where('business_id', $businessId)
                ->where('entity_type', 'sale')->where('status', 'synced')->select('local_id'))
            ->get();

        foreach ($transactions as $transaction) {
            $mapping = BusinessCentralMapping::where('business_id', $businessId)
                ->where('entity_type', 'sale')->where('local_id', $transaction->id)->firstOrFail();
            $customerNumber = BusinessCentralMapping::where('business_id', $businessId)
                ->where('entity_type', 'customer')->where('local_id', $transaction->contact_id)
                ->value('bc_number');
            if (empty($customerNumber) || empty($mapping->bc_number)) {
                throw new RuntimeException('Cannot check the BC invoice balance: the customer or posted invoice number is missing for sale '.$transaction->invoice_no.'.');
            }
            $rows = $client->customerInvoiceLedger($customerNumber, $mapping->bc_number);
            if ($rows === []) {
                $message = 'Invoice settlement unresolved: no BC customer ledger invoice was found for '
                    .$mapping->bc_number.' (POS '.$transaction->invoice_no.'). Check the BC company and historical invoice mapping; the invoice was not reposted.';
                $mapping->update(['last_error' => $message]);
                if ($transaction->is_direct_sale && $transaction->bc_invoice_payment_synced_at === null && $transaction->payment_status !== 'due') {
                    $transaction->update(['payment_status' => 'due']);
                }
                $this->invoicePaymentWarnings[] = $message;
                Log::warning('Business Central invoice settlement unresolved.', [
                    'transaction_id' => $transaction->id,
                    'bc_invoice_number' => $mapping->bc_number,
                    'error' => $message,
                ]);
                $this->reportStepFraction($count + count($this->invoicePaymentWarnings), $transactions->count());

                continue;
            }
            if (count($rows) !== 1) {
                throw new RuntimeException('Expected one BC customer ledger invoice for '.$mapping->bc_number.'; found '.count($rows).'.');
            }
            $entry = $rows[0];
            if (($entry['customerNumber'] ?? null) !== $customerNumber
                || ($entry['documentNumber'] ?? null) !== $mapping->bc_number
                || ! is_numeric($entry['amount'] ?? null)
                || ! is_numeric($entry['remainingAmount'] ?? null)
                || ! is_bool($entry['open'] ?? null)) {
                throw new RuntimeException('BC returned invalid customer ledger data for invoice '.$mapping->bc_number.'.');
            }
            $amount = (float) $entry['amount'];
            $remaining = (float) $entry['remainingAmount'];
            if ($amount < 0 || $remaining < 0 || $remaining > $amount
                || (! $entry['open'] && $remaining !== 0.0)) {
                throw new RuntimeException('BC returned inconsistent customer ledger amounts for invoice '.$mapping->bc_number.'.');
            }
            DB::transaction(function () use ($transaction, $amount, $remaining, $entry) {
                $transaction->refresh();
                $transaction->fill([
                    'bc_invoice_amount' => $amount,
                    'bc_invoice_remaining_amount' => $remaining,
                    'bc_invoice_open' => $entry['open'],
                    'bc_invoice_payment_synced_at' => now(),
                ]);
                $transaction->payment_status = $transaction->businessCentralPaymentStatus();
                $transaction->save();
            });
            $mapping->update(['last_error' => null]);
            $count++;
            $this->reportStepFraction($count + count($this->invoicePaymentWarnings), $transactions->count());
        }

        return $count;
    }

    public function syncSale(Transaction $transaction): bool
    {
        if (! $this->enabledFor((int) $transaction->business_id)
            || $transaction->type !== 'sell'
            || $transaction->status !== 'final'
            || $transaction->is_suspend
            || $transaction->sub_type === 'subscription_invoice') {
            return false;
        }

        $guarded = BusinessCentralSaleSubmission::available();
        $postingKey = null;
        if ($guarded) {
            $postingKey = $transaction->bc_posting_key
                ?: BusinessCentralSaleSubmission::existingSaleKey((int) $transaction->business_id, (int) $transaction->id);
            $submission = BusinessCentralSaleSubmission::current();
            if (DB::transactionLevel() > 0 && (! $submission || $submission->postingKey !== $postingKey)) {
                throw new RuntimeException('The Business Central sale was not reserved before the POS transaction began.');
            }
        }

        $mapping = $this->mapping('sale', $transaction->id);
        if ($guarded) {
            $mapping->refresh();
        }
        $previousStatus = $mapping->status;
        $previousError = $mapping->last_error;
        $recovering = $guarded && $previousStatus === 'held' && $this->recoversHeldSales();
        if ($guarded) {
            if ($previousStatus === 'posting' || ($previousStatus === 'held' && ! $recovering)) {
                throw new BusinessCentralSaleReconciliationRequired(
                    'This sale is being posted or requires Business Central reconciliation. Do not retry it. Reference: '.BusinessCentralSaleSubmission::displayReference($postingKey)
                );
            }
            $claimed = BusinessCentralMapping::whereKey($mapping->id)
                ->where('status', $previousStatus)
                ->update(['status' => 'posting', 'updated_at' => now()]);
            if ($claimed !== 1) {
                throw new RuntimeException('This sale is already being posted. Do not retry it.');
            }
            $mapping->refresh();
        }
        $remoteStarted = false;
        $paymentPlan = $mapping->payment_plan;
        $settlementReconciled = is_array($paymentPlan) && ($paymentPlan['bc_settled'] ?? false) === true;
        try {
            if ($guarded && ! $this->client()->hasSalesCodeunit()) {
                throw new RuntimeException('Safe Business Central sale posting requires the updated BreMac POS sales codeunit.');
            }
            $this->prepareBranchPaymentPlan($transaction, $mapping, $previousStatus);
            $paymentPlan = $mapping->payment_plan;
            $settlementReconciled = is_array($paymentPlan) && ($paymentPlan['bc_settled'] ?? false) === true;
            if ($recovering && $mapping->payment_plan === null
                && ($transaction->payment_lines()->where('amount', '!=', 0)->exists()
                    || \App\MpesaPayment::where('business_id', $transaction->business_id)
                        ->where('consumed_by_transaction_id', $transaction->id)
                        ->where('payment_type', 'sell')->where('transaction_status', 'paid')->exists())) {
                $this->reconcileSettledLegacySale($transaction, $mapping);

                return true;
            }
            if ($settlementReconciled) {
                if ($recovering || empty($mapping->bc_id) || empty($mapping->bc_number) || $mapping->last_synced_at === null
                    || ($paymentPlan['signature'] ?? null) !== $this->paymentPlanSignature($transaction)) {
                    throw new RuntimeException('The reconciled BC settlement or its POS payments require manual review.');
                }
                $mapping->update(['status' => 'synced', 'last_error' => null]);

                return true;
            }
            $usePlan = $mapping->payment_plan !== null
                && $this->settings->business_central_mpesa_auto_post_enabled
                && ! $transaction->is_direct_sale;
            if ($usePlan && $previousStatus === 'synced' && ! empty($mapping->payment_plan['retain'])
                && $mapping->payment_plan['signature'] !== $this->paymentPlanSignature($transaction)
                && $mapping->payment_plan['signature'] !== $this->paymentPlanSignature($transaction, true)) {
                $this->extendSyncedPaymentPlan($transaction, $mapping);
            }
            if ($usePlan
                && $mapping->payment_plan['signature'] !== $this->paymentPlanSignature($transaction)
                && $mapping->payment_plan['signature'] !== $this->paymentPlanSignature($transaction, true)) {
                throw new RuntimeException('POS payments changed after BC posting began. Reconcile this sale in Business Central before retrying.');
            }
            $payments = $usePlan ? $mapping->payment_plan['payments'] : $this->posPaymentPayloads($transaction);
            if ($recovering && ! $usePlan && ! empty($paymentPlan['payments'])) {
                throw new RuntimeException('Automatic BC payment posting is disabled. Reconcile this sale and its payments manually.');
            }
            foreach ($payments as $payment) {
                if (! empty($payment['unappliedAmount'])) {
                    $capabilities = $this->client()->posPaymentCapabilities();
                    if (empty($capabilities['unappliedPayments'])) {
                        throw new RuntimeException('Publish the updated Business Central sales codeunit before posting payments with unapplied change.');
                    }
                    break;
                }
            }
            if (! $recovering && (($guarded ? $previousStatus : $mapping->status) === 'synced'
                || (! empty($mapping->bc_id) && $mapping->last_synced_at !== null))) {
                if ($mapping->payment_plan === null
                    && ($this->hasPaymentChange($payments) || ($guarded && $payments !== []))) {
                    $mapping->update(['payment_plan' => [
                        'signature' => $this->paymentPlanSignature($transaction), 'payments' => $payments,
                    ]]);
                }
                if ($guarded && $payments !== []) {
                    $remoteStarted = true;
                    BusinessCentralSaleSubmission::current()?->markRemoteStarted();
                }
                $this->applyPosPayments($payments, $mapping);
                if ($mapping->status !== 'synced') {
                    $updates = ['status' => 'synced', 'last_error' => null];
                    if ($mapping->payment_plan !== null && empty($mapping->payment_plan['retain'])
                        && ! $this->hasPaymentChange($mapping->payment_plan['payments'])) {
                        $updates['payment_plan'] = null;
                    }
                    $mapping->update($updates);
                    $this->reportSalePostStatus([
                        'state' => 'done',
                        'step' => 'Payments applied to '.($mapping->bc_number ?? 'the Business Central invoice'),
                        'invoice_number' => $mapping->bc_number,
                    ]);
                }
                return true;
            }
            $client = $this->client();
            $this->reportSalePostStatus([
                'state' => 'preparing',
                'step' => 'Checking the Business Central branch, customer, and salesperson',
                'started_at' => now()->toDateTimeString(),
            ]);
            $branchRouting = ! empty($transaction->bc_sale_location_code);
            $locationMapping = BusinessCentralLocationMapping::where('business_id', $transaction->business_id)
                ->where('pos_location_id', $transaction->location_id)
                ->where('enabled', true)
                ->first();
            if (! $branchRouting && ! $locationMapping) {
                throw new RuntimeException('The POS sale location is not mapped to a Business Central location.');
            }
            $locationCode = $branchRouting ? $transaction->bc_sale_location_code : $locationMapping->bc_location_code;
            $bcLocationId = $branchRouting ? null : $this->resolveBcLocationId($locationMapping);

            $transaction->loadMissing(['contact', 'sell_lines.product.unit', 'sell_lines.sub_unit', 'sell_lines.variations']);
            $customerMapping = BusinessCentralMapping::where('business_id', $transaction->business_id)
                ->where('entity_type', 'customer')
                ->where('local_id', $transaction->contact_id)
                ->where('status', 'synced')
                ->first();
            $customerNumber = trim((string) ($customerMapping->bc_number ?? optional($transaction->contact)->custom_field1));
            if ($customerNumber === '') {
                throw new RuntimeException('The sale customer is not synchronized with Business Central.');
            }

            $salesperson = BusinessCentralSalesperson::where('business_id', $transaction->business_id)
                ->where('pos_user_id', $transaction->created_by)
                ->where('available_in_bc', true)
                ->where('blocked', false)
                ->first();
            if (! $salesperson) {
                $userName = optional(User::find($transaction->created_by))->user_full_name
                    ?: 'user ID '.$transaction->created_by;
                throw new RuntimeException(
                    'POS user '.$userName.' is not mapped to an active Business Central salesperson.'
                );
            }

            if ($branchRouting && ! $client->hasSalesCodeunit()) {
                throw new RuntimeException('Business Central branch routing requires the updated BreMac POS sales codeunit.');
            }
            $externalNumber = str_replace("'", "''", (string) $transaction->invoice_no);
            $invoiceDate = Carbon::parse($transaction->transaction_date)->format('Y-m-d');
            $linePayloads = [];
            $vat = new BusinessCentralVatService($this->settings);
            $vatEnabled = $vat->enabledFor((int) $transaction->business_id);
            $vatRounding = $vatEnabled ? $vat->rounding((int) $transaction->contact_id) : null;
            $roundingLines = [];
            foreach ($transaction->sell_lines as $line) {
                $payload = $this->saleLinePayload($line, (int) $transaction->business_id);
                if ($vatEnabled) {
                    $setup = $vat->taxFor($payload['lineObjectNumber'], (int) $transaction->contact_id);
                    if ((int) $line->tax_id !== (int) $setup['taxId']) {
                        throw new RuntimeException('The POS sale VAT does not match the customer BC setup for '.$payload['lineObjectNumber'].'. Reconcile before posting.');
                    }
                    $roundingLines[] = [
                        'quantity' => $payload['quantity'], 'unitPrice' => $payload['unitPrice'],
                        'discountType' => $line->line_discount_type ?? 'fixed',
                        'discount' => $line->line_discount_type === 'percentage' ? (float) $line->line_discount_amount
                            : (float) $line->line_discount_amount * (float) $line->quantity / $payload['quantity'],
                        'rate' => $setup['rate'], 'group' => $setup['group'],
                    ];
                    $payload['vatProductPostingGroup'] = $setup['productGroup'];
                    $payload['vatBusinessPostingGroup'] = $setup['businessGroup'];
                    $payload['vatPercent'] = (float) $setup['rate'];
                }
                $linePayloads[] = $payload;
            }
            if (collect($linePayloads)->contains(fn ($line) => array_key_exists('expectedQtyPerUnit', $line))
                && (! $guarded || ! $client->hasSalesCodeunit())) {
                throw new RuntimeException('Business Central priced sales require guarded posting with the updated sales codeunit.');
            }
            if ($vatEnabled) {
                $roundedLines = $vatRounding->lines($roundingLines);
                foreach ($transaction->sell_lines->values() as $key => $line) {
                    if ($line->line_discount_type === 'fixed') {
                        $linePayloads[$key]['discountAmount'] = $roundedLines[$key]['discount'];
                    }
                    $gross = $line->bc_line_total ?? (float) $line->unit_price_inc_tax * (float) $line->quantity;
                    $taxAmount = $line->bc_line_vat_amount ?? (float) $line->item_tax * (float) $line->quantity;
                    if (abs($gross - $roundedLines[$key]['gross']) > 0.01 || abs($taxAmount - $roundedLines[$key]['vat']) > 0.01) {
                        throw new RuntimeException('The POS sale VAT does not match BC rounding. Reconcile the sale before posting.');
                    }
                }
                $roundedTotal = $vatRounding->total(array_sum(array_column($roundedLines, 'gross')));
                if (abs($roundedTotal - (float) $transaction->final_total) > 0.01) {
                    throw new RuntimeException('The POS sale total does not match BC invoice rounding. Reconcile before posting.');
                }
            }
            if ($vatEnabled && ! $client->hasSalesCodeunit()) {
                throw new RuntimeException('BC VAT synchronization requires the updated sales codeunit.');
            }

            if ($client->hasSalesCodeunit()) {
                if ($guarded && ! $recovering && $mapping->payment_plan === null && $payments !== []) {
                    $mapping->update(['payment_plan' => [
                        'signature' => $this->paymentPlanSignature($transaction), 'payments' => $payments,
                    ]]);
                }
                $this->reportSalePostStatus([
                    'state' => 'posting',
                    'step' => $this->allocatesItemTracking()
                        ? 'Business Central is allocating lot numbers and posting'
                        : 'Business Central is posting the sale',
                    'line_count' => count($linePayloads),
                ]);
                try {
                    $salePayload = [
                        'externalDocumentNumber' => (string) $transaction->invoice_no,
                        'customerNumber' => $customerNumber,
                        'customerKraPin' => $this->capturesCustomerKraPinFor((int) $transaction->business_id)
                            ? (string) ($transaction->customer_kra_pin ?? '')
                            : '',
                        'postingDate' => $invoiceDate,
                        'salespersonCode' => $salesperson->code,
                        'locationCode' => $locationCode,
                        'allocateItemTracking' => $this->allocatesItemTracking(),
                        // The cashier's name lands in BC's "Your Reference"
                        // so every posted document links back to the POS user.
                        'posUserName' => trim((string) optional(User::find($transaction->created_by))->user_full_name),
                        'lines' => $linePayloads,
                    ];
                    if ($vatEnabled) {
                        $salePayload['validateVat'] = true;
                        $salePayload['expectedTotalIncludingVat'] = (float) $transaction->final_total;
                        $salePayload['documentCurrencyCode'] = $vatRounding->settings['currencyCode'];
                    }
                    if ($guarded) {
                        $salePayload['postingKey'] = $postingKey;
                        if (! $recovering) {
                            $remoteStarted = true;
                            BusinessCentralSaleSubmission::current()?->markRemoteStarted();
                        }
                    }
                    $posted = $recovering
                        ? $client->verifyPostedSale($salePayload, $branchRouting)
                        : $client->postSale($salePayload, $branchRouting, $guarded);
                    if ($guarded && array_key_exists('rejectedBeforePosting', $posted)) {
                        $rejectedItemIndex = null;
                        if (is_string($posted['itemNumber'] ?? null)) {
                            foreach ($linePayloads as $index => $linePayload) {
                                if ($linePayload['lineObjectNumber'] === $posted['itemNumber']) {
                                    $rejectedItemIndex = $index;
                                    break;
                                }
                            }
                        }
                        if (! $recovering
                            && ($posted['success'] ?? null) === true
                            && $posted['rejectedBeforePosting'] === true
                            && ($posted['postingKey'] ?? null) === $postingKey
                            && (in_array($posted['errorCode'] ?? null, ['posting_date_not_allowed', 'sale_validation_failed'], true)
                                || (($posted['errorCode'] ?? null) === 'price_below_cost' && $rejectedItemIndex !== null))
                            && (empty($posted['itemNumber']) || $rejectedItemIndex !== null)
                            && is_string($posted['message'] ?? null)
                            && trim($posted['message']) !== ''
                            && empty($posted['id']) && empty($posted['number'])) {
                            $remoteStarted = false;
                            BusinessCentralSaleSubmission::current()?->markRemoteRejectedBeforePosting();
                            $message = $posted['message'];
                            if ($rejectedItemIndex !== null) {
                                $productName = $transaction->sell_lines->values()->get($rejectedItemIndex)?->product?->name;
                                $message = 'Item '.$posted['itemNumber'].($productName ? ' ('.$productName.')' : '')
                                    .': '.$message.(($posted['errorCode'] ?? null) === 'price_below_cost'
                                        ? ' Correct the selling price or remove this item and try again.'
                                        : ' Correct this item or remove it and try again.');
                            }
                            throw new BusinessCentralResponseException($message, 'Business Central could not post guarded POS sale');
                        }
                        throw new RuntimeException('Business Central returned an invalid pre-post rejection. Reconcile this sale before retrying.');
                    }
                    if ($guarded && (empty($posted['id']) || empty($posted['number']))) {
                        throw new RuntimeException('Business Central did not return a posted invoice identity. Reconcile this sale before retrying.');
                    }
                } catch (ConnectionException $connectionError) {
                    if ($guarded) {
                        throw $connectionError;
                    }
                    // BC keeps processing when the HTTP connection times out;
                    // treat the posting as done when the invoice exists so a
                    // slow posting never cancels an actually posted sale.
                    $this->reportSalePostStatus([
                        'state' => 'posting',
                        'step' => 'Connection interrupted; verifying whether Business Central posted the sale',
                    ]);
                    $posted = $this->findPostedInvoiceByExternalNumber($client, $externalNumber);
                    if ($posted === null) {
                        throw $connectionError;
                    }
                }
                $mapping->update([
                    'bc_id' => $posted['id'] ?? null,
                    'bc_number' => $posted['number'] ?? null,
                    'status' => $guarded ? 'posting' : 'synced',
                    'last_error' => null,
                    'last_synced_at' => now(),
                ]);
                if ($mapping->payment_plan === null && $this->hasPaymentChange($payments)) {
                    $mapping->update(['payment_plan' => [
                        'signature' => $this->paymentPlanSignature($transaction), 'payments' => $payments,
                    ]]);
                }
                $this->applyPosPayments($payments, $mapping);
                if ($guarded) {
                    $updates = ['status' => 'synced', 'last_error' => null];
                    if ($mapping->payment_plan !== null && empty($mapping->payment_plan['retain'])
                        && ! $this->hasPaymentChange($mapping->payment_plan['payments'])) {
                        $updates['payment_plan'] = null;
                    }
                    $mapping->update($updates);
                }
                $this->reportSalePostStatus([
                    'state' => 'done',
                    'step' => 'Posted as '.($posted['number'] ?? 'a Business Central invoice'),
                    'invoice_number' => $posted['number'] ?? null,
                ]);

                return true;
            }

            if ($this->capturesCustomerKraPinFor((int) $transaction->business_id)
                && ! empty($transaction->customer_kra_pin)) {
                throw new RuntimeException('Posting a per-invoice customer KRA PIN requires the updated BreMac POS sales codeunit in Business Central.');
            }

            $existingInvoices = $client->getCollection('salesInvoices', [
                '$filter' => "externalDocumentNumber eq '".$externalNumber."'",
                '$select' => 'id,number,externalDocumentNumber,status',
                '$top' => 1,
            ]);
            if (! empty($existingInvoices)) {
                $existingInvoice = $existingInvoices[0];
                if (strtolower((string) ($existingInvoice['status'] ?? '')) !== 'draft') {
                    $mapping->update([
                        'bc_id' => $existingInvoice['id'] ?? $mapping->bc_id,
                        'bc_number' => $existingInvoice['number'] ?? $mapping->bc_number,
                        'status' => 'synced',
                        'last_error' => null,
                        'last_synced_at' => now(),
                    ]);

                    return true;
                }

                $mapping->update([
                    'bc_id' => $existingInvoice['id'] ?? null,
                    'bc_number' => $existingInvoice['number'] ?? null,
                ]);
            }

            if (! empty($mapping->bc_id)) {
                if (! $client->delete('salesInvoices('.rawurlencode($mapping->bc_id).')')) {
                    throw new RuntimeException('The previous Business Central invoice could not be reconciled. Check BC before retrying to avoid a duplicate.');
                }
                $mapping->update(['bc_id' => null, 'bc_number' => null]);
            }

            $invoice = $client->post('salesInvoices', [
                'customerNumber' => $customerNumber,
                'invoiceDate' => $invoiceDate,
                'postingDate' => $invoiceDate,
                'externalDocumentNumber' => (string) $transaction->invoice_no,
                'salesperson' => $salesperson->code,
            ]);
            $mapping->update([
                'bc_id' => $invoice['id'] ?? null,
                'bc_number' => $invoice['number'] ?? null,
                'status' => 'pending',
                'last_error' => null,
            ]);

            foreach ($linePayloads as $linePayload) {
                $linePayload['locationId'] = $bcLocationId;
                $client->post(
                    'salesInvoices('.rawurlencode($invoice['id']).')/salesInvoiceLines',
                    $linePayload
                );
            }

            $posted = $client->postAbsolute(
                $client->resourceUrl('salesInvoices('.rawurlencode($invoice['id']).')/Microsoft.NAV.post')
            );
            $mapping->update([
                'bc_id' => $posted['id'] ?? $mapping->bc_id,
                'bc_number' => $posted['number'] ?? $mapping->bc_number,
                'status' => 'synced',
                'last_error' => null,
                'last_synced_at' => now(),
            ]);

            return true;
        } catch (Throwable $e) {
            if (! $guarded && ! $settlementReconciled && ! empty($mapping->bc_id) && $mapping->last_synced_at === null) {
                try {
                    if ($this->client()->delete('salesInvoices('.rawurlencode($mapping->bc_id).')')) {
                        $mapping->bc_id = null;
                        $mapping->bc_number = null;
                    }
                } catch (Throwable $cleanupError) {
                    Log::warning('Business Central draft invoice cleanup failed.', [
                        'transaction_id' => $transaction->id,
                        'bc_id' => $mapping->bc_id,
                        'error' => $cleanupError->getMessage(),
                    ]);
                }
            }
            $lastError = $e->getMessage();
            if ($recovering && $previousError && ! str_contains($previousError, $lastError)) {
                $lastError = mb_substr($previousError, 0, 32000)."\n\nLatest recovery check: ".$lastError;
            } elseif ($recovering && $previousError) {
                $lastError = $previousError;
            }
            $mapping->update([
                'status' => $settlementReconciled || ($guarded && ($remoteStarted || $recovering)) ? 'held' : 'failed',
                'last_error' => mb_substr($lastError, 0, 65535),
            ]);
            $this->recordFailure($e);
            $this->reportSalePostStatus([
                'state' => 'failed',
                'step' => $e->getMessage(),
            ]);
            if ($settlementReconciled || ($guarded && ($remoteStarted || $recovering))) {
                $bcError = $e instanceof BusinessCentralResponseException && trim($e->bcMessage) !== ''
                    ? $e->bcMessage : null;
                if ($bcError !== null) {
                    BusinessCentralSaleSubmission::current()?->recordBcError($bcError);
                }
                throw new BusinessCentralSaleReconciliationRequired(
                    BusinessCentralSaleSubmission::reconciliationMessage($postingKey, $bcError),
                    0,
                    $e
                );
            }
            throw $e;
        }
    }

    /**
     * Resolves the posted, non-draft invoice carrying the sale's external
     * document number; used to recover when the posting response was lost.
     */
    protected function findPostedInvoiceByExternalNumber(BusinessCentralClient $client, string $externalNumber): ?array
    {
        try {
            $invoices = $client->getCollection('salesInvoices', [
                '$filter' => "externalDocumentNumber eq '".$externalNumber."'",
                '$select' => 'id,number,externalDocumentNumber,status,totalAmountIncludingTax',
            ]);
        } catch (Throwable $e) {
            return null;
        }
        foreach ($invoices as $invoice) {
            if (strtolower((string) ($invoice['status'] ?? '')) !== 'draft'
                && (float) ($invoice['totalAmountIncludingTax'] ?? 0) != 0.0) {
                return $invoice;
            }
        }

        return null;
    }

    protected function reconcileSettledLegacySale(Transaction $transaction, BusinessCentralMapping $mapping): void
    {
        if (empty($mapping->bc_id) || empty($mapping->bc_number) || $mapping->last_synced_at === null) {
            throw new RuntimeException('The original POS payment plan was not saved and no previously posted BC invoice is recorded. Reconcile this sale manually.');
        }

        $customerNumber = BusinessCentralMapping::where('business_id', $transaction->business_id)
            ->where('entity_type', 'customer')->where('local_id', $transaction->contact_id)
            ->where('status', 'synced')->value('bc_number');
        if (empty($customerNumber)) {
            throw new RuntimeException('Cannot reconcile BC settlement without a synchronized customer.');
        }
        $paymentSignature = $this->paymentPlanSignature($transaction);
        $invoiceNumber = $mapping->bc_number;
        $invoiceId = $mapping->bc_id;
        $client = $this->client();
        $invoices = $client->getCollection('salesInvoices', [
            '$filter' => "number eq '".str_replace("'", "''", $invoiceNumber)."'",
            '$select' => 'id,number,externalDocumentNumber,customerNumber,status,totalAmountIncludingTax',
        ]);
        if (count($invoices) !== 1) {
            throw new RuntimeException('Cannot reconcile BC settlement: the recorded invoice was not uniquely found.');
        }
        $invoice = $invoices[0];
        $amount = $invoice['totalAmountIncludingTax'] ?? null;
        if (strcasecmp(trim((string) ($invoice['id'] ?? ''), '{}'), trim((string) $invoiceId, '{}')) !== 0
            || ($invoice['number'] ?? null) !== $invoiceNumber
            || ($invoice['externalDocumentNumber'] ?? null) !== (string) $transaction->invoice_no
            || ($invoice['customerNumber'] ?? null) !== $customerNumber
            || strtolower((string) ($invoice['status'] ?? '')) !== 'paid'
            || ! is_numeric($amount) || ! is_finite((float) $amount)
            || (float) $amount <= 0
            || (int) round((float) $amount * 10000) !== (int) round((float) $transaction->final_total * 10000)) {
            throw new RuntimeException('Cannot reconcile BC settlement: the invoice identity, customer, total or paid status does not match POS.');
        }
        $ledger = $client->customerInvoiceLedger($customerNumber, $invoiceNumber);
        if (count($ledger) !== 1
            || ($ledger[0]['customerNumber'] ?? null) !== $customerNumber
            || ($ledger[0]['documentNumber'] ?? null) !== $invoiceNumber
            || ($ledger[0]['open'] ?? null) !== false
            || ! is_numeric($ledger[0]['amount'] ?? null)
            || ! is_numeric($ledger[0]['remainingAmount'] ?? null)
            || ! is_finite((float) $ledger[0]['amount'])
            || ! is_finite((float) $ledger[0]['remainingAmount'])
            || (float) $ledger[0]['remainingAmount'] !== 0.0
            || (int) round((float) $ledger[0]['amount'] * 10000) !== (int) round((float) $amount * 10000)) {
            throw new RuntimeException('Cannot reconcile BC settlement: the customer ledger does not confirm the invoice is fully settled.');
        }

        DB::transaction(function () use ($transaction, $mapping, $customerNumber, $invoiceNumber, $invoiceId, $amount, $paymentSignature) {
            $lockedMapping = BusinessCentralMapping::whereKey($mapping->id)->lockForUpdate()->firstOrFail();
            $sale = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            $currentCustomer = BusinessCentralMapping::where('business_id', $sale->business_id)
                ->where('entity_type', 'customer')->where('local_id', $sale->contact_id)
                ->where('status', 'synced')->lockForUpdate()->value('bc_number');
            if ($lockedMapping->status !== 'posting' || $lockedMapping->payment_plan !== null
                || $lockedMapping->bc_id !== $invoiceId || $lockedMapping->bc_number !== $invoiceNumber
                || $currentCustomer !== $customerNumber
                || $sale->business_id !== $transaction->business_id || $sale->status !== 'final'
                || $sale->is_direct_sale !== $transaction->is_direct_sale
                || $sale->invoice_no !== $transaction->invoice_no || $sale->contact_id !== $transaction->contact_id
                || (int) round((float) $sale->final_total * 10000) !== (int) round((float) $amount * 10000)
                || $this->paymentPlanSignature($sale) !== $paymentSignature) {
                throw new RuntimeException('The POS sale or its payments changed during BC settlement verification. Reconcile it manually.');
            }
            $syncBalance = $this->settings->business_central_pos_balance_sync_enabled
                ?? config('services.business_central_pos_balance_sync', false);
            if ($sale->is_direct_sale || $sale->bc_invoice_payment_synced_at !== null || $syncBalance) {
                $sale->fill([
                    'bc_invoice_amount' => (float) $amount,
                    'bc_invoice_remaining_amount' => 0,
                    'bc_invoice_open' => false,
                    'bc_invoice_payment_synced_at' => now(),
                    'payment_status' => 'paid',
                ])->save();
            }
            $lockedMapping->update([
                'status' => 'synced',
                'last_error' => null,
                'payment_plan' => [
                    'bc_settled' => true,
                    'signature' => $paymentSignature,
                    'payments' => [],
                    'reconciled_at' => now()->toIso8601String(),
                    'bc_invoice_number' => $invoiceNumber,
                ],
            ]);
            Log::info('Business Central settled sale reconciled without posting payments.', [
                'transaction_id' => $sale->id,
                'pos_invoice' => $sale->invoice_no,
                'bc_invoice' => $invoiceNumber,
                'bc_customer' => $customerNumber,
                'amount' => (float) $amount,
            ]);
        });
    }

    /**
     * Serialize activation with the creation of every payment snapshot. A sale
     * already in flight either has its original plan or is held for review.
     */
    protected function prepareBranchPaymentPlan(Transaction $transaction, BusinessCentralMapping $mapping, ?string $previousStatus): void
    {
        if (! Schema::hasColumn('business_central_mappings', 'payment_review_required')) {
            return;
        }

        $needsReview = DB::transaction(function () use ($transaction, $mapping, $previousStatus) {
            $settings = AdminSetting::whereKey($this->settings->id)->lockForUpdate()->firstOrFail();
            $locked = BusinessCentralMapping::whereKey($mapping->id)->lockForUpdate()->firstOrFail();
            $this->settings = $settings;
            if ($locked->payment_review_required) {
                return true;
            }
            if ($settings->business_central_branch_payments_enabled && ! BusinessCentralSaleSubmission::available()) {
                throw new RuntimeException('Branch payment posting requires the Business Central sale guard.');
            }
            if ($locked->payment_plan !== null && $settings->business_central_branch_payments_activated_at
                && empty($locked->payment_plan['bc_settled']) && empty($locked->payment_plan['retain'])) {
                $plan = $locked->payment_plan;
                $plan['retain'] = true;
                $locked->update(['payment_plan' => $plan]);
            }
            if ($previousStatus === 'held' && ! $settings->business_central_branch_payments_enabled
                && $locked->payment_plan === null) {
                return false;
            }
            if ($locked->payment_plan !== null || ! $settings->business_central_mpesa_auto_post_enabled
                || $transaction->is_direct_sale) {
                return false;
            }

            $this->lockSalePayments($transaction);
            $hasPayments = $transaction->payment_lines()->where('amount', '!=', 0)
                ->where('is_return', false)->where('method', '!=', 'advance')->exists()
                || \App\MpesaPayment::where('business_id', $transaction->business_id)
                    ->where('consumed_by_transaction_id', $transaction->id)
                    ->where('payment_type', 'sell')->where('transaction_status', 'paid')->exists();
            if (! $hasPayments) {
                return false;
            }
            if ($settings->business_central_branch_payments_enabled
                && $settings->business_central_branch_payments_activated_at
                && (! $transaction->created_at
                    || $transaction->created_at->lte($settings->business_central_branch_payments_activated_at))) {
                $locked->update(['payment_review_required' => true]);
                return true;
            }

            $payments = $this->posPaymentPayloads($transaction);
            if ($payments !== []) {
                $locked->update(['payment_plan' => [
                    'signature' => $this->paymentPlanSignature($transaction),
                    'payments' => $payments,
                    'retain' => (bool) $settings->business_central_branch_payments_enabled,
                ]]);
            }
            return false;
        });
        $mapping->refresh();
        if ($needsReview) {
            throw new RuntimeException('The original BC payment codes require administrator review before this sale can be retried.');
        }
    }

    protected function paymentMethodCode(Transaction $transaction, string $mode, ?array $approvedMethods = null, ?string $label = null): string
    {
        $global = $mode === 'mpesa'
            ? $this->settings->business_central_mpesa_payment_method
            : ($this->settings->business_central_payment_methods[$mode] ?? '');
        if ($approvedMethods !== null) {
            $code = trim((string) ($approvedMethods[$mode] ?? ''));
        } elseif ($this->settings->business_central_branch_payments_enabled ?? false) {
            $mapping = BusinessCentralLocationMapping::where('business_id', $transaction->business_id)
                ->where('pos_location_id', $transaction->location_id)->where('enabled', true)
                ->whereHas('posLocation', fn ($query) => $query->where('business_id', $transaction->business_id))
                ->first();
            if (! $mapping) {
                throw new RuntimeException('The POS sale branch is not mapped to a Business Central location.');
            }
            $code = trim((string) ($mapping->payment_methods[$mode] ?? ''));
            if ($code === '' && $this->settings->business_central_branch_payment_missing === 'global') {
                $code = trim((string) $global);
            }
        } else {
            $code = trim((string) $global);
        }
        if ($code === '' || strlen($code) > 10) {
            throw new RuntimeException('Configure the '.($label ?? ($mode === 'mpesa' ? 'M-Pesa' : $mode)).' Payment Method Code in BC Payment Settings for this sale branch.');
        }

        return $code;
    }

    public function reviewedPaymentPlan(Transaction $transaction, array $methods): array
    {
        $payments = $this->posPaymentPayloads($transaction, $methods);
        if ($payments === []) {
            throw new RuntimeException('There are no automatic BC payments to approve.');
        }

        return ['signature' => $this->paymentPlanSignature($transaction), 'payments' => $payments, 'retain' => true];
    }

    protected function lockSalePayments(Transaction $transaction): void
    {
        $current = Transaction::where('business_id', $transaction->business_id)->whereKey($transaction->id)
            ->lockForUpdate()->firstOrFail();
        if ((float) $current->final_total !== (float) $transaction->final_total) {
            throw new RuntimeException('The POS sale total changed. Reload and retry after checking its payments.');
        }
        $transaction->payment_lines()->lockForUpdate()->get();
        \App\MpesaPayment::where('business_id', $transaction->business_id)
            ->where('consumed_by_transaction_id', $transaction->id)->lockForUpdate()->get();
    }

    protected function extendSyncedPaymentPlan(Transaction $transaction, BusinessCentralMapping $mapping): void
    {
        DB::transaction(function () use ($transaction, $mapping) {
            $this->settings = AdminSetting::whereKey($this->settings->id)->lockForUpdate()->firstOrFail();
            $locked = BusinessCentralMapping::whereKey($mapping->id)->lockForUpdate()->firstOrFail();
            $this->lockSalePayments($transaction);
            $plan = $locked->payment_plan;
            $newPayments = $this->posPaymentPayloads($transaction);
            $oldPayments = collect($plan['payments'])->keyBy('receiptNumber');
            if ($oldPayments->count() !== count($plan['payments']) || count($newPayments) <= $oldPayments->count()
                || count(array_unique(array_column($newPayments, 'receiptNumber'))) !== count($newPayments)) {
                throw new RuntimeException('POS payments changed after BC posting began. Reconcile this sale in Business Central before retrying.');
            }
            foreach ($newPayments as &$payment) {
                $old = $oldPayments->pull($payment['receiptNumber']);
                if ($old === null) {
                    continue;
                }
                $comparison = $payment;
                foreach (['paymentMethodCode', 'changePaymentMethodCode'] as $key) {
                    unset($comparison[$key], $old[$key]);
                }
                if ($comparison !== $old) {
                    throw new RuntimeException('POS payments changed after BC posting began. Reconcile this sale in Business Central before retrying.');
                }
                $original = collect($plan['payments'])->firstWhere('receiptNumber', $payment['receiptNumber']);
                $payment['paymentMethodCode'] = $original['paymentMethodCode'];
                if (isset($original['changePaymentMethodCode'])) {
                    $payment['changePaymentMethodCode'] = $original['changePaymentMethodCode'];
                }
            }
            unset($payment);
            if ($oldPayments->isNotEmpty()) {
                throw new RuntimeException('POS payments changed after BC posting began. Reconcile this sale in Business Central before retrying.');
            }
            $plan['payments'] = $newPayments;
            $plan['signature'] = $this->paymentPlanSignature($transaction);
            $locked->update(['payment_plan' => $plan]);
        });
        $mapping->refresh();
    }

    protected function posPaymentPayloads(Transaction $transaction, ?array $approvedMethods = null): array
    {
        if (! $this->settings->business_central_mpesa_auto_post_enabled || $transaction->is_direct_sale) {
            return [];
        }
        $lines = $transaction->payment_lines()->orderBy('id')->get();
        $receipts = \App\MpesaPayment::where('business_id', $transaction->business_id)
            ->where('consumed_by_transaction_id', $transaction->id)
            ->where('payment_type', 'sell')
            ->where('transaction_status', 'paid')
            ->orderBy('id')
            ->get();
        $payments = [];
        $manualReceipts = [];
        $change = 0;
        $mpesaTotal = 0;
        $advanceTotal = 0;
        $labels = (new \App\Utils\Util())->payment_types();
        foreach ($lines as $line) {
            $amount = (int) round((float) $line->amount * 100);
            if ($amount < 0) {
                throw new RuntimeException('Negative POS payments require manual BC reconciliation.');
            }
            if ($amount === 0) {
                continue;
            }
            if ($line->is_return) {
                if ($line->method !== 'cash') {
                    throw new RuntimeException('Automatic BC payment posting supports cash change only.');
                }
                $change += $amount;
                continue;
            }
            if ($line->method === 'advance') {
                $advanceTotal += $amount;
                continue;
            }
            if ($line->method === 'mpesa') {
                $mpesaTotal += $amount;
                continue;
            }
            if (! isset($labels[$line->method])) {
                throw new RuntimeException('Configure the '.$line->method.' Payment Method Code in BC Payment Settings.');
            }
            $method = $this->paymentMethodCode($transaction, $line->method, $approvedMethods);
            // Base-36 unsigned IDs fit BC Code[20] without truncation and remain stable on retry.
            $reference = 'POS-'.strtoupper(base_convert((string) $transaction->business_id, 10, 36))
                .'-'.strtoupper(base_convert((string) $line->id, 10, 36));
            if (strlen($reference) > 20) {
                throw new RuntimeException('The POS payment reference exceeds the BC document number length.');
            }
            $payments[] = [
                'receiptNumber' => $reference,
                'amount' => $amount / 100,
                'paymentMethodCode' => $method,
                'postingDate' => Carbon::parse($line->paid_on ?? $transaction->transaction_date)->format('Y-m-d'),
                'posMethod' => $line->method,
            ];
        }
        $confirmedTotal = 0;
        foreach ($receipts as $receipt) {
            $amount = (int) round((float) $receipt->amount * 100);
            $method = $this->paymentMethodCode($transaction, 'mpesa', $approvedMethods);
            if (empty($receipt->mpesa_receipt_number) || strlen($receipt->mpesa_receipt_number) > 20 || $amount <= 0) {
                throw new RuntimeException('Confirmed M-Pesa payment is missing its receipt number or valid amount.');
            }
            $confirmedTotal += $amount;
            if (! empty($receipt->c2b_receipt_id) && empty($receipt->checkout_request_id)) {
                $manualReceipts[$receipt->mpesa_receipt_number] = true;
            }
            $payments[] = [
                'receiptNumber' => $receipt->mpesa_receipt_number,
                'amount' => $amount / 100,
                'paymentMethodCode' => $method,
                'postingDate' => Carbon::parse($receipt->paid_at ?? $transaction->transaction_date)->format('Y-m-d'),
                'posMethod' => 'mpesa',
            ];
        }
        if ($mpesaTotal > 0 && $mpesaTotal !== $confirmedTotal) {
            throw new RuntimeException('POS M-Pesa payments do not match the confirmed receipts. Reconcile the payment allocation before BC posting.');
        }
        $total = array_sum(array_map(fn ($payment) => (int) round($payment['amount'] * 100), $payments));
        if ($change > $total) {
            throw new RuntimeException('Cash change exceeds the POS receipts available for BC posting.');
        }
        $unapplied = max(0, $total + $advanceTotal - $change - (int) round((float) $transaction->final_total * 100));
        $retainExcess = $this->retainsManualMpesaExcessFor((int) $transaction->business_id);
        if ($unapplied > 0 && ! $retainExcess) {
            throw new RuntimeException('POS payments exceed the invoice total after cash change. Reconcile before BC posting.');
        }
        $cashTotal = array_sum(array_map(fn ($payment) => $payment['posMethod'] === 'cash' ? (int) round($payment['amount'] * 100) : 0, $payments));
        if ($retainExcess && $change > $cashTotal) {
            throw new RuntimeException('Only M-Pesa with change posting enabled can fund non-cash change. Switch-off excess must stay in BC without a cash payout.');
        }
        if ($payments === []) {
            return [];
        }
        if (! $this->client()->hasSalesCodeunit()) {
            throw new RuntimeException('Configure the updated sales codeunit in BC Payment Settings before posting POS payments.');
        }
        $changeMethods = $this->settings->business_central_change_methods ?? [];
        $priority = fn ($method) => $method === 'cash' ? 0 : ($method === 'mpesa' ? 1 : 2);
        usort($payments, fn ($a, $b) => $priority($a['posMethod']) <=> $priority($b['posMethod']));
        foreach ($payments as &$payment) {
            $paymentChange = min($change, (int) round($payment['amount'] * 100));
            $change -= $paymentChange;
            if ($paymentChange > 0) {
                $mode = $payment['posMethod'];
                if ($mode === 'cash') {
                    $payment['amount'] = ((int) round($payment['amount'] * 100) - $paymentChange) / 100;
                    $payment['netCashChange'] = $paymentChange / 100;
                } elseif ($mode === 'mpesa' && ! empty($changeMethods['mpesa']['enabled'])) {
                    $changeMethod = $this->paymentMethodCode($transaction, 'cash', $approvedMethods, 'Cash');
                    $payment['changeAmount'] = $paymentChange / 100;
                    $payment['changePaymentMethodCode'] = $changeMethod;
                } else {
                    throw new RuntimeException('Only M-Pesa with change posting enabled can fund non-cash change. Use the exact amount for other non-cash payment modes.');
                }
            }
            if ($unapplied > 0 && $payment['posMethod'] === 'mpesa'
                && isset($manualReceipts[$payment['receiptNumber']])) {
                $allocated = min($unapplied, (int) round($payment['amount'] * 100));
                $payment['unappliedAmount'] = $allocated / 100;
                $unapplied -= $allocated;
            }
        }
        unset($payment);
        if ($unapplied > 0) {
            throw new RuntimeException('POS payments exceed the invoice total. Only confirmed manual M-Pesa receipts can retain excess in BC.');
        }

        return $payments;
    }

    public function validatePosChangeUntilCreditAvailable(Transaction $transaction, array $payments, bool $unformat): void
    {
        if (! $this->enabledFor((int) $transaction->business_id)
            || ! $this->settings->business_central_mpesa_auto_post_enabled
            || $transaction->type !== 'sell' || $transaction->is_direct_sale
            || $transaction->status !== 'final' || $transaction->is_suspend) {
            return;
        }

        $amounts = [];
        $total = 0;
        $cashTotal = 0;
        $returned = 0;
        foreach ($payments as $payment) {
            $amount = $unformat ? $this->productUtil->num_uf($payment['amount'] ?? 0) : (float) ($payment['amount'] ?? 0);
            $cents = (int) round($amount * 100);
            if (! empty($payment['is_return'])) {
                $returned += $cents;
                continue;
            }
            $mode = $payment['method'] ?? '';
            $amounts[] = ['mode' => $mode, 'cents' => $cents, 'payment' => $payment];
            $total += $cents;
            if ($mode === 'cash') {
                $cashTotal += $cents;
            }
        }
        $change = $total - (int) round((float) $transaction->final_total * 100);
        if ($change <= 0) {
            return;
        }

        $priority = fn ($mode) => $mode === 'cash' ? 0 : ($mode === 'mpesa' ? 1 : 2);
        usort($amounts, fn ($a, $b) => $priority($a['mode']) <=> $priority($b['mode']));
        $settings = $this->settings->business_central_change_methods ?? [];
        $retainExcess = $this->retainsManualMpesaExcessFor((int) $transaction->business_id);
        if ($retainExcess && $returned > $cashTotal) {
            throw ValidationException::withMessages([
                'payment' => 'Only M-Pesa with change posting enabled can fund non-cash change. Switch-off excess must stay in BC without a cash payout.',
            ]);
        }
        foreach ($amounts as $payment) {
            $allocated = min($change, max(0, $payment['cents']));
            $manualReceipt = $allocated > 0 && $retainExcess && $payment['mode'] === 'mpesa'
                && (! empty($payment['payment']['mpesa_payment_id']) || ! empty($payment['payment']['mpesa_receipt_number']))
                && \App\MpesaPayment::where('business_id', $transaction->business_id)
                    ->where(function ($query) use ($transaction) {
                        $query->where('pos_location_id', $transaction->location_id);
                        if (\Illuminate\Support\Facades\Schema::hasColumn('mpesa_payments', 'c2b_shared')) {
                            $query->orWhere(function ($query) {
                                $query->where('c2b_shared', true)->whereNull('pos_location_id');
                            });
                        }
                    })
                    ->whereNotNull('c2b_receipt_id')->where('payment_type', 'sell')->where('transaction_status', 'paid')
                    ->where(function ($query) {
                        $query->whereNull('checkout_request_id')->orWhere('checkout_request_id', '');
                    })->where(function ($query) use ($payment) {
                        $query->where('id', $payment['payment']['mpesa_payment_id'] ?? null)
                            ->orWhere('mpesa_receipt_number', $payment['payment']['mpesa_receipt_number'] ?? '');
                    })->exists();
            if ($allocated > 0 && $payment['mode'] !== 'cash'
                && ($payment['mode'] !== 'mpesa' || (empty($settings['mpesa']['enabled']) && ! $manualReceipt))) {
                throw ValidationException::withMessages([
                    'payment' => 'Only M-Pesa with change posting enabled can fund non-cash change. Use the exact amount for other non-cash payment modes.',
                ]);
            }
            if ($allocated > 0 && $payment['mode'] === 'mpesa' && ! $retainExcess) {
                try {
                    $this->paymentMethodCode($transaction, 'cash', null, 'Cash');
                } catch (RuntimeException $error) {
                    throw ValidationException::withMessages([
                        'payment' => $error->getMessage(),
                    ]);
                }
            }
            $change -= $allocated;
            if ($change <= 0) {
                break;
            }
        }
    }

    protected function hasPaymentChange(array $payments): bool
    {
        foreach ($payments as $payment) {
            if (! empty($payment['changeAmount']) || ! empty($payment['unappliedAmount']) || ! empty($payment['netCashChange'])) {
                return true;
            }
        }

        return false;
    }

    public function paymentPlanSignature(Transaction $transaction, bool $legacy = false): string
    {
        $lines = $transaction->payment_lines()->orderBy('id')
            ->get(['id', 'method', 'amount', 'is_return', 'paid_on'])->toArray();
        $receipts = \App\MpesaPayment::where('business_id', $transaction->business_id)
            ->where('consumed_by_transaction_id', $transaction->id)
            ->where('payment_type', 'sell')
            ->where('transaction_status', 'paid')
            ->orderBy('id')->get(['id', 'amount', 'mpesa_receipt_number', 'paid_at'])->toArray();

        $total = $legacy ? (string) $transaction->final_total : (float) $transaction->final_total;

        return hash('sha256', json_encode([$lines, $receipts, $total], JSON_THROW_ON_ERROR));
    }

    protected function applyPosPayments(array $payments, BusinessCentralMapping $mapping): void
    {
        foreach ($payments as $payment) {
            $method = $payment['posMethod'];
            unset($payment['posMethod'], $payment['netCashChange']);
            if ((float) $payment['amount'] === 0.0) {
                continue;
            }
            $payment['invoiceId'] = $mapping->bc_id;
            $result = $method === 'mpesa'
                ? $this->client()->applyConfirmedMpesaPayment($payment)
                : $this->client()->applyPosPayment($payment);
            if (($result['success'] ?? false) !== true) {
                throw new RuntimeException('Business Central did not confirm application of the '.$method.' payment.');
            }
        }
    }

    public function syncPendingSales(): int
    {
        $businessId = (int) $this->settings->business_central_business_id;
        $statuses = ['pending', 'failed'];
        if (BusinessCentralSaleSubmission::available() && $this->recoversHeldSales()) {
            $statuses[] = 'held';
        }
        $retryableIds = BusinessCentralMapping::where('business_id', $businessId)
            ->where('entity_type', 'sale')
            ->whereIn('status', $statuses)
            ->when(Schema::hasColumn('business_central_mappings', 'payment_review_required'),
                fn ($query) => $query->where('payment_review_required', false))
            ->pluck('local_id');

        $count = 0;
        Transaction::where('business_id', $businessId)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->where('is_suspend', 0)
            ->where(function ($query) {
                $query->whereNull('sub_type')->orWhere('sub_type', '!=', 'subscription_invoice');
            })
            ->whereIn('id', $retryableIds)
            ->orderBy('id')
            ->chunkById(50, function ($transactions) use (&$count) {
                foreach ($transactions as $transaction) {
                    try {
                        if ($this->syncSale($transaction)) {
                            $count++;
                        }
                    } catch (Throwable $e) {
                        Log::error('Business Central pending sale sync failed.', [
                            'transaction_id' => $transaction->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        return $count;
    }

    /**
     * OData datetime literal for delta synchronization: only records BC
     * modified after the last fully successful sync are fetched, with a
     * 30-minute overlap absorbing POS/BC clock differences. Null means a
     * full synchronization (first run or an explicitly requested one).
     */
    protected function deltaCutoffUtc(): ?string
    {
        if ($this->forceFullSync || empty($this->settings->business_central_last_sync_at)) {
            return null;
        }

        return Carbon::parse($this->settings->business_central_last_sync_at)
            ->subMinutes(30)
            ->utc()
            ->format('Y-m-d\TH:i:s\Z');
    }

    public function syncItems(): int
    {
        $businessId = (int) $this->settings->business_central_business_id;
        $cutoff = $this->deltaCutoffUtc();
        $vat = new BusinessCentralVatService($this->settings);
        $vatEnabled = $vat->enabledFor($businessId);
        if ($vatEnabled) {
            $vat->import($this->client(), $this->creatorId($businessId));
            // VAT Posting Setup changes do not update item modification timestamps.
            $cutoff = null;
        }
        if ($cutoff !== null) {
            // A newly added branch mapping needs every product attached to
            // the new location, which only a full pass performs. Mapping
            // updated_at is bumped by routine inventory runs, so only the
            // creation time signals a configuration change.
            $mappingsCreatedAt = BusinessCentralLocationMapping::where('business_id', $businessId)->max('created_at');
            if ($mappingsCreatedAt && Carbon::parse($mappingsCreatedAt)->utc()->format('Y-m-d\TH:i:s\Z') > $cutoff) {
                $cutoff = null;
            }
        }

        $itemsQuery = [
            '$select' => 'id,number,displayName,baseUnitOfMeasureCode,unitPrice,unitCost,blocked,lastModifiedDateTime',
        ];
        if ($cutoff !== null) {
            $itemsQuery['$filter'] = 'lastModifiedDateTime gt '.$cutoff;
        }
        $items = $this->client()->getCollection('items', $itemsQuery);
        $barcodes = $this->syncsItemBarcodesFor($businessId) ? $this->itemBarcodesByNumber() : null;
        if (empty($items) && $barcodes === null) {
            return 0;
        }

        $itemUnits = collect(empty($items) ? [] : $this->client()->itemUnits())->groupBy(function ($row) {
            return trim((string) ($row['itemNumber'] ?? ''));
        });
        $locationIds = BusinessCentralLocationMapping::where('business_id', $businessId)
            ->where('enabled', true)
            ->pluck('pos_location_id')
            ->all();
        $creatorId = $this->creatorId($businessId);
        $count = 0;
        $totalItems = count($items);
        $processed = 0;

        DB::transaction(function () use ($items, $itemUnits, $barcodes, $businessId, $locationIds, $creatorId, $totalItems, $vat, $vatEnabled, &$processed, &$count) {
            foreach ($items as $item) {
                $processed++;
                $this->reportStepFraction($processed, $totalItems);
                $number = trim((string) ($item['number'] ?? ''));
                if ($number === '') {
                    continue;
                }
                $tax = $vatEnabled ? $vat->taxFor($number) : null;
                $price = (float) ($item['unitPrice'] ?? 0);
                $priceIncTax = $price * (1 + ($tax['rate'] ?? 0) / 100);
                if ($vatEnabled) {
                    $priceIncTax = $vat->rounding()->lines([[
                        'quantity' => 1, 'unitPrice' => $price, 'discountType' => 'fixed', 'discount' => 0,
                        'rate' => $tax['rate'], 'group' => $tax['group'],
                    ]])[0]['gross'];
                }

                $unitCode = trim((string) ($item['baseUnitOfMeasureCode'] ?? 'PCS')) ?: 'PCS';
                $unit = Unit::firstOrCreate(
                    ['business_id' => $businessId, 'short_name' => $unitCode],
                    ['actual_name' => $unitCode, 'allow_decimal' => true, 'created_by' => $creatorId]
                );
                $product = Product::where('business_id', $businessId)->where('sku', $number)->first();
                if (! $product) {
                    $product = Product::create([
                        'name' => $item['displayName'] ?: $number,
                        'business_id' => $businessId,
                        'type' => 'single',
                        'unit_id' => $unit->id,
                        'tax_type' => 'exclusive',
                        'tax' => $tax['taxId'] ?? null,
                        'enable_stock' => true,
                        'sku' => $number,
                        'barcode_type' => 'C128',
                        'created_by' => $creatorId,
                        'is_inactive' => $this->isBlocked($item['blocked'] ?? false),
                    ]);
                    $this->productUtil->createSingleProductVariation(
                        $product,
                        $number,
                        $item['unitCost'] ?? 0,
                        $item['unitCost'] ?? 0,
                        0,
                        $price,
                        $priceIncTax
                    );
                } else {
                    if ($product->type !== 'single') {
                        Log::warning('Skipped BC item update because its POS SKU belongs to a variable product.', [
                            'product_id' => $product->id,
                            'sku' => $number,
                        ]);
                        continue;
                    }
                    $attributes = [
                        'name' => $item['displayName'] ?: $number,
                        'unit_id' => $unit->id,
                        'is_inactive' => $this->isBlocked($item['blocked'] ?? false),
                        'enable_stock' => true,
                    ];
                    if ($vatEnabled) {
                        $attributes['tax'] = $tax['taxId'];
                        $attributes['tax_type'] = 'exclusive';
                    }
                    $product->update($attributes);
                    $product->variations()->update([
                        'sub_sku' => $number,
                        'default_purchase_price' => (float) ($item['unitCost'] ?? 0),
                        'dpp_inc_tax' => (float) ($item['unitCost'] ?? 0),
                        'default_sell_price' => $price,
                        'sell_price_inc_tax' => $priceIncTax,
                    ]);
                }
                $this->syncProductUnits(
                    $product,
                    $unit,
                    $itemUnits->get($number, collect()),
                    $businessId,
                    $creatorId
                );
                $product->product_locations()->syncWithoutDetaching($locationIds);
                $this->markSynced('product', $product->id, $item['id'] ?? null, $number);
                $count++;
            }
            if ($barcodes !== null) {
                $mappings = BusinessCentralMapping::where('business_central_mappings.business_id', $businessId)
                    ->where('business_central_mappings.entity_type', 'product')
                    ->whereNotNull('business_central_mappings.bc_number')
                    ->join('products', 'products.id', '=', 'business_central_mappings.local_id')
                    ->where('products.business_id', $businessId)
                    ->whereNull('products.deleted_at')
                    ->get(['business_central_mappings.local_id', 'business_central_mappings.bc_number', 'products.bc_barcode']);
                foreach ($mappings as $mapping) {
                    if (array_key_exists($mapping->bc_number, $barcodes)
                        && $mapping->bc_barcode !== $barcodes[$mapping->bc_number]) {
                        Product::where('business_id', $businessId)->whereKey($mapping->local_id)
                            ->update(['bc_barcode' => $barcodes[$mapping->bc_number]]);
                    }
                }
            }
        });

        return $count;
    }

    protected function itemBarcodesByNumber(): array
    {
        $barcodes = [];
        $seen = [];
        foreach ($this->client()->itemBarcodes() as $row) {
            if (! isset($row['number']) || ! is_string($row['number'])
                || ! array_key_exists('barCodeNo', $row) || ! is_string($row['barCodeNo'])) {
                throw new RuntimeException('Business Central returned an invalid item barcode record.');
            }
            $number = trim($row['number']);
            $barcode = trim($row['barCodeNo']);
            if ($number === '' || mb_strlen($barcode) > 100 || array_key_exists($number, $barcodes)) {
                throw new RuntimeException('Business Central returned an invalid or duplicate item number or barcode.');
            }
            if ($barcode !== '') {
                $key = mb_strtoupper($barcode);
                if (isset($seen[$key])) {
                    throw new RuntimeException('Duplicate Business Central barcode '.$barcode.' on items '.$seen[$key].' and '.$number.'.');
                }
                $seen[$key] = $number;
            }
            $barcodes[$number] = $barcode === '' ? null : $barcode;
        }

        return $barcodes;
    }

    protected function syncProductUnits(
        Product $product,
        Unit $baseUnit,
        $itemUnits,
        int $businessId,
        int $creatorId
    ): void {
        $syncedUnitIds = [];
        foreach ($itemUnits as $itemUnit) {
            $code = trim((string) ($itemUnit['code'] ?? ''));
            $multiplier = (float) ($itemUnit['qtyPerUnitOfMeasure'] ?? 0);
            if ($code === '' || $multiplier <= 0) {
                continue;
            }

            $unit = Unit::firstOrCreate(
                ['business_id' => $businessId, 'short_name' => $code],
                ['actual_name' => $code, 'allow_decimal' => true, 'created_by' => $creatorId]
            );
            ProductUnitConversion::updateOrCreate(
                [
                    'business_id' => $businessId,
                    'product_id' => $product->id,
                    'unit_id' => $unit->id,
                ],
                [
                    'qty_per_base' => $multiplier,
                    'is_purchase_default' => $unit->id === $baseUnit->id,
                    'is_sale_default' => $unit->id === $baseUnit->id,
                ]
            );
            $syncedUnitIds[] = $unit->id;
        }

        if (! in_array($baseUnit->id, $syncedUnitIds, true)) {
            ProductUnitConversion::updateOrCreate(
                [
                    'business_id' => $businessId,
                    'product_id' => $product->id,
                    'unit_id' => $baseUnit->id,
                ],
                [
                    'qty_per_base' => 1,
                    'is_purchase_default' => true,
                    'is_sale_default' => true,
                ]
            );
            $syncedUnitIds[] = $baseUnit->id;
        }

        ProductUnitConversion::where('business_id', $businessId)
            ->where('product_id', $product->id)
            ->whereNotIn('unit_id', $syncedUnitIds)
            ->delete();
        $product->update(['sub_unit_ids' => array_values($syncedUnitIds)]);
    }

    public function syncCustomers(): int
    {
        $customersQuery = [
            '$select' => 'id,number,displayName,addressLine1,addressLine2,city,state,country,postalCode,phoneNumber,email,taxRegistrationNumber,creditLimit,paymentTermsId,balanceDue,blocked',
        ];
        $cutoff = $this->deltaCutoffUtc();
        if ($cutoff !== null) {
            $customersQuery['$filter'] = 'lastModifiedDateTime gt '.$cutoff;
        }
        $customers = $this->client()->getCollection('customers', $customersQuery);
        if (empty($customers)) {
            return 0;
        }

        //Customer BC Location Codes come from the BreMac POS extension page;
        //when it is not deployed, existing POS values are kept untouched.
        $locationsByNumber = null;
        try {
            $locationsByNumber = [];
            foreach ($this->client()->customerLocations() as $row) {
                $rowNumber = trim((string) ($row['number'] ?? ''));
                if ($rowNumber !== '') {
                    $locationsByNumber[$rowNumber] = trim((string) ($row['locationCode'] ?? ''));
                }
            }
        } catch (Throwable $e) {
            $locationsByNumber = null;
            Log::warning('Business Central customer locations are unavailable; keeping existing POS values.', [
                'error' => $e->getMessage(),
            ]);
        }

        $paymentTerms = $this->paymentTermsById();
        $businessId = (int) $this->settings->business_central_business_id;
        $creatorId = $this->creatorId($businessId);
        $count = 0;

        foreach ($customers as $customer) {
            $number = trim((string) ($customer['number'] ?? ''));
            if ($number === '') {
                continue;
            }

            $mapping = BusinessCentralMapping::where('business_id', $businessId)
                ->where('entity_type', 'customer')
                ->where(function ($query) use ($customer, $number) {
                    $query->where('bc_number', $number);
                    if (! empty($customer['id'])) {
                        $query->orWhere('bc_id', $customer['id']);
                    }
                })
                ->first();
            $contact = $mapping
                ? Contact::withTrashed()->where('is_default', 0)->find($mapping->local_id)
                : null;
            if (! $contact) {
                $contact = Contact::withTrashed()
                    ->where('business_id', $businessId)
                    ->where('custom_field1', $number)
                    ->where('is_default', 0)
                    ->first();
            }
            $contact = $contact ?: new Contact([
                'business_id' => $businessId,
                'custom_field1' => $number,
            ]);
            $contact->fill([
                'type' => $contact->type === 'supplier' ? 'both' : ($contact->type ?: 'customer'),
                'name' => $customer['displayName'] ?: $number,
                'contact_id' => $number,
                'custom_field1' => $number,
                'tax_number' => $customer['taxRegistrationNumber'] ?? null,
                'address_line_1' => $customer['addressLine1'] ?? null,
                'address_line_2' => $customer['addressLine2'] ?? null,
                'city' => $customer['city'] ?? null,
                'state' => $customer['state'] ?? null,
                'country' => $customer['country'] ?? null,
                'zip_code' => $customer['postalCode'] ?? null,
                'mobile' => $customer['phoneNumber'] ?: '-',
                'email' => $customer['email'] ?? null,
                'credit_limit' => isset($customer['creditLimit']) && is_numeric($customer['creditLimit'])
                    ? (float) $customer['creditLimit']
                    : $contact->credit_limit,
                'bc_balance_due' => isset($customer['balanceDue']) && is_numeric($customer['balanceDue'])
                    ? (float) $customer['balanceDue']
                    : null,
                'contact_status' => $this->isBlocked($customer['blocked'] ?? false) ? 'inactive' : 'active',
                'created_by' => $contact->created_by ?: $creatorId,
            ]);
            $payTerm = $paymentTerms[(string) ($customer['paymentTermsId'] ?? '')] ?? null;
            if ($payTerm !== null) {
                $contact->pay_term_number = $payTerm['number'];
                $contact->pay_term_type = $payTerm['type'];
            }
            if (is_array($locationsByNumber)) {
                $contact->bc_location_code = ($locationsByNumber[$number] ?? '') ?: null;
            }
            $contact->deleted_at = null;
            $contact->save();
            if ($mapping && (int) $mapping->local_id !== (int) $contact->id) {
                $mapping->update([
                    'local_id' => $contact->id,
                    'bc_id' => $customer['id'] ?? null,
                    'bc_number' => $number,
                    'status' => 'synced',
                    'last_error' => null,
                    'last_synced_at' => now(),
                ]);
            } else {
                $this->markSynced('customer', $contact->id, $customer['id'] ?? null, $number);
            }
            $count++;
        }

        return $count;
    }

    public function ensureDefaultWalkInCustomer(int $businessId): Contact
    {
        return DB::transaction(function () use ($businessId) {
            $walkInCustomer = Contact::withTrashed()
                ->where('business_id', $businessId)
                ->where('contact_id', self::WALK_IN_CUSTOMER_ID)
                ->whereNotExists(function ($query) use ($businessId) {
                    $query->select(DB::raw(1))
                        ->from('business_central_mappings')
                        ->whereColumn('business_central_mappings.local_id', 'contacts.id')
                        ->where('business_central_mappings.business_id', $businessId)
                        ->where('business_central_mappings.entity_type', 'customer');
                })
                ->first();

            $walkInCustomer = $walkInCustomer ?: new Contact([
                'business_id' => $businessId,
                'contact_id' => self::WALK_IN_CUSTOMER_ID,
            ]);
            $walkInCustomer->fill([
                'type' => 'customer',
                'name' => 'Walk-In Customer',
                'mobile' => '-',
                'contact_status' => 'active',
                'is_default' => 1,
                'credit_limit' => 0,
                'created_by' => $walkInCustomer->created_by ?: $this->creatorId($businessId),
            ]);
            $walkInCustomer->custom_field1 = null;
            $walkInCustomer->bc_balance_due = null;
            $walkInCustomer->deleted_at = null;
            $walkInCustomer->save();

            Contact::where('business_id', $businessId)
                ->whereKeyNot($walkInCustomer->id)
                ->where('is_default', 1)
                ->update(['is_default' => 0]);

            return $walkInCustomer;
        });
    }

    public function syncVendors(): int
    {
        $vendorsQuery = [
            '$select' => 'id,number,displayName,addressLine1,addressLine2,city,state,country,postalCode,phoneNumber,email,taxRegistrationNumber,balance,blocked',
        ];
        $cutoff = $this->deltaCutoffUtc();
        if ($cutoff !== null) {
            $vendorsQuery['$filter'] = 'lastModifiedDateTime gt '.$cutoff;
        }
        $vendors = $this->client()->getCollection('vendors', $vendorsQuery);
        $businessId = (int) $this->settings->business_central_business_id;
        $creatorId = $this->creatorId($businessId);
        $count = 0;

        foreach ($vendors as $vendor) {
            $number = trim((string) ($vendor['number'] ?? ''));
            if ($number === '') {
                continue;
            }

            $mapping = BusinessCentralMapping::where('business_id', $businessId)
                ->where('entity_type', 'vendor')
                ->where(function ($query) use ($vendor, $number) {
                    $query->where('bc_number', $number);
                    if (! empty($vendor['id'])) {
                        $query->orWhere('bc_id', $vendor['id']);
                    }
                })
                ->first();
            $contact = $mapping ? Contact::withTrashed()->find($mapping->local_id) : null;
            if (! $contact) {
                $contact = Contact::withTrashed()
                    ->where('business_id', $businessId)
                    ->where('type', 'supplier')
                    ->where('contact_id', $number)
                    ->first();
            }
            $contact = $contact ?: new Contact(['business_id' => $businessId]);
            $contact->fill([
                'type' => $contact->type === 'customer' ? 'both' : ($contact->type ?: 'supplier'),
                'supplier_business_name' => $vendor['displayName'] ?: $number,
                'name' => $vendor['displayName'] ?: $number,
                'contact_id' => $number,
                'tax_number' => $vendor['taxRegistrationNumber'] ?? null,
                'address_line_1' => $vendor['addressLine1'] ?? null,
                'address_line_2' => $vendor['addressLine2'] ?? null,
                'city' => $vendor['city'] ?? null,
                'state' => $vendor['state'] ?? null,
                'country' => $vendor['country'] ?? null,
                'zip_code' => $vendor['postalCode'] ?? null,
                'mobile' => $vendor['phoneNumber'] ?: '-',
                'email' => $vendor['email'] ?? null,
                'bc_purchase_balance_due' => isset($vendor['balance']) && is_numeric($vendor['balance'])
                    ? (float) $vendor['balance']
                    : null,
                'contact_status' => $this->isBlocked($vendor['blocked'] ?? false) ? 'inactive' : 'active',
                'created_by' => $contact->created_by ?: $creatorId,
            ]);
            $contact->deleted_at = null;
            $contact->save();
            $this->markSynced('vendor', $contact->id, $vendor['id'] ?? null, $number);
            $count++;
        }

        return $count;
    }

    public function syncPurchaseInvoices(): int
    {
        $businessId = (int) $this->settings->business_central_business_id;
        $locationMappings = BusinessCentralLocationMapping::where('business_id', $businessId)
            ->where('enabled', true)
            ->get();
        $defaultLocationId = (int) optional($locationMappings->first())->pos_location_id;
        if (! $defaultLocationId) {
            return 0;
        }

        $invoicesQuery = [
            '$select' => 'id,number,vendorId,vendorNumber,invoiceDate,postingDate,status,totalAmountExcludingTax,totalAmountIncludingTax,totalTaxAmount',
        ];
        $cutoff = $this->deltaCutoffUtc();
        if ($cutoff !== null) {
            // Status transitions (e.g. Open to Paid) bump lastModifiedDateTime,
            // so payment re-synchronization still happens on delta runs.
            $invoicesQuery['$filter'] = 'lastModifiedDateTime gt '.$cutoff;
        }
        $invoices = $this->client()->getCollection('purchaseInvoices', $invoicesQuery);
        $creatorId = $this->creatorId($businessId);
        $count = 0;

        foreach ($invoices as $invoice) {
            $status = strtolower(trim((string) ($invoice['status'] ?? '')));
            $number = trim((string) ($invoice['number'] ?? ''));
            $bcId = trim((string) ($invoice['id'] ?? ''));
            if ($number === '' || $bcId === '' || ! in_array($status, ['open', 'paid'], true)) {
                continue;
            }

            $mapping = BusinessCentralMapping::where('business_id', $businessId)
                ->where('entity_type', 'purchase_invoice')
                ->where(function ($query) use ($bcId, $number) {
                    $query->where('bc_id', $bcId)->orWhere('bc_number', $number);
                })
                ->first();
            if ($mapping) {
                $transaction = Transaction::find($mapping->local_id);
                if ($transaction && $status === 'paid' && $transaction->payment_status !== 'paid') {
                    $this->markPurchaseInvoicePaid($transaction, $creatorId);
                    $count++;
                }
                continue;
            }

            $supplier = $this->resolveSupplier($businessId, trim((string) ($invoice['vendorNumber'] ?? '')), trim((string) ($invoice['vendorId'] ?? '')));
            if (! $supplier) {
                Log::warning('Skipped BC purchase invoice because its vendor is not synchronized with POS.', [
                    'bc_invoice_number' => $number,
                ]);
                continue;
            }

            $lines = $this->client()->getCollection(
                'purchaseInvoices('.rawurlencode($bcId).')/purchaseInvoiceLines',
                ['$select' => 'lineType,lineObjectNumber,quantity,unitOfMeasureCode,amountExcludingTax,amountIncludingTax,locationId']
            );

            $locationId = $defaultLocationId;
            foreach ($lines as $line) {
                $lineLocationId = trim((string) ($line['locationId'] ?? ''), '{} ');
                if ($lineLocationId !== '') {
                    $matched = $locationMappings->first(
                        fn ($m) => strcasecmp(trim((string) $m->bc_location_id, '{} '), $lineLocationId) === 0
                    );
                    if ($matched) {
                        $locationId = (int) $matched->pos_location_id;
                        break;
                    }
                }
            }

            $purchaseLineRows = [];
            foreach ($lines as $line) {
                if (strtolower((string) ($line['lineType'] ?? '')) !== 'item') {
                    continue;
                }
                $itemNumber = trim((string) ($line['lineObjectNumber'] ?? ''));
                $quantity = (float) ($line['quantity'] ?? 0);
                if ($itemNumber === '' || $quantity == 0.0) {
                    continue;
                }
                $product = Product::where('business_id', $businessId)
                    ->where('sku', $itemNumber)
                    ->with('variations')
                    ->first();
                $variation = $product?->variations?->first();
                if (! $variation) {
                    Log::warning('Skipped BC purchase invoice line because its item is not synchronized with POS.', [
                        'bc_invoice_number' => $number,
                        'bc_item_number' => $itemNumber,
                    ]);
                    continue;
                }

                $factor = $this->unitFactor($businessId, $product, trim((string) ($line['unitOfMeasureCode'] ?? '')));
                $baseQuantity = $quantity * $factor;
                $priceExc = (float) ($line['amountExcludingTax'] ?? 0) / $baseQuantity;
                $priceInc = (float) ($line['amountIncludingTax'] ?? 0) / $baseQuantity;
                $purchaseLineRows[] = [
                    'product_id' => $product->id,
                    'variation_id' => $variation->id,
                    'location_id' => $locationId,
                    'quantity' => $baseQuantity,
                    'quantity_remaining' => $baseQuantity,
                    'pp_without_discount' => $priceExc,
                    'purchase_price' => $priceExc,
                    'purchase_price_inc_tax' => $priceInc,
                    'item_tax' => max($priceInc - $priceExc, 0),
                ];
            }

            DB::transaction(function () use (
                $invoice,
                $status,
                $number,
                $bcId,
                $businessId,
                $locationId,
                $supplier,
                $purchaseLineRows,
                $creatorId,
                &$count
            ) {
                $transaction = Transaction::create([
                    'business_id' => $businessId,
                    'location_id' => $locationId,
                    'type' => 'purchase',
                    'status' => 'received',
                    'payment_status' => 'due',
                    'contact_id' => $supplier->id,
                    'ref_no' => $number,
                    'transaction_date' => $invoice['postingDate'] ?: ($invoice['invoiceDate'] ?: now()),
                    'total_before_tax' => (float) ($invoice['totalAmountExcludingTax'] ?? 0),
                    'tax_amount' => (float) ($invoice['totalTaxAmount'] ?? 0),
                    'final_total' => (float) ($invoice['totalAmountIncludingTax'] ?? 0),
                    'exchange_rate' => 1,
                    'additional_notes' => 'Imported from Business Central',
                    'created_by' => $creatorId,
                ]);
                foreach ($purchaseLineRows as $row) {
                    $transaction->purchase_lines()->create($row);
                }
                if ($status === 'paid') {
                    $this->markPurchaseInvoicePaid($transaction, $creatorId);
                }
                $this->markSynced('purchase_invoice', $transaction->id, $bcId, $number);
                $count++;
            });
        }

        return $count;
    }

    protected function resolveSupplier(int $businessId, string $vendorNumber, string $vendorId): ?Contact
    {
        $mapping = BusinessCentralMapping::where('business_id', $businessId)
            ->where('entity_type', 'vendor')
            ->where(function ($query) use ($vendorNumber, $vendorId) {
                $query->where('bc_number', $vendorNumber);
                if ($vendorId !== '') {
                    $query->orWhere('bc_id', $vendorId);
                }
            })
            ->first();
        $supplier = $mapping ? Contact::find($mapping->local_id) : null;
        if (! $supplier && $vendorNumber !== '') {
            $supplier = Contact::where('business_id', $businessId)
                ->whereIn('type', ['supplier', 'both'])
                ->where('contact_id', $vendorNumber)
                ->first();
        }

        return $supplier;
    }

    protected function unitFactor(int $businessId, Product $product, string $unitCode): float
    {
        if ($unitCode === '') {
            return 1.0;
        }
        $unit = Unit::where('business_id', $businessId)
            ->whereRaw('LOWER(short_name) = ?', [strtolower($unitCode)])
            ->first();
        if (! $unit || (int) $unit->id === (int) $product->unit_id) {
            return 1.0;
        }
        $factor = ProductUnitConversion::where('business_id', $businessId)
            ->where('product_id', $product->id)
            ->where('unit_id', $unit->id)
            ->value('qty_per_base');

        return $factor > 0 ? (float) $factor : 1.0;
    }

    protected function markPurchaseInvoicePaid(Transaction $transaction, int $creatorId): void
    {
        $paid = (float) TransactionPayment::where('transaction_id', $transaction->id)->sum('amount');
        $remaining = (float) $transaction->final_total - $paid;
        if ($remaining > 0.0001) {
            TransactionPayment::create([
                'transaction_id' => $transaction->id,
                'business_id' => $transaction->business_id,
                'amount' => $remaining,
                'method' => 'bank_transfer',
                'note' => 'Paid in Business Central',
                'paid_on' => now(),
                'created_by' => $creatorId,
                'payment_for' => $transaction->contact_id,
            ]);
        }
        $transaction->update(['payment_status' => 'paid']);
    }

    public function syncSalespeople(): int
    {
        $rows = $this->client()->salespeople();
        $businessId = (int) $this->settings->business_central_business_id;
        $seenIds = [];
        $count = 0;

        foreach ($rows as $row) {
            $code = trim((string) ($row['code'] ?? $row['Code'] ?? ''));
            $bcId = trim((string) ($row['id'] ?? $row['SystemId'] ?? $code));
            if ($bcId === '' || $code === '') {
                continue;
            }

            $salesperson = BusinessCentralSalesperson::where('business_id', $businessId)
                ->where(function ($query) use ($bcId, $code) {
                    $query->where('bc_id', $bcId)->orWhere('code', $code);
                })
                ->first() ?: new BusinessCentralSalesperson(['business_id' => $businessId]);
            $salesperson->fill([
                'bc_id' => $bcId,
                'code' => $code,
                'display_name' => $row['displayName'] ?? $row['Name'] ?? $code,
                'email' => $row['email'] ?? $row['E_Mail'] ?? null,
                'phone_number' => $row['phoneNo'] ?? $row['Phone_No'] ?? null,
                'blocked' => $this->isBlocked($row['blocked'] ?? $row['Privacy_Blocked'] ?? false),
                'available_in_bc' => true,
                'last_synced_at' => now(),
            ]);
            $salesperson->save();
            $seenIds[] = $salesperson->id;
            $count++;
        }

        BusinessCentralSalesperson::where('business_id', $businessId)
            ->when(! empty($seenIds), fn ($query) => $query->whereNotIn('id', $seenIds))
            ->update(['available_in_bc' => false]);

        return $count;
    }

    public function syncInventory(): int
    {
        $businessId = (int) $this->settings->business_central_business_id;
        $count = 0;
        $locationMappings = BusinessCentralLocationMapping::where('business_id', $businessId)
            ->where('enabled', true)
            ->get();

        $creatorId = $this->creatorId($businessId);

        foreach ($locationMappings as $locationMapping) {
            try {
                $this->resolveBcLocationId($locationMapping);
                $rows = $this->client()->inventory($locationMapping->bc_location_code);
                $inventoryByItem = [];
                foreach ($rows as $row) {
                    $number = $row['itemNumber'] ?? $row['number'] ?? null;
                    if (empty($number)) {
                        continue;
                    }
                    $inventoryByItem[$number] = ($inventoryByItem[$number] ?? 0)
                        + (float) ($row['remainingQuantity'] ?? $row['inventory'] ?? 0);
                }

                $locationCount = DB::transaction(function () use ($inventoryByItem, $businessId, $creatorId, $locationMapping) {
                    $locationCount = 0;
                    $reserved = DB::table('transaction_sell_lines as lines')
                        ->join('transactions as sales', 'sales.id', '=', 'lines.transaction_id')
                        ->where('sales.business_id', $businessId)
                        ->where('sales.location_id', $locationMapping->pos_location_id)
                        ->where('sales.type', 'sell')->where('sales.status', 'final')->where('sales.is_suspend', 1)
                        ->where(function ($query) {
                            $query->whereNull('lines.parent_sell_line_id')->orWhere('lines.children_type', 'combo');
                        })
                        ->whereNotExists(function ($query) {
                            $query->selectRaw('1')->from('business_central_mappings as mappings')
                                ->whereColumn('mappings.business_id', 'sales.business_id')
                                ->whereColumn('mappings.local_id', 'sales.id')
                                ->where('mappings.entity_type', 'sale')->where('mappings.status', 'synced');
                        })
                        ->groupBy('lines.variation_id')
                        ->selectRaw('lines.variation_id, SUM(lines.quantity + COALESCE(lines.bonus_quantity, 0)) as reserved')
                        ->pluck('reserved', 'lines.variation_id');
                    $mappedProductIds = BusinessCentralMapping::where('business_id', $businessId)
                        ->where('entity_type', 'product')
                        ->where('status', 'synced')
                        ->pluck('local_id');
                    $products = Product::where('business_id', $businessId)
                        ->whereIn('id', $mappedProductIds)
                        ->with('variations')
                        ->get();

                    foreach ($products as $product) {
                        $variation = $product->variations->first();
                        if (! $variation) {
                            continue;
                        }
                        $hasInventoryRow = array_key_exists($product->sku, $inventoryByItem);
                        $inventory = (float) ($inventoryByItem[$product->sku] ?? 0)
                            - (float) ($reserved[$variation->id] ?? 0);

                        VariationLocationDetails::updateOrCreate(
                            [
                                'product_id' => $product->id,
                                'variation_id' => $variation->id,
                                'product_variation_id' => $variation->product_variation_id,
                                'location_id' => $locationMapping->pos_location_id,
                            ],
                            ['qty_available' => $inventory]
                        );
                        $this->ensureInventoryPurchaseLayer(
                            $product,
                            $variation,
                            (int) $locationMapping->pos_location_id,
                            $inventory,
                            $creatorId
                        );
                        if ($hasInventoryRow) {
                            $locationCount++;
                        }
                    }

                    return $locationCount;
                }, 3);
                $count += $locationCount;
                $locationMapping->update([
                    'last_inventory_sync_at' => now(),
                    'last_error' => null,
                ]);
            } catch (Throwable $e) {
                $locationMapping->update(['last_error' => mb_substr($e->getMessage(), 0, 65535)]);
                Log::error('Business Central location inventory sync failed.', [
                    'pos_location_id' => $locationMapping->pos_location_id,
                    'bc_location_code' => $locationMapping->bc_location_code,
                    'error' => $e->getMessage(),
                ]);
                if ($locationMappings->count() === 1) {
                    throw $e;
                }
            }
        }

        return $count;
    }

    protected function ensureInventoryPurchaseLayer(
        Product $product,
        $variation,
        int $locationId,
        float $inventory,
        int $creatorId
    ): void {
        $bridgeTransaction = Transaction::where('business_id', $product->business_id)
            ->where('location_id', $locationId)
            ->where('type', 'opening_stock')
            ->where('opening_stock_product_id', $product->id)
            ->where('additional_notes', self::INVENTORY_BRIDGE_NOTE)
            ->with(['purchase_lines' => fn ($query) => $query->where('variation_id', $variation->id)])
            ->first();

        $otherRemaining = Transaction::join('purchase_lines as PL', 'transactions.id', '=', 'PL.transaction_id')
            ->where('transactions.business_id', $product->business_id)
            ->where('transactions.location_id', $locationId)
            ->where('transactions.status', 'received')
            ->whereIn('transactions.type', [
                'purchase',
                'purchase_transfer',
                'opening_stock',
                'production_purchase',
                'stocktake_adjustment',
            ])
            ->where('PL.product_id', $product->id)
            ->where('PL.variation_id', $variation->id)
            ->when($bridgeTransaction, fn ($query) => $query->where('transactions.id', '!=', $bridgeTransaction->id))
            ->get([
                'PL.quantity',
                'PL.quantity_sold',
                'PL.quantity_adjusted',
                'PL.quantity_returned',
                'PL.mfg_quantity_used',
            ])
            ->sum(fn ($line) => max(
                (float) $line->quantity
                - (float) $line->quantity_sold
                - (float) $line->quantity_adjusted
                - (float) $line->quantity_returned
                - (float) $line->mfg_quantity_used,
                0
            ));

        $bridgeRemaining = max($inventory - $otherRemaining, 0);
        $purchaseLine = $bridgeTransaction?->purchase_lines->first();
        if (! $purchaseLine && $bridgeRemaining <= 0) {
            return;
        }

        $purchasePrice = (float) ($variation->default_purchase_price ?? 0);
        $purchasePriceIncTax = (float) ($variation->dpp_inc_tax ?: $purchasePrice);

        if (! $bridgeTransaction) {
            $bridgeTransaction = Transaction::create([
                'type' => 'opening_stock',
                'opening_stock_product_id' => $product->id,
                'status' => 'received',
                'business_id' => $product->business_id,
                'transaction_date' => now(),
                'additional_notes' => self::INVENTORY_BRIDGE_NOTE,
                'location_id' => $locationId,
                'payment_status' => 'paid',
                'created_by' => $creatorId,
            ]);
        }

        $quantityUsed = $purchaseLine?->quantity_used ?? 0;
        $quantity = $quantityUsed + $bridgeRemaining;
        $lineValues = [
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'location_id' => $locationId,
            'quantity' => $quantity,
            'quantity_remaining' => $bridgeRemaining,
            'pp_without_discount' => $purchasePrice,
            'purchase_price' => $purchasePrice,
            'purchase_price_inc_tax' => $purchasePriceIncTax,
            'item_tax' => max($purchasePriceIncTax - $purchasePrice, 0),
        ];

        if ($purchaseLine) {
            $purchaseLine->update($lineValues);
        } else {
            $purchaseLine = $bridgeTransaction->purchase_lines()->create($lineValues);
        }

        $total = $purchasePriceIncTax * $quantity;
        $bridgeTransaction->update([
            'total_before_tax' => $total,
            'final_total' => $total,
        ]);
    }

    protected function resolveBcLocationId(BusinessCentralLocationMapping $mapping): string
    {
        if (! empty($mapping->bc_location_id)) {
            return $mapping->bc_location_id;
        }

        $code = str_replace("'", "''", $mapping->bc_location_code);
        $locations = $this->client()->getCollection('locations', [
            '$filter' => "code eq '".$code."'",
            '$select' => 'id,code,displayName',
            '$top' => 1,
        ]);
        if (empty($locations[0]['id'])) {
            throw new RuntimeException('Business Central location '.$mapping->bc_location_code.' was not found.');
        }

        $mapping->update([
            'bc_location_id' => $locations[0]['id'],
            'last_error' => null,
        ]);

        return $locations[0]['id'];
    }

    protected function client(): BusinessCentralClient
    {
        return new BusinessCentralClient($this->settings);
    }

    protected function saleLinePayload(TransactionSellLine $line, int $businessId): array
    {
        $itemNumber = trim((string) ($line->variations->sub_sku ?? $line->product->sku ?? ''));
        if ($itemNumber === '') {
            throw new RuntimeException('A sale line has no Business Central item number.');
        }

        $selectedUnit = $line->sub_unit ?: $line->product->unit;
        $unitOfMeasureCode = trim((string) optional($selectedUnit)->short_name);
        if ($unitOfMeasureCode === '') {
            throw new RuntimeException('POS item '.$itemNumber.' has no unit of measure.');
        }

        $multiplier = (float) $this->productUtil->getProductUnitMultiplier(
            $businessId,
            $line->product_id,
            $selectedUnit->id,
            $line->product->unit_id
        );
        if (! is_finite($multiplier) || $multiplier <= 0) {
            throw new RuntimeException('POS item '.$itemNumber.' has an invalid unit conversion.');
        }
        $snapshotMultiplier = $line->bc_unit_multiplier;
        if ($snapshotMultiplier !== null) {
            $snapshotMultiplier = (float) $snapshotMultiplier;
            if (! is_finite($snapshotMultiplier) || $snapshotMultiplier <= 0
                || abs($multiplier - $snapshotMultiplier) > 0.00000001) {
                throw new RuntimeException('The unit conversion for POS item '.$itemNumber.' changed after the sale. Reconcile before posting.');
            }
        }

        $payload = [
            'lineType' => 'Item',
            'lineObjectNumber' => $itemNumber,
            'unitOfMeasureCode' => $unitOfMeasureCode,
            'quantity' => (float) $line->quantity / $multiplier,
            'unitPrice' => (float) $line->unit_price_before_discount * $multiplier,
        ];
        if ($snapshotMultiplier !== null) {
            $payload['expectedQtyPerUnit'] = $snapshotMultiplier;
            $bonus = (float) ($line->bc_bonus_quantity ?? 0);
            $storedBonus = (float) ($line->bonus_quantity ?? 0);
            if (! is_finite($bonus) || $bonus < 0 || ! is_finite($storedBonus)
                || abs($bonus - $storedBonus) > 0.00001
                || ! is_finite((float) $line->quantity) || (float) $line->quantity <= 0
                || ! is_finite((float) $line->quantity + $bonus)) {
                throw new RuntimeException('The saved BC bonus quantity for item '.$itemNumber.' is invalid. Reconcile before posting.');
            }
            $payload['expectedBaseQuantity'] = round((float) $line->quantity + $bonus, 4);
            if ($bonus > 0) {
                $payload['bonusQuantity'] = $bonus / $snapshotMultiplier;
            }
        } elseif ((float) ($line->bc_bonus_quantity ?? 0) !== 0.0) {
            throw new RuntimeException('The saved BC unit conversion for item '.$itemNumber.' is missing. Reconcile before posting.');
        }
        if ($line->line_discount_type === 'percentage') {
            $payload['discountPercent'] = (float) $line->line_discount_amount;
        } elseif ($line->line_discount_type === 'fixed') {
            $payload['discountAmount'] = round(
                (float) $line->line_discount_amount * (float) $line->quantity,
                2
            );
        }

        return $payload;
    }

    protected function mapping(string $type, int $localId): BusinessCentralMapping
    {
        return BusinessCentralMapping::firstOrCreate([
            'business_id' => (int) $this->settings->business_central_business_id,
            'entity_type' => $type,
            'local_id' => $localId,
        ]);
    }

    public function queueSale(Transaction $transaction): void
    {
        if ($this->enabledFor((int) $transaction->business_id)
            && $transaction->type === 'sell'
            && $transaction->status === 'final'
            && ! $transaction->is_suspend
            && $transaction->sub_type !== 'subscription_invoice') {
            $this->mapping('sale', $transaction->id);
        }
    }

    protected function markSynced(string $type, int $localId, ?string $bcId, string $number): void
    {
        $this->mapping($type, $localId)->update([
            'bc_id' => $bcId,
            'bc_number' => $number,
            'status' => 'synced',
            'last_error' => null,
            'last_synced_at' => now(),
        ]);
    }

    protected function creatorId(int $businessId): int
    {
        $id = User::where('business_id', $businessId)->orderBy('id')->value('id');
        if (! $id) {
            throw new RuntimeException('The selected POS business has no user to own synchronized records.');
        }

        return (int) $id;
    }

    /**
     * Returns BC payment terms keyed by GUID as POS pay term number/type pairs.
     */
    protected function paymentTermsById(): array
    {
        try {
            $rows = $this->client()->getCollection('paymentTerms', [
                '$select' => 'id,code,dueDateCalculation',
            ]);
        } catch (Throwable $e) {
            Log::warning('Business Central payment terms could not be loaded; customer pay terms were skipped.', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $terms = [];
        foreach ($rows as $row) {
            $id = (string) ($row['id'] ?? '');
            $parsed = $this->parseDueDateCalculation((string) ($row['dueDateCalculation'] ?? ''));
            if ($id !== '' && $parsed !== null) {
                $terms[$id] = $parsed;
            }
        }

        return $terms;
    }

    /**
     * Parses a BC due-date formula such as 30D or 1M(8D) into POS pay term parts.
     */
    protected function parseDueDateCalculation(string $formula): ?array
    {
        if (preg_match('/(\d+)\s*M/i', $formula, $matches)) {
            return ['number' => (int) $matches[1], 'type' => 'months'];
        }
        if (preg_match('/(\d+)\s*D/i', $formula, $matches)) {
            return ['number' => (int) $matches[1], 'type' => 'days'];
        }

        return null;
    }

    protected function isBlocked($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        $value = strtolower(trim((string) $value));

        return ! in_array($value, [
            '',
            '0',
            'false',
            'no',
            'none',
            'unblocked',
            '_x0020_',
        ], true);
    }

    protected function recordFailure(Throwable $e): void
    {
        Log::error('Business Central synchronization failed', ['error' => $e->getMessage()]);
        $this->settings?->update([
            'business_central_last_failed_at' => now(),
            'business_central_last_error' => mb_substr($e->getMessage(), 0, 65535),
        ]);
    }
}
