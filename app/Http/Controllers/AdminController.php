<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use App\User;
use App\Subscription;
use App\AdminSetting;
use App\Business;
use App\BusinessLocation;
use App\BusinessCentralLocationMapping;
use App\BusinessCentralSalesperson;
use App\Services\BusinessCentralClient;
use App\Services\BusinessCentralPriceSnapshotService;
use App\Services\BusinessCentralSaleSubmission;
use App\Services\BusinessCentralSyncService;
use App\Services\SellPostingAuditService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    private function branchPaymentRevision(AdminSetting $settings): string
    {
        $mappings = BusinessCentralLocationMapping::where('business_id', $settings->business_central_business_id)
            ->where('enabled', true)->orderBy('pos_location_id')->get();
        return hash('sha256', json_encode([
            (int) $settings->business_central_business_id,
            (bool) $settings->business_central_branch_payments_enabled,
            $settings->business_central_branch_payment_missing,
            $mappings->map(fn ($mapping) => [
                $mapping->pos_location_id, $mapping->bc_location_code, $mapping->payment_methods,
            ])->all(),
        ], JSON_THROW_ON_ERROR));
    }

    // ============================
    // DASHBOARD
    // ============================
    public function index()
{
    if ($redirect = $this->redirectToSuperadminAdminRouteIfNeeded('superadmin.admin.dashboard')) {
        return $redirect;
    }

    $user = auth()->user();
    $settings = AdminSetting::first() ?? new AdminSetting();
    $businessCentralLocationMappings = Schema::hasTable('business_central_location_mappings')
        ? BusinessCentralLocationMapping::all()->keyBy('pos_location_id')
        : collect();
    $businessCentralBusinessId = (int) ($settings->business_central_business_id ?? 0);
    $branchPaymentRevision = Schema::hasColumn('business_central_location_mappings', 'payment_methods')
        ? $this->branchPaymentRevision($settings) : null;
    $businessCentralPaymentTypes = (new \App\Utils\Util())->payment_types(null, false, $businessCentralBusinessId ?: null);
    $businessCentralSalespeople = Schema::hasTable('business_central_salespeople')
        ? BusinessCentralSalesperson::where('business_id', $businessCentralBusinessId)
            ->where('available_in_bc', true)
            ->orderBy('display_name')
            ->get()
        : collect();
    $businessCentralUsers = $businessCentralBusinessId
        ? User::where('business_id', $businessCentralBusinessId)
            ->where('status', 'active')
            ->orderBy('first_name')
            ->orderBy('username')
            ->get()
        : collect();
        $accountingBackfillStatus = $this->buildAccountingBackfillStatus($settings);
        $stockCostingBackfillStatus = $this->buildStockCostingBackfillStatus($settings);
        $topSellingLowStockAlertStatus = $this->buildTopSellingLowStockAlertStatus($settings);
    $auditBusinessId = $user->role === 'admin' ? null : optional($user->business)->id;
    $sellPostingAuditSummary = $this->getCachedSellPostingAuditSummary($auditBusinessId);

    // Configurable limits (default 5)
    $subscriptionsLimit = $settings->recent_subscriptions_limit ?? 5;
    $usersLimit = $settings->recent_users_limit ?? 5;

    if ($user->role === 'admin') {
        $userBaseQuery = User::query()->where('role', '!=', 'admin');

        $recentUsers = User::with(['business', 'mpesaPayments' => function($query) {
            $query->where('result_code', 0) // Successful M-Pesa transaction (result_code 0 means success)
                ->orderBy('created_at', 'desc')
                ->limit(1);
        }])
            ->where('role', '!=', 'admin')
            ->latest()
            ->take($usersLimit)
            ->get();

        $manualSubscriptionUsers = User::with('business:id,name')
            ->select('id', 'business_id', 'username', 'email', 'surname', 'first_name', 'last_name')
            ->where('role', '!=', 'admin')
            ->orderBy('username')
            ->get()
            ->map(function ($user) {
                return (object) [
                    'id' => $user->id,
                    'business' => $user->business,
                    'name' => $this->dashboardUserDisplayName($user),
                    'email' => $user->email,
                ];
            });

        // Process each user to get their phone number from M-Pesa payments
        $recentUsers->each(function($user) {
            $user->phone = optional($user->mpesaPayments->first())->phone_number ?? 'N/A';
        });

        $recentSubscriptions = Subscription::with(['user.business'])
            ->latest()
            ->take($subscriptionsLimit)
            ->get();

        $totalUsers = (clone $userBaseQuery)->count();
        $activeUsers = (clone $userBaseQuery)->where('status', 'active')->count();
        $inactiveUsers = (clone $userBaseQuery)->where('status', 'inactive')->count();
        $terminatedUsers = (clone $userBaseQuery)->where('status', 'terminated')->count();

        $activeSubscriptions = Subscription::where('status', 'active')->count();
        $pendingSubscriptions = Subscription::where('status', 'pending')->count();
        $monthlyRevenue = Subscription::where('status', 'active')
            ->whereMonth('created_at', now()->month)
            ->sum('amount');

        $schedulerBusinesses = Business::select('id', 'name')->orderBy('name')->get();
        $schedulerLocations = BusinessLocation::select('id', 'business_id', 'name')->orderBy('name')->get();

        return view('admin.dashboard', compact(
            'manualSubscriptionUsers', 'recentSubscriptions', 'recentUsers', 'settings',
            'totalUsers', 'activeUsers', 'inactiveUsers', 'terminatedUsers',
            'activeSubscriptions', 'pendingSubscriptions', 'monthlyRevenue',
            'sellPostingAuditSummary', 'accountingBackfillStatus', 'stockCostingBackfillStatus', 'topSellingLowStockAlertStatus',
            'schedulerBusinesses', 'schedulerLocations'
            , 'businessCentralLocationMappings', 'businessCentralSalespeople', 'businessCentralUsers', 'businessCentralPaymentTypes', 'branchPaymentRevision'
        ));
    }

    // Normal user sees only their business users
    $business = $user->business;

    $users = $business
        ? User::with(['subscriptions', 'business', 'mpesaPayments' => function($query) {
            $query->where('result_code', 0) // Successful M-Pesa transaction
                  ->orderBy('created_at', 'desc')
                  ->limit(1);
        }])
            ->where('business_id', $business->id)
            ->where('role', '!=', 'admin')
            ->get()
        : collect();

    $manualSubscriptionUsers = $users->map(function ($user) {
        return (object) [
            'id' => $user->id,
            'business' => $user->business,
            'name' => $this->dashboardUserDisplayName($user),
            'email' => $user->email,
        ];
    });

    // Process each user to get their phone number from M-Pesa payments
    $users->each(function($user) {
        $user->phone = optional($user->mpesaPayments->first())->phone_number ?? 'N/A';
    });

    $recentSubscriptions = $users->pluck('subscriptions')->flatten()
        ->sortByDesc('created_at')
        ->take($subscriptionsLimit);

    $recentUsers = $users
        ->sortByDesc('created_at')
        ->take($usersLimit);

    $totalUsers = $users->count();
    $activeUsers = $users->where('status', 'active')->count();
    $inactiveUsers = $users->where('status', 'inactive')->count();
    $terminatedUsers = $users->where('status', 'terminated')->count();

    $activeSubscriptions = $users->pluck('subscriptions')->flatten()
        ->where('status', 'active')->count();
    $pendingSubscriptions = $users->pluck('subscriptions')->flatten()
        ->where('status', 'pending')->count();
    $monthlyRevenue = $users->pluck('subscriptions')->flatten()
        ->where('status', 'active')
        ->where('created_at', '>=', now()->startOfMonth())
        ->sum('amount');

    $schedulerBusinesses = Business::select('id', 'name')->orderBy('name')->get();
    $schedulerLocations = BusinessLocation::select('id', 'business_id', 'name')->orderBy('name')->get();

    return view('admin.dashboard', compact(
        'manualSubscriptionUsers', 'recentSubscriptions', 'recentUsers', 'settings',
        'totalUsers', 'activeUsers', 'inactiveUsers', 'terminatedUsers',
        'activeSubscriptions', 'pendingSubscriptions', 'monthlyRevenue',
        'sellPostingAuditSummary', 'accountingBackfillStatus', 'stockCostingBackfillStatus', 'topSellingLowStockAlertStatus',
        'schedulerBusinesses', 'schedulerLocations'
        , 'businessCentralLocationMappings', 'businessCentralSalespeople', 'businessCentralUsers', 'businessCentralPaymentTypes', 'branchPaymentRevision'
    ));
}

    /**
     * Build user-friendly scheduler status for dashboard display.
     */
    protected function buildAccountingBackfillStatus(AdminSetting $settings): array
    {
        $frequency = $settings->accounting_backfill_frequency ?? 'hourly';
        $time = $settings->accounting_backfill_time ?? '02:00';
        $nextRun = null;
        $now = now();

        switch ($frequency) {
            case 'every_fifteen_minutes':
                $nextRun = $now->copy()->addMinutes(15 - ($now->minute % 15))->startOfMinute();
                break;
            case 'every_thirty_minutes':
                $nextRun = $now->copy()->addMinutes(30 - ($now->minute % 30))->startOfMinute();
                break;
            case 'daily':
                if (! preg_match('/^\d{2}:\d{2}$/', (string) $time)) {
                    $time = '02:00';
                }
                [$hour, $minute] = array_map('intval', explode(':', $time));
                $candidate = $now->copy()->setTime($hour, $minute, 0);
                $nextRun = $candidate->lessThanOrEqualTo($now) ? $candidate->addDay() : $candidate;
                break;
            case 'hourly':
            default:
                $nextRun = $now->copy()->addHour()->startOfHour();
                break;
        }

        return [
            'last_run' => $settings->accounting_backfill_last_run_at,
            'next_run' => $nextRun,
        ];
    }

    /**
     * Build user-friendly scheduler status for stock costing layer backfill display.
     */
    protected function buildStockCostingBackfillStatus(AdminSetting $settings): array
    {
        $frequency = $settings->stock_costing_backfill_frequency ?? 'daily';
        $time = $settings->stock_costing_backfill_time ?? '01:30';
        $nextRun = null;
        $now = now();

        switch ($frequency) {
            case 'every_fifteen_minutes':
                $nextRun = $now->copy()->addMinutes(15 - ($now->minute % 15))->startOfMinute();
                break;
            case 'every_thirty_minutes':
                $nextRun = $now->copy()->addMinutes(30 - ($now->minute % 30))->startOfMinute();
                break;
            case 'daily':
                if (! preg_match('/^\d{2}:\d{2}$/', (string) $time)) {
                    $time = '01:30';
                }
                [$hour, $minute] = array_map('intval', explode(':', $time));
                $candidate = $now->copy()->setTime($hour, $minute, 0);
                $nextRun = $candidate->lessThanOrEqualTo($now) ? $candidate->addDay() : $candidate;
                break;
            case 'hourly':
            default:
                $nextRun = $now->copy()->addHour()->startOfHour();
                break;
        }

        return [
            'last_run' => $settings->stock_costing_backfill_last_run_at,
            'next_run' => $nextRun,
        ];
    }

    protected function buildTopSellingLowStockAlertStatus(AdminSetting $settings): array
    {
        $frequency = $settings->top_selling_low_stock_alert_frequency ?? 'every_thirty_minutes';
        $time = $settings->top_selling_low_stock_alert_time ?? '08:00';
        $weekdayOne = (int) ($settings->top_selling_low_stock_alert_weekday_1 ?? 1);
        $weekdayTwo = (int) ($settings->top_selling_low_stock_alert_weekday_2 ?? 4);
        $nextRun = null;
        $now = now();

        switch ($frequency) {
            case 'every_fifteen_minutes':
                $nextRun = $now->copy()->addMinutes(15 - ($now->minute % 15))->startOfMinute();
                break;
            case 'hourly':
                $nextRun = $now->copy()->addHour()->startOfHour();
                break;
            case 'daily':
                if (! preg_match('/^\d{2}:\d{2}$/', (string) $time)) {
                    $time = '08:00';
                }
                [$hour, $minute] = array_map('intval', explode(':', $time));
                $candidate = $now->copy()->setTime($hour, $minute, 0);
                $nextRun = $candidate->lessThanOrEqualTo($now) ? $candidate->addDay() : $candidate;
                break;
            case 'twice_weekly':
                $nextRun = $this->buildNextWeeklyRun($now, [$weekdayOne, $weekdayTwo], $time, '08:00');
                break;
            case 'every_thirty_minutes':
            default:
                $nextRun = $now->copy()->addMinutes(30 - ($now->minute % 30))->startOfMinute();
                break;
        }

        return [
            'last_run' => $settings->top_selling_low_stock_alert_last_run_at,
            'last_failed_at' => $settings->top_selling_low_stock_alert_last_failed_at ?? null,
            'last_failure_message' => $settings->top_selling_low_stock_alert_last_failure_message ?? null,
            'next_run' => $nextRun,
        ];
    }

    protected function buildNextWeeklyRun(Carbon $now, array $weekdays, string $time, string $fallbackTime = '08:00'): ?Carbon
    {
        if (! preg_match('/^\d{2}:\d{2}$/', (string) $time)) {
            $time = $fallbackTime;
        }

        [$hour, $minute] = array_map('intval', explode(':', $time));
        $days = collect($weekdays)
            ->map(function ($day) {
                return (int) $day;
            })
            ->filter(function ($day) {
                return $day >= 0 && $day <= 6;
            })
            ->unique()
            ->values();

        if ($days->isEmpty()) {
            return null;
        }

        return $days->map(function ($day) use ($now, $hour, $minute) {
            $offset = ($day - (int) $now->dayOfWeek + 7) % 7;
            $candidate = $now->copy()->startOfDay()->addDays($offset)->setTime($hour, $minute, 0);

            if ($candidate->lessThanOrEqualTo($now)) {
                $candidate->addWeek();
            }

            return $candidate;
        })->sort()->first();
    }

    public function fixSellPostings()
    {
        $this->authorize('admin');

        $user = auth()->user();
        $businessId = $user->role === 'admin' ? null : optional($user->business)->id;
        $result = app(SellPostingAuditService::class)->backfill($businessId);

        $this->forgetSellPostingAuditSummaryCache();
        if (! empty($businessId)) {
            $this->forgetSellPostingAuditSummaryCache((int) $businessId);
        }

        if ($result['initial_missing_count'] === 0) {
            return back()->with('success', 'No missing item-sell accounting transactions were found.');
        }

        if ($result['error_count'] > 0) {
            return back()->with(
                'error',
                'Sell posting repair completed with '.$result['error_count'].' error(s). Remaining missing COGS: '
                .$result['summary']['missing_cogs_count'].', inventory: '.$result['summary']['missing_inventory_count'].'.'
            );
        }

        return back()->with(
            'success',
            'Sell posting repair processed '.$result['processed_count'].' transaction(s). Remaining missing COGS: '
            .$result['summary']['missing_cogs_count'].', inventory: '.$result['summary']['missing_inventory_count'].'.'
        );
    }

    protected function getCachedSellPostingAuditSummary(?int $businessId = null): array
    {
        $cacheKey = $this->sellPostingAuditSummaryCacheKey($businessId);

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey, $this->emptySellPostingAuditSummary($businessId));
        }

        return $this->emptySellPostingAuditSummary($businessId);
    }

    protected function forgetSellPostingAuditSummaryCache(?int $businessId = null): void
    {
        Cache::forget($this->sellPostingAuditSummaryCacheKey($businessId));
    }

    protected function sellPostingAuditSummaryCacheKey(?int $businessId = null): string
    {
        return 'admin_dashboard.sell_posting_audit_summary.' . ($businessId ?: 'all');
    }

    protected function emptySellPostingAuditSummary(?int $businessId = null): array
    {
        return [
            'scope_business_id' => $businessId,
            'final_non_subscription_sell_count' => 0,
            'missing_cogs_count' => 0,
            'missing_inventory_count' => 0,
            'affected_businesses' => [],
        ];
    }

    protected function dashboardUserDisplayName(User $user): string
    {
        $fullName = trim(implode(' ', array_filter([
            $user->surname,
            $user->first_name,
            $user->last_name,
        ])));

        return $fullName !== ''
            ? $fullName
            : ($user->username ?: ($user->email ?: 'N/A'));
    }

    protected function redirectToSuperadminAdminRouteIfNeeded(string $routeName, array $routeParameters = [])
    {
        if (! $this->shouldForceSuperadminAdminShell()) {
            return null;
        }

        return redirect()->route($routeName, array_merge($routeParameters, request()->query()));
    }

    protected function shouldForceSuperadminAdminShell(): bool
    {
        return $this->isGlobalSuperadmin()
            && ! request()->routeIs('superadmin.admin.*');
    }

    protected function isGlobalSuperadmin(): bool
    {
        $user = auth()->user();

        return ! empty($user)
            && $user->role === 'admin'
            && empty($user->business_id);
    }

    // ============================
    // USERS MANAGEMENT
    // ============================
    public function users(Request $request)
    {
        if ($redirect = $this->redirectToSuperadminAdminRouteIfNeeded('superadmin.admin.users')) {
            return $redirect;
        }

        $this->authorize('admin');

        $baseUserQuery = User::query()->where('role', '!=', 'admin');

        // Build query with filters
        $query = (clone $baseUserQuery)
            ->withCount('subscriptions')
            ->with('business');

        // Apply status filter
        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        // Apply business filter
        if ($request->has('business_id') && $request->business_id) {
            $query->where('business_id', $request->business_id);
        }

        // Apply sorting
        switch ($request->get('sort', 'newest')) {
            case 'oldest':
                $query->orderBy('created_at', 'asc');
                break;
            case 'name':
                $query->orderByRaw('COALESCE(username, email) asc');
                break;
            case 'newest':
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        // Get paginated results
        $perPage = $request->get('per_page', 10);
        $users = $query->paginate($perPage);

        // Manually load the latest subscription for each user
        $users->getCollection()->each(function ($user) {
            $user->latest_subscription = $user->subscriptions()->latest()->first();
        });

        $statsQuery = clone $baseUserQuery;
        if ($request->filled('business_id')) {
            $statsQuery->where('business_id', $request->business_id);
        }

        $stats = [
            'total' => (clone $statsQuery)->count(),
            'active' => (clone $statsQuery)->where('status', 'active')->count(),
            'inactive' => (clone $statsQuery)->where('status', 'inactive')->count(),
            'terminated' => (clone $statsQuery)->where('status', 'terminated')->count(),
        ];

        $businesses = Business::all();

        return view('admin.users', compact('users', 'stats', 'businesses'));
    }

    // ============================
    // DELETE USER
    // ============================
    public function destroy(User $user)
    {
        $this->authorize('admin');

        // Prevent deleting admin users
        if ($user->role === 'admin') {
            if (request()->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete admin users.',
                ], 403);
            }
            return back()->with('error', 'Cannot delete admin users.');
        }

        // Delete user subscriptions first
        $user->subscriptions()->delete();

        // Delete the user
        $user->delete();

        if (request()->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'User deleted successfully.',
            ]);
        }

        return back()->with('success', 'User deleted successfully.');
    }

    // ============================
    // BULK ACTIONS FOR USERS
    // ============================
    public function bulkAction(Request $request)
    {
        $this->authorize('admin');

        $request->validate([
            'action' => 'required|in:activate,deactivate,terminate,delete',
            'users' => 'required|array',
            'users.*' => 'exists:users,id'
        ]);

        $userIds = $request->users;
        $action = $request->action;

        try {
            switch ($action) {
                case 'activate':
                    User::whereIn('id', $userIds)
                        ->where('role', '!=', 'admin')
                        ->update(['status' => 'active']);
                    $message = 'Users activated successfully.';
                    break;

                case 'deactivate':
                    User::whereIn('id', $userIds)
                        ->where('role', '!=', 'admin')
                        ->update(['status' => 'inactive']);
                    $message = 'Users deactivated successfully.';
                    break;

                case 'terminate':
                    User::whereIn('id', $userIds)
                        ->where('role', '!=', 'admin')
                        ->update(['status' => 'terminated']);
                    $message = 'Users terminated successfully.';
                    break;

                case 'delete':
                    // Delete subscriptions first for selected users
                    Subscription::whereIn('user_id', $userIds)->delete();
                    
                    // Prevent deleting admin users
                    User::whereIn('id', $userIds)
                        ->where('role', '!=', 'admin')
                        ->delete();
                    $message = 'Users deleted successfully.';
                    break;
            }

            return response()->json([
                'success' => true,
                'message' => $message,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to process bulk action: ' . $e->getMessage(),
            ], 500);
        }
    }

    // ============================
    // SUBSCRIPTIONS MANAGEMENT
    // ============================
    public function subscriptions()
    {
        if ($redirect = $this->redirectToSuperadminAdminRouteIfNeeded('superadmin.admin.subscriptions')) {
            return $redirect;
        }

        $user = auth()->user();

        if ($user->role === 'admin') {
            $subscriptionQuery = Subscription::with(['user', 'user.business'])
                ->latest();

            if (request()->filled('status')) {
                $subscriptionQuery->where('status', request('status'));
            }

            if (request()->filled('billing_cycle')) {
                $subscriptionQuery->where('billing_cycle', request('billing_cycle'));
            }

            if (request()->filled('search')) {
                $search = trim((string) request('search'));
                $subscriptionQuery->where(function ($query) use ($search) {
                    $query->where('plan_name', 'like', '%'.$search.'%')
                        ->orWhere('mpesa_receipt', 'like', '%'.$search.'%')
                        ->orWhereHas('user', function ($userQuery) use ($search) {
                            $userQuery->where('username', 'like', '%'.$search.'%')
                                ->orWhere('email', 'like', '%'.$search.'%')
                                ->orWhere('first_name', 'like', '%'.$search.'%')
                                ->orWhere('surname', 'like', '%'.$search.'%')
                                ->orWhereHas('business', function ($businessQuery) use ($search) {
                                    $businessQuery->where('name', 'like', '%'.$search.'%');
                                });
                        });
                });
            }

            $subscriptionSummaryQuery = clone $subscriptionQuery;

            $subscriptions = $subscriptionQuery
                ->paginate(10);

            // Eager-load any pending MpesaPayment records referenced by subscriptions
            $pendingIds = $subscriptions->getCollection()->pluck('pending_mpesa_payment_id')->filter()->unique()->toArray();
            $mpesaMap = [];
            if (!empty($pendingIds)) {
                $mpesaPayments = \App\MpesaPayment::whereIn('id', $pendingIds)->get()->keyBy('id');
                foreach ($mpesaPayments as $id => $mp) {
                    $mpesaMap[$id] = $mp;
                }
            }

            // Attach a convenience property to each subscription for blade usage
            $subscriptions->getCollection()->each(function ($sub) use ($mpesaMap) {
                $sub->pending_mpesa = null;
                if (!empty($sub->pending_mpesa_payment_id) && isset($mpesaMap[$sub->pending_mpesa_payment_id])) {
                    $sub->pending_mpesa = $mpesaMap[$sub->pending_mpesa_payment_id];
                }
            });

            $subscriptionSummary = [
                'active' => (clone $subscriptionSummaryQuery)->where('status', 'active')->count(),
                'pending' => (clone $subscriptionSummaryQuery)->where('status', 'pending')->count(),
                'expired' => (clone $subscriptionSummaryQuery)->where('status', 'expired')->count(),
                'monthly_revenue' => (clone $subscriptionSummaryQuery)->where('status', 'active')->sum('amount'),
            ];

            $manualSubscriptionUsers = User::with('business:id,name')
                ->select('id', 'business_id', 'username', 'email', 'surname', 'first_name', 'last_name')
                ->where('role', '!=', 'admin')
                ->orderBy('username')
                ->get()
                ->map(function ($user) {
                    return (object) [
                        'id' => $user->id,
                        'business' => $user->business,
                        'name' => $this->dashboardUserDisplayName($user),
                        'email' => $user->email,
                    ];
                });

            return view('admin.subscriptions', compact('subscriptions', 'subscriptionSummary', 'manualSubscriptionUsers'));
        }

        $subscriptions = $user->subscriptions()->latest()->paginate(10);

        // Also attach pending mpesa payments for non-admin user view
        $pendingIds = $subscriptions->getCollection()->pluck('pending_mpesa_payment_id')->filter()->unique()->toArray();
        $mpesaMap = [];
        if (!empty($pendingIds)) {
            $mpesaPayments = \App\MpesaPayment::whereIn('id', $pendingIds)->get()->keyBy('id');
            foreach ($mpesaPayments as $id => $mp) {
                $mpesaMap[$id] = $mp;
            }
        }

        $subscriptions->getCollection()->each(function ($sub) use ($mpesaMap) {
            $sub->pending_mpesa = null;
            if (!empty($sub->pending_mpesa_payment_id) && isset($mpesaMap[$sub->pending_mpesa_payment_id])) {
                $sub->pending_mpesa = $mpesaMap[$sub->pending_mpesa_payment_id];
            }
        });

        return view('user.subscriptions', compact('subscriptions'));
    }

    public function mySubscriptions()
    {
        $user = auth()->user();
        $subscriptions = $user->subscriptions()->latest()->paginate(10);

        return view('user.subscriptions', compact('subscriptions'));
    }

    // ============================
    // SETTINGS
    // ============================

    /**
     * Last reported Business Central synchronization status, polled by the
     * Operations Hub while a background "Save and sync now" run progresses.
     */
    public function businessCentralSyncStatus()
    {
        $this->authorize('admin');

        return response()->json(BusinessCentralSyncService::syncStatus());
    }

    public function businessCentralSaleReview(Request $request)
    {
        $this->authorize('admin');
        abort_unless(Schema::hasTable('bc_sale_submission_guards'), 503, 'The sale posting guard is not installed.');
        $settings = AdminSetting::firstOrFail();
        $businessId = (int) $settings->business_central_business_id;
        $reference = strtoupper(preg_replace('/[\s-]+/', '', (string) $request->query('reference', '')));
        if ($reference !== '') {
            abort_unless((bool) preg_match('/\AP[0-9A-F]{40}\z/', $reference), 422, 'Invalid sale reference.');
        }
        $guards = DB::table('bc_sale_submission_guards')->where('business_id', $businessId)
            ->whereIn('status', ['held', 'processing'])->orderByDesc('updated_at')->limit(100)
            ->get(['posting_key', 'user_id', 'status', 'updated_at'])
            ->keyBy('posting_key');
        $mappingQuery = DB::table('business_central_mappings as m')
            ->join('transactions as t', 't.id', '=', 'm.local_id')
            ->where('m.business_id', $businessId)->where('t.business_id', $businessId)
            ->where('m.entity_type', 'sale')->where(function ($query) {
                $query->whereIn('m.status', ['pending', 'failed', 'held', 'posting']);
                if (Schema::hasColumn('business_central_mappings', 'payment_review_required')) {
                    $query->orWhere('m.payment_review_required', true);
                }
            })
            ->orderByDesc('m.updated_at')
            ->select('t.id as transaction_id', 't.invoice_no', 't.bc_posting_key', 't.created_by as user_id',
                'm.status', 'm.updated_at', 'm.last_error', 'm.bc_number');
        if (Schema::hasColumn('business_central_mappings', 'payment_review_required')) {
            $mappingQuery->addSelect('m.payment_review_required');
        }
        $selectedMapping = null;
        if ($reference === '') {
            $mappingQuery->limit(100);
        }
        foreach ($mappingQuery->cursor() as $mapping) {
            $mapping->posting_key = $mapping->bc_posting_key
                ?: BusinessCentralSaleSubmission::existingSaleKey($businessId, (int) $mapping->transaction_id);
            if ($mapping->posting_key === $reference) {
                $selectedMapping = $mapping;
            }
            $guards->put($mapping->posting_key, $mapping);
        }
        $guards = $guards->sortByDesc('updated_at')->take(100);
        $snapshot = null;
        $bcStatus = null;
        $bcError = null;
        $selected = null;
        $paymentReview = null;
        $submittedItems = collect();
        if ($reference !== '') {
            $submission = DB::table('bc_sale_submission_guards')->where('business_id', $businessId)
                ->where('posting_key', $reference)->whereIn('status', ['held', 'processing'])->first();
            abort_if($submission === null && $selectedMapping === null, 404);
            $selected = $selectedMapping ?: $submission;
            if ($selectedMapping && ! empty($selectedMapping->payment_review_required)) {
                $sale = \App\Transaction::where('business_id', $businessId)->findOrFail($selectedMapping->transaction_id);
                $lines = $sale->payment_lines()->orderBy('id')->get();
                $receipts = \App\MpesaPayment::where('business_id', $businessId)
                    ->where('consumed_by_transaction_id', $sale->id)
                    ->where('payment_type', 'sell')->where('transaction_status', 'paid')->orderBy('id')->get();
                $modes = $lines->filter(fn ($line) => (float) $line->amount != 0 && ! $line->is_return && $line->method !== 'advance')
                    ->pluck('method')->all();
                if ($receipts->isNotEmpty()) {
                    $modes[] = 'mpesa';
                }
                if ($lines->contains(fn ($line) => $line->is_return && (float) $line->amount != 0)) {
                    $modes[] = 'cash';
                }
                $paymentReview = [
                    'lines' => $lines, 'receipts' => $receipts, 'modes' => array_unique($modes),
                    'signature' => app(BusinessCentralSyncService::class)->paymentPlanSignature($sale),
                ];
            }
            if ($submission && $submission->recovery_snapshot !== null) {
                $snapshot = json_decode(Crypt::decryptString($submission->recovery_snapshot), true, 512, JSON_THROW_ON_ERROR);
                $items = collect($snapshot['products'] ?? $snapshot['items'] ?? [])->filter(fn ($item) => is_array($item))->values();
                $variations = DB::table('variations as v')
                    ->join('products as p', 'p.id', '=', 'v.product_id')
                    ->where('p.business_id', $businessId)
                    ->whereIn('v.id', $items->pluck('variation_id')->filter()->all())
                    ->get(['v.id', 'v.product_id', 'v.name', 'v.sub_sku'])->keyBy('id');
                $productIds = $items->pluck('product_id')->filter()
                    ->merge($variations->pluck('product_id'))->unique();
                $products = DB::table('products')->where('business_id', $businessId)
                    ->whereIn('id', $productIds->all())->get(['id', 'name', 'sku', 'type'])->keyBy('id');
                $unitIds = $items->pluck('sub_unit_id')->merge($items->pluck('product_unit_id'))->filter()->unique();
                $units = DB::table('units')->where('business_id', $businessId)
                    ->whereIn('id', $unitIds->all())->get(['id', 'short_name'])->keyBy('id');
                $submittedItems = $items->map(function ($item) use ($variations, $products, $units) {
                    $variation = $variations->get($item['variation_id'] ?? null);
                    $productId = $item['product_id'] ?? $variation?->product_id;
                    if ($variation && (string) $variation->product_id !== (string) $productId) {
                        $variation = null;
                    }
                    return [
                        'submitted' => $item,
                        'product' => $products->get($productId),
                        'variation' => $variation,
                        'unit' => $units->get(($item['sub_unit_id'] ?? null) ?: ($item['product_unit_id'] ?? null)),
                    ];
                });
            }
            try {
                $bcStatus = (new BusinessCentralClient($settings))->saleGuardStatus($reference);
            } catch (\Throwable $error) {
                Log::error('Business Central sale guard status lookup failed.', [
                    'posting_key' => $reference, 'error' => $error->getMessage(),
                ]);
                $bcError = 'Unable to inspect the Business Central guard. Check the connection and published extension; do not retry the sale.';
            }
        }

        $userIds = $guards->pluck('user_id');
        if ($selected) {
            $userIds->push($selected->user_id);
        }
        $cashiers = \App\User::whereIn('id', $userIds->unique())
            ->get(['id', 'surname', 'first_name', 'last_name', 'username'])->keyBy('id');

        return response()->view('admin.business_central_sale_review', compact(
            'guards', 'selected', 'snapshot', 'bcStatus', 'bcError', 'cashiers', 'paymentReview', 'submittedItems'
        ))->header('Cache-Control', 'private, no-store');
    }

    public function approveBusinessCentralPaymentPlan(Request $request)
    {
        $this->authorize('admin');
        abort_unless(Schema::hasTable('bc_payment_plan_approvals'), 503, 'The branch payment migration is required.');
        $data = $request->validate([
            'transaction_id' => 'required|integer|min:1',
            'signature' => 'required|string|size:64',
            'reason' => 'required|string|min:15|max:1000',
            'confirmed' => 'accepted',
            'methods' => 'required|array:cash,mpesa,card,cheque,bank_transfer,other,custom_pay_1,custom_pay_2,custom_pay_3,custom_pay_4,custom_pay_5,custom_pay_6,custom_pay_7',
            'methods.*' => 'required|string|max:10',
        ]);
        $settings = AdminSetting::firstOrFail();
        $businessId = (int) $settings->business_central_business_id;
        try {
            DB::transaction(function () use ($data, $businessId, $settings, $request) {
                $lockedSettings = AdminSetting::whereKey($settings->id)->lockForUpdate()->firstOrFail();
                if (! $lockedSettings->business_central_enabled || ! $lockedSettings->business_central_mpesa_auto_post_enabled
                    || (int) $lockedSettings->business_central_business_id !== $businessId) {
                    throw ValidationException::withMessages(['resolution' => 'Enable BC automatic payment posting for this business before approving a payment plan.']);
                }
                $mapping = \App\BusinessCentralMapping::where('business_id', $businessId)->where('entity_type', 'sale')
                    ->where('local_id', $data['transaction_id'])->lockForUpdate()->first();
                if (! $mapping || ! $mapping->payment_review_required || $mapping->payment_plan !== null
                    || ! in_array($mapping->status, ['pending', 'failed', 'held', 'synced'], true)) {
                    throw ValidationException::withMessages(['resolution' => 'This payment review is no longer available or the sale is posting. Reload the page.']);
                }
                $sale = \App\Transaction::where('business_id', $businessId)->where('type', 'sell')
                    ->whereKey($data['transaction_id'])->lockForUpdate()->firstOrFail();
                $sale->payment_lines()->lockForUpdate()->get();
                \App\MpesaPayment::where('business_id', $businessId)->where('consumed_by_transaction_id', $sale->id)
                    ->lockForUpdate()->get();
                $service = app(BusinessCentralSyncService::class);
                if (! hash_equals($service->paymentPlanSignature($sale), $data['signature'])) {
                    throw ValidationException::withMessages(['resolution' => 'The POS payments changed. Reload and review them again.']);
                }
                $methods = array_map(fn ($value) => trim($value), $data['methods']);
                $plan = $service->reviewedPaymentPlan($sale, $methods);
                DB::table('bc_payment_plan_approvals')->insert([
                    'mapping_id' => $mapping->id, 'business_id' => $businessId, 'admin_id' => $request->user()->id,
                    'signature' => $plan['signature'], 'payment_methods' => json_encode($methods, JSON_THROW_ON_ERROR),
                    'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now(),
                ]);
                $mapping->update([
                    'payment_plan' => $plan,
                    'payment_review_required' => false,
                    'status' => empty($mapping->bc_id) || $mapping->last_synced_at === null
                        ? 'held' : ($mapping->status === 'synced' ? 'failed' : $mapping->status),
                ]);
            });
        } catch (\RuntimeException $error) {
            throw ValidationException::withMessages(['resolution' => $error->getMessage()]);
        }

        return redirect()->route('admin.settings.business-central.sale-review')
            ->with('bc_sale_resolution', 'Payment plan approved. Sales without a confirmed BC invoice remain held; existing reconciliation safeguards still apply.');
    }

    public function releaseBusinessCentralSale(Request $request)
    {
        $this->authorize('admin');
        abort_unless(Schema::hasTable('bc_sale_guard_resolutions'), 503, 'The sale resolution migration is required.');
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:60'],
            'transaction_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:15', 'max:1000'],
            'confirmed' => ['accepted'],
        ]);
        $reference = strtoupper(preg_replace('/[\s-]+/', '', $data['reference']));
        if (! preg_match('/\AP[0-9A-F]{40}\z/', $reference)) {
            throw ValidationException::withMessages(['reference' => 'The sale reference is invalid.']);
        }
        $settings = AdminSetting::firstOrFail();
        $businessId = (int) $settings->business_central_business_id;
        if (! app(BusinessCentralSyncService::class)->enabledFor($businessId)) {
            throw ValidationException::withMessages(['resolution' => 'Business Central must be enabled to verify the sale.']);
        }
        $client = new BusinessCentralClient($settings);

        try {
            DB::transaction(function () use ($data, $reference, $businessId, $client, $request) {
                $guard = DB::table('bc_sale_submission_guards')
                    ->where('business_id', $businessId)->where('posting_key', $reference)
                    ->lockForUpdate()->first();
                if ($guard && ! in_array($guard->status, ['held', 'completed'], true)) {
                    throw ValidationException::withMessages(['resolution' => 'The sale is processing and cannot be released.']);
                }
                if ($guard && DB::table('bc_sale_submission_guards')
                    ->where('posting_key', BusinessCentralSaleSubmission::recoverySaleKey($businessId, $reference))
                    ->exists()) {
                    throw ValidationException::withMessages(['resolution' => 'A recovery is already associated with this sale. Reconcile it before releasing the original guard.']);
                }

                $transactionId = ! empty($data['transaction_id']) ? (int) $data['transaction_id'] : null;
                $mapping = null;
                if ($guard && $guard->status === 'completed'
                    && ($transactionId === null || (int) $guard->transaction_id !== $transactionId)) {
                    throw ValidationException::withMessages(['resolution' => 'The completed POS submission does not match this sale.']);
                }
                if ($transactionId !== null) {
                    $sale = DB::table('transactions')->where('business_id', $businessId)
                        ->where('id', $transactionId)->where('type', 'sell')->lockForUpdate()->first();
                    if (! $sale || ($sale->bc_posting_key ?: BusinessCentralSaleSubmission::existingSaleKey($businessId, $transactionId)) !== $reference) {
                        throw ValidationException::withMessages(['resolution' => 'The POS sale does not match this reference.']);
                    }
                    $mapping = DB::table('business_central_mappings')->where('business_id', $businessId)
                        ->where('entity_type', 'sale')->where('local_id', $transactionId)->lockForUpdate()->first();
                    if (! $mapping || $mapping->status !== 'held' || $mapping->bc_id || $mapping->bc_number || $mapping->last_synced_at) {
                        throw ValidationException::withMessages(['resolution' => 'The saved sale is not eligible for release; reconcile its recorded BC invoice and payments.']);
                    }
                } elseif (! $guard || $guard->status !== 'held'
                    || DB::table('transactions')->where('business_id', $businessId)->where('bc_posting_key', $reference)->exists()) {
                    throw ValidationException::withMessages(['resolution' => 'This held submission is no longer available for release.']);
                }

                $status = $client->saleGuardStatus($reference);
                if (($status['success'] ?? null) !== true || ! is_bool($status['found'] ?? null)) {
                    throw ValidationException::withMessages(['resolution' => 'Business Central returned an unclear guard status. No POS hold was released.']);
                }
                if ($status['found']) {
                    if (($status['completed'] ?? null) !== false) {
                        throw ValidationException::withMessages(['resolution' => 'Business Central has a completed or unclear guard. Reconcile the invoice and payments instead.']);
                    }
                    $released = $client->releaseUnpostedSale($reference);
                    if (($released['success'] ?? null) !== true || ($released['postingKey'] ?? null) !== $reference
                        || ($released['released'] ?? null) !== true) {
                        throw ValidationException::withMessages(['resolution' => 'Business Central did not confirm release of this guard.']);
                    }
                    $status = $client->saleGuardStatus($reference);
                    if (($status['success'] ?? null) !== true || ($status['found'] ?? null) !== false) {
                        throw ValidationException::withMessages(['resolution' => 'Business Central did not confirm that the guard was removed.']);
                    }
                }

                DB::table('bc_sale_guard_resolutions')->insert([
                    'posting_key' => $reference,
                    'business_id' => $businessId,
                    'admin_id' => $request->user()->id,
                    'transaction_id' => $transactionId,
                    'reason' => $data['reason'],
                    'recovery_snapshot' => $guard->recovery_snapshot ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                if ($mapping) {
                    $changed = DB::table('business_central_mappings')->where('id', $mapping->id)
                        ->where('status', 'held')->update(['status' => 'failed', 'updated_at' => now()]);
                    if ($changed !== 1) {
                        throw new \RuntimeException('The saved POS sale changed while it was being released.');
                    }
                }
                if ($guard && $guard->status === 'held') {
                    $changed = DB::table('bc_sale_submission_guards')->where('posting_key', $reference)
                        ->where('status', 'held')->delete();
                    if ($changed !== 1) {
                        throw new \RuntimeException('The POS hold changed while it was being released.');
                    }
                }
            });
        } catch (\RuntimeException|ConnectionException $error) {
            Log::warning('Business Central sale release failed.', ['posting_key' => $reference, 'error' => $error->getMessage()]);
            throw ValidationException::withMessages(['resolution' => 'Business Central could not verify or release this sale: '.$error->getMessage()]);
        }

        return redirect()->route('admin.settings.business-central.sale-review')
            ->with('bc_sale_resolution', 'The verified unposted sale was released. Saved POS sales can sync again.');
    }

    public function userBusinessCentralSyncStatus(Request $request)
    {
        $businessId = (int) $request->session()->get('user.business_id');
        abort_unless($request->user()->canSyncBusinessCentral($businessId), 403);
        $status = BusinessCentralSyncService::syncStatus();

        return response()->json((int) ($status['business_id'] ?? 0) === $businessId ? $status : ['state' => 'idle']);
    }

    public function runBusinessCentralSync(Request $request)
    {
        $businessId = (int) $request->session()->get('user.business_id');
        abort_unless($request->user()->canSyncBusinessCentral($businessId), 403);

        try {
            $response = Cache::lock('business-central-sync-start', 15)->get(function () use ($request, $businessId) {
                $status = BusinessCentralSyncService::syncStatus();
                $heartbeat = $status['updated_at'] ?? $status['started_at'] ?? null;
                if ((int) ($status['business_id'] ?? 0) === $businessId
                    && in_array($status['state'], ['starting', 'running'], true) && $heartbeat
                    && Carbon::parse($heartbeat)->gt(now()->subMinutes(10))) {
                    return response()->json(['success' => true, 'already_running' => true, 'status' => $status], 202);
                }
                if (! $this->startBusinessCentralBackgroundSync()) {
                    $message = __('payment.bc_sync_start_failed');
                    Cache::put(BusinessCentralSyncService::SYNC_STATUS_CACHE_KEY, [
                        'business_id' => $businessId, 'state' => 'failed', 'message' => $message, 'finished_at' => now()->toDateTimeString(),
                    ], now()->addHours(6));
                    \Log::error('User-requested Business Central synchronization could not start.', [
                        'business_id' => $businessId, 'user_id' => $request->user()->id,
                    ]);

                    return response()->json(['success' => false, 'message' => $message], 503);
                }
                \Log::info('User requested Business Central synchronization.', [
                    'business_id' => $businessId, 'user_id' => $request->user()->id,
                ]);

                return response()->json([
                    'success' => true, 'already_running' => false, 'status' => BusinessCentralSyncService::syncStatus(),
                ], 202);
            });

            return $response === false
                ? response()->json(['success' => false, 'message' => __('payment.bc_sync_start_busy')], 409)
                : $response;
        } catch (\Throwable $e) {
            \Log::error('Could not request Business Central synchronization.', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => __('payment.bc_sync_start_failed')], 503);
        }
    }

    public function businessCentralLocations()
    {
        $this->authorize('admin');

        $settings = AdminSetting::first();
        if (! $settings || empty($settings->business_central_company_id) || empty($settings->business_central_secret)) {
            return response()->json([
                'success' => false,
                'message' => 'Save the Business Central connection and company before loading locations.',
            ], 422);
        }

        try {
            return response()->json([
                'success' => true,
                'locations' => (new BusinessCentralClient($settings))->locationsWithBranchDimensions(),
                'business_id' => (int) $settings->business_central_business_id,
                'company_id' => (string) $settings->business_central_company_id,
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Could not load Business Central locations.', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Could not load Business Central locations: '.$e->getMessage(),
            ], 502);
        }
    }

    /**
     * Starts `business-central:sync` as a detached background process so the
     * save request returns immediately; the full synchronization regularly
     * outlives PHP and web server request timeouts. Returns false when the
     * host cannot spawn processes, letting the caller run synchronously.
     */
    protected function startBusinessCentralBackgroundSync(): bool
    {
        try {
            Cache::put(BusinessCentralSyncService::SYNC_STATUS_CACHE_KEY, [
                'business_id' => (int) (AdminSetting::first()?->business_central_business_id),
                'state' => 'starting',
                'step' => 'Starting synchronization',
                'message' => null,
                'counts' => [],
                'progress' => 0,
                'started_at' => now()->toDateTimeString(),
                'finished_at' => null,
            ], now()->addHours(6));

            $phpBinary = (new \Symfony\Component\Process\PhpExecutableFinder())->find(false);
            if (empty($phpBinary)) {
                return false;
            }
            // Child output goes to a log file so a failed start is diagnosable.
            $command = 'nohup '.escapeshellarg($phpBinary).' '.escapeshellarg(base_path('artisan'))
                .' business-central:sync >> '.escapeshellarg(storage_path('logs/business-central-sync.log')).' 2>&1 &';
            $process = \Symfony\Component\Process\Process::fromShellCommandline($command, base_path());
            $process->setTimeout(10);
            $process->run();

            return $process->isSuccessful();
        } catch (\Throwable $e) {
            \Log::warning('Could not start the Business Central sync in the background; falling back to a synchronous run.', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function getBusinessCentralCompanies(Request $request)
    {
        $this->authorize('admin');

        $validated = $request->validate([
            'business_central_api_url' => 'required|url|max:500',
            'business_central_auth_type' => 'required|in:basic,oauth2,bearer',
            'business_central_username' => 'nullable|required_if:business_central_auth_type,basic|string|max:255',
            'business_central_secret' => 'nullable|string|max:4000',
            'business_central_token_url' => 'nullable|required_if:business_central_auth_type,oauth2|url|max:500',
            'business_central_client_id' => 'nullable|required_if:business_central_auth_type,oauth2|string|max:255',
            'business_central_scope' => 'nullable|required_if:business_central_auth_type,oauth2|string|max:500',
        ]);

        $storedSettings = AdminSetting::first();
        $secret = $request->filled('business_central_secret')
            ? $validated['business_central_secret']
            : ($storedSettings?->business_central_secret ?? null);
        if (empty($secret)) {
            return response()->json([
                'success' => false,
                'message' => 'Enter the Business Central password, client secret, or bearer token before loading companies.',
            ], 422);
        }

        $connectionSettings = $storedSettings ? clone $storedSettings : new AdminSetting();
        foreach ([
            'business_central_api_url',
            'business_central_auth_type',
            'business_central_username',
            'business_central_token_url',
            'business_central_client_id',
            'business_central_scope',
        ] as $field) {
            $connectionSettings->{$field} = $validated[$field] ?? null;
        }
        $connectionSettings->business_central_secret = $secret;

        try {
            $companies = collect((new BusinessCentralClient($connectionSettings))->companies())
                ->filter(fn ($company) => ! empty($company['id']))
                ->map(function ($company) {
                    $name = trim((string) ($company['name'] ?? ''));
                    $displayName = trim((string) ($company['displayName'] ?? ''));
                    $label = $displayName ?: ($name ?: (string) $company['id']);
                    if ($name !== '' && $displayName !== '' && $name !== $displayName) {
                        $label .= ' ('.$name.')';
                    }

                    return [
                        'id' => (string) $company['id'],
                        'label' => $label,
                    ];
                })
                ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
                ->values();

            return response()->json([
                'success' => true,
                'companies' => $companies,
                'message' => trans_choice('{0} No Business Central companies found|{1} One Business Central company loaded|[2,*] :count Business Central companies loaded', $companies->count(), [
                    'count' => $companies->count(),
                ]),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Could not load Business Central companies: '
                    .$e->getMessage(),
            ], 502);
        }
    }

    public function updateSettings(Request $request)
    {
        $this->authorize('admin');

        $request->validate([
            'monthly_price' => 'required|numeric|min:0',
            'quarterly_price' => 'required|numeric|min:0',
            'yearly_price' => 'required|numeric|min:0',
            'registration_price' => 'nullable|numeric|min:0|max:500000',
            'grace_period_days' => 'required|integer|min:0',
            'recent_limit' => 'required|integer|min:1|max:100',
            // Company / invoice fields
            'company_name' => 'nullable|string|max:255',
            'company_contact_phone' => 'nullable|string|max:100',
            'company_contact_email' => 'nullable|email|max:255',
            // invoice_pin must start and end with a letter (e.g., P052182616N)
            'invoice_pin' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z][A-Za-z0-9]*[A-Za-z]$/'],
            // Subscription-specific invoice sequence
            'subscription_invoice_prefix' => 'nullable|string|max:10',
            'subscription_invoice_next' => 'nullable|integer|min:0',
            // Subscription VAT percentage (0-100)
            'subscription_vat_percent' => 'nullable|numeric|min:0|max:100',
            // Rounding precision for subscription final total (0 = whole number)
            'subscription_round_precision' => 'nullable|integer|min:0|max:6',
            'invoice_footer' => 'nullable|string',
            'statement_footer' => 'nullable|string',
            'company_logo' => 'nullable|file|image|max:2048',
            'payroll_nssf_percent' => 'nullable|numeric',
            'payroll_shif_percent' => 'nullable|numeric',
            'payroll_housing_percent' => 'nullable|numeric',
            'payroll_tax_percent' => 'nullable|numeric',
            'payroll_personal_relief' => 'nullable|numeric',
            'payroll_tax_bands' => 'nullable|string',
            // eTIMS Integration fields
            'etims_api_url' => 'nullable|url|max:500',
            'etims_api_token' => 'nullable|string',
            'etims_branch_id' => 'nullable|string|max:10',
            'etims_auto_transmit' => 'nullable|boolean',
            'etims_transmit_subscriptions' => 'nullable|boolean',
            'etims_transmit_registrations' => 'nullable|boolean',
            'auto_close_register' => 'nullable|boolean',
            'auto_close_register_time' => 'nullable|date_format:H:i',
            'business_central_sync_schedule_enabled' => 'nullable|boolean',
            'business_central_sync_interval_minutes' => 'sometimes|required|integer|min:1|max:2147483647',
            'business_central_sync_full_time' => 'sometimes|required|date_format:H:i',
            'accounting_backfill_enabled' => 'nullable|boolean',
            'accounting_backfill_frequency' => 'nullable|in:every_fifteen_minutes,every_thirty_minutes,hourly,daily',
            'accounting_backfill_time' => 'nullable|date_format:H:i',
            'stock_costing_backfill_enabled' => 'nullable|boolean',
            'stock_costing_backfill_frequency' => 'nullable|in:every_fifteen_minutes,every_thirty_minutes,hourly,daily',
            'stock_costing_backfill_time' => 'nullable|date_format:H:i',
            'stock_costing_backfill_business_id' => [
                (
                    $request->boolean('stock_costing_backfill_enabled')
                    || $request->boolean('run_stock_costing_backfill_now')
                    || $request->boolean('run_stock_costing_backfill_dry_run')
                ) ? 'required' : 'nullable',
                'integer', 'min:0',
            ],
            'stock_costing_backfill_location_id' => [
                (
                    $request->boolean('stock_costing_backfill_enabled')
                    || $request->boolean('run_stock_costing_backfill_now')
                    || $request->boolean('run_stock_costing_backfill_dry_run')
                ) ? 'required' : 'nullable',
                'integer', 'min:0',
            ],
            'run_stock_costing_backfill_now' => 'nullable|boolean',
            'run_stock_costing_backfill_dry_run' => 'nullable|boolean',
            'top_selling_low_stock_alert_enabled' => 'nullable|boolean',
            'top_selling_low_stock_alert_frequency' => 'nullable|in:every_fifteen_minutes,every_thirty_minutes,hourly,daily,twice_weekly',
            'top_selling_low_stock_alert_time' => 'nullable|date_format:H:i',
            'top_selling_low_stock_alert_weekday_1' => 'nullable|integer|min:0|max:6',
            'top_selling_low_stock_alert_weekday_2' => 'nullable|integer|min:0|max:6',
            'top_selling_low_stock_alert_days' => 'nullable|integer|min:1|max:365',
            'top_selling_low_stock_alert_limit' => 'nullable|integer|min:1|max:50',
            'top_selling_low_stock_alert_business_id' => 'nullable|integer|min:1',
            'top_selling_low_stock_alert_send_in_app' => 'nullable|boolean',
            'top_selling_low_stock_alert_send_email' => 'nullable|boolean',
            'top_selling_low_stock_alert_send_sms' => 'nullable|boolean',
            'top_selling_low_stock_alert_send_whatsapp' => 'nullable|boolean',
            'top_selling_low_stock_alert_custom_emails' => 'nullable|string',
            'top_selling_low_stock_alert_custom_phones' => 'nullable|string',
            'top_selling_low_stock_alert_whatsapp_webhook_url' => 'nullable|url|max:500',
            'top_selling_low_stock_alert_whatsapp_auth_header' => 'nullable|string|max:100',
            'top_selling_low_stock_alert_whatsapp_auth_token' => 'nullable|string|max:500',
            'top_selling_low_stock_alert_whatsapp_phone_param' => 'nullable|string|max:100',
            'top_selling_low_stock_alert_whatsapp_message_param' => 'nullable|string|max:100',
            'run_top_selling_low_stock_now' => 'nullable|boolean',
            'run_top_selling_low_stock_dry_run' => 'nullable|boolean',
            'business_central_enabled' => 'nullable|boolean',
            'business_central_require_sale_sync' => 'nullable|boolean',
            'business_central_recover_held_sales' => 'nullable|boolean',
            'business_central_pos_balance_sync_enabled' => 'nullable|boolean',
            'business_central_item_tracking_enabled' => 'nullable|boolean',
            'business_central_item_barcodes_enabled' => 'nullable|boolean',
            'business_central_vat_enabled' => 'nullable|boolean',
            'business_central_customer_kra_pin_enabled' => 'nullable|boolean',
            'business_central_price_snapshot_sync_enabled' => 'nullable|boolean',
            'business_central_pricing_checkout_enabled' => 'nullable|boolean',
            'business_central_vat_catalog_group' => 'nullable|required_if:business_central_vat_enabled,1|string|max:20',
            'business_central_branch_routing_enabled' => 'nullable|boolean',
            'business_central_business_id' => 'nullable|required_if:business_central_enabled,1|integer|exists:business,id',
            'business_central_location_id' => 'nullable|integer|exists:business_locations,id',
            'business_central_api_url' => 'nullable|required_if:business_central_enabled,1|url|max:500',
            'business_central_inventory_url' => 'nullable|required_if:business_central_enabled,1|url|max:500',
            'business_central_salespeople_url' => 'nullable|url|max:500',
            'business_central_sales_codeunit_url' => 'nullable|required_if:business_central_branch_routing_enabled,1|required_if:business_central_vat_enabled,1|url|max:500',
            'business_central_mpesa_payment_method' => 'nullable|string|max:10',
            'business_central_mpesa_auto_post_enabled' => 'nullable|boolean',
            'business_central_payment_methods' => 'nullable|array:cash,card,cheque,bank_transfer,other,custom_pay_1,custom_pay_2,custom_pay_3,custom_pay_4,custom_pay_5,custom_pay_6,custom_pay_7',
            'business_central_payment_methods.*' => 'nullable|string|max:10',
            'business_central_show_optional_payment_codes' => 'nullable|boolean',
            'business_central_branch_payments_enabled' => 'nullable|boolean',
            'business_central_branch_payment_missing' => 'nullable|in:global,block',
            'business_central_branch_payment_revision' => 'nullable|string|size:64',
            'business_central_branch_payment_methods' => 'nullable|array',
            'business_central_branch_payment_methods.*' => 'array:cash,mpesa,card,cheque,bank_transfer,other,custom_pay_1,custom_pay_2,custom_pay_3,custom_pay_4,custom_pay_5,custom_pay_6,custom_pay_7',
            'business_central_branch_payment_methods.*.*' => 'nullable|string|max:10',
            'business_central_change_methods' => 'nullable|array:mpesa',
            'business_central_change_methods.*' => 'array:enabled',
            'business_central_change_methods.*.enabled' => 'required|boolean',
            'business_central_invoice_report_id' => 'nullable|integer|min:1|max:2000000000',
            'business_central_unregistered_invoice_report_id' => 'nullable|integer|min:1|max:2000000000',
            'business_central_company_id' => 'nullable|required_if:business_central_enabled,1|string|max:100',
            'business_central_company_name' => 'nullable|string|max:255',
            'business_central_location_code' => 'nullable|string|max:20',
            'business_central_location_mappings' => 'nullable|array',
            'business_central_location_mappings.*.enabled' => 'nullable|boolean',
            'business_central_location_mappings.*.bc_location_code' => 'nullable|string|max:20',
            'business_central_salesperson_mappings' => 'nullable|array',
            'business_central_salesperson_mappings.*' => 'nullable|integer|exists:business_central_salespeople,id',
            'business_central_auth_type' => 'nullable|required_if:business_central_enabled,1|in:basic,oauth2,bearer',
            'business_central_username' => 'nullable|required_if:business_central_auth_type,basic|string|max:255',
            'business_central_secret' => 'nullable|string|max:4000',
            'business_central_token_url' => 'nullable|required_if:business_central_auth_type,oauth2|url|max:500',
            'business_central_client_id' => 'nullable|required_if:business_central_auth_type,oauth2|string|max:255',
            'business_central_scope' => 'nullable|required_if:business_central_auth_type,oauth2|string|max:500',
            'run_business_central_sync_now' => 'nullable|boolean',
        ]);

        if ($request->input('top_selling_low_stock_alert_frequency') === 'twice_weekly') {
            $weekdayOne = $request->input('top_selling_low_stock_alert_weekday_1');
            $weekdayTwo = $request->input('top_selling_low_stock_alert_weekday_2');

            if ($weekdayOne === null || $weekdayTwo === null || $weekdayOne === '' || $weekdayTwo === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'top_selling_low_stock_alert_weekday_1' => __('payment.choose_two_weekdays_for_twice_weekly'),
                ]);
            }

            if ((int) $weekdayOne === (int) $weekdayTwo) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'top_selling_low_stock_alert_weekday_2' => __('payment.choose_different_weekdays_for_twice_weekly'),
                ]);
            }
        }

        $settings = AdminSetting::firstOrCreate([]);
        $branchBusinessChanged = $request->has('business_central_business_id')
            && (int) $request->input('business_central_business_id') !== (int) $settings->business_central_business_id;

        if ($request->has('business_central_price_snapshot_sync_enabled')
            || $request->has('business_central_pricing_checkout_enabled')) {
            if (! Schema::hasColumn('admin_settings', 'business_central_price_snapshot_sync_enabled')
                || ! Schema::hasColumn('admin_settings', 'business_central_pricing_checkout_enabled')
                || ! Schema::hasTable('business_central_price_snapshots')) {
                throw ValidationException::withMessages(['business_central_price_snapshot_sync_enabled' => 'Install the Business Central pricing migrations first.']);
            }
        }
        $pricingSettings = clone $settings;
        $pricingSettings->fill($request->only([
            'business_central_enabled', 'business_central_business_id', 'business_central_company_id',
            'business_central_api_url', 'business_central_inventory_url', 'business_central_sales_codeunit_url',
            'business_central_vat_enabled', 'business_central_price_snapshot_sync_enabled',
            'business_central_pricing_checkout_enabled',
        ]));
        if ($pricingSettings->business_central_price_snapshot_sync_enabled && ! $pricingSettings->business_central_enabled) {
            throw ValidationException::withMessages(['business_central_price_snapshot_sync_enabled' => 'Enable Business Central before synchronizing sales prices.']);
        }
        if ($pricingSettings->business_central_pricing_checkout_enabled) {
            if (! $pricingSettings->business_central_enabled || ! $pricingSettings->business_central_price_snapshot_sync_enabled
                || ! $pricingSettings->business_central_vat_enabled || ! BusinessCentralSaleSubmission::available()
                || trim((string) $pricingSettings->business_central_sales_codeunit_url) === '') {
                throw ValidationException::withMessages(['business_central_pricing_checkout_enabled' => 'BC pricing checkout requires BC, price sync, VAT, the sale guard and the sales codeunit.']);
            }
            try {
                $snapshot = app(BusinessCentralPriceSnapshotService::class)->current($pricingSettings);
            } catch (\RuntimeException|\JsonException $error) {
                throw ValidationException::withMessages(['business_central_pricing_checkout_enabled' => $error->getMessage()]);
            }
            if (! empty($snapshot['promotions']['giftRules'])) {
                throw ValidationException::withMessages(['business_central_pricing_checkout_enabled' => 'Configured BC gift rules are not supported by pricing checkout.']);
            }
        }

        if ($request->has('business_central_branch_payments_enabled')) {
            if (! Schema::hasColumn('business_central_mappings', 'payment_review_required')) {
                throw ValidationException::withMessages(['business_central_branch_payments_enabled' => 'Install the branch payment settings migration first.']);
            }
            if (! hash_equals($this->branchPaymentRevision($settings), (string) $request->input('business_central_branch_payment_revision'))) {
                throw ValidationException::withMessages(['business_central_branch_payment_methods' => 'Branch payment settings changed. Reload the page before saving.']);
            }
            if ((int) $request->input('business_central_business_id') !== (int) $settings->business_central_business_id
                && ($request->boolean('business_central_branch_payments_enabled') || $settings->business_central_branch_payments_enabled)) {
                throw ValidationException::withMessages(['business_central_business_id' => 'Save the selected business separately before changing branch payment settings.']);
            }
            $branchIds = array_keys($request->input('business_central_branch_payment_methods', []));
            $validIds = BusinessCentralLocationMapping::where('business_id', $settings->business_central_business_id)
                ->where('enabled', true)->whereIn('pos_location_id', $branchIds)->pluck('pos_location_id')->map(fn ($id) => (string) $id)->all();
            if (count($branchIds) !== count($validIds) || array_diff(array_map('strval', $branchIds), $validIds)) {
                throw ValidationException::withMessages(['business_central_branch_payment_methods' => 'Branch mappings changed. Reload the page before saving payment settings.']);
            }
            if ($request->boolean('business_central_branch_payments_enabled')
                && ! in_array($request->input('business_central_branch_payment_missing'), ['global', 'block'], true)) {
                throw ValidationException::withMessages(['business_central_branch_payment_missing' => 'Choose how to handle missing branch payment codes.']);
            }
            if ($request->boolean('business_central_branch_payments_enabled')
                && (! $request->boolean('business_central_enabled') || ! BusinessCentralSaleSubmission::available()
                    || ! $request->filled('business_central_sales_codeunit_url'))) {
                throw ValidationException::withMessages(['business_central_branch_payments_enabled' => 'Enable Business Central and install the sale guard and sales codeunit before using branch payment codes.']);
            }
        } elseif (($settings->business_central_branch_payments_enabled ?? false)
            && $request->has('business_central_business_id')
            && (int) $request->input('business_central_business_id') !== (int) $settings->business_central_business_id) {
            throw ValidationException::withMessages(['business_central_business_id' => 'Disable branch payment mappings before changing the Business Central business.']);
        }

        if ($request->boolean('business_central_vat_enabled')
            && ! $request->boolean('business_central_enabled')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'business_central_vat_enabled' => 'Enable Business Central before enabling VAT synchronization.',
            ]);
        }

        if ($request->boolean('business_central_item_barcodes_enabled')
            && ! $request->boolean('business_central_enabled')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'business_central_item_barcodes_enabled' => 'Enable Business Central before enabling item barcode sync.',
            ]);
        }

        if ($request->boolean('business_central_branch_routing_enabled')
            && ! $request->boolean('business_central_enabled')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'business_central_branch_routing_enabled' => 'Enable Business Central before enabling branch routing.',
            ]);
        }

        if ($request->boolean('business_central_enabled')) {
            if (! $request->filled('business_central_secret') && empty($settings->business_central_secret)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'business_central_secret' => 'Enter the Business Central password, client secret, or bearer token before enabling synchronization.',
                ]);
            }

            $requestedMappings = collect($request->input('business_central_location_mappings', []))
                ->filter(fn ($mapping) => ! empty($mapping['enabled']));
            if ($requestedMappings->isEmpty()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'business_central_location_mappings' => 'Map at least one POS location to a Business Central location.',
                ]);
            }

            foreach ($requestedMappings as $locationId => $mapping) {
                $selectedLocation = BusinessLocation::find($locationId);
                if ((int) $request->input('business_central_business_id') !== (int) optional($selectedLocation)->business_id
                    || empty(trim((string) ($mapping['bc_location_code'] ?? '')))) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'business_central_location_mappings' => 'Every enabled mapping must use a POS location from the selected business and include its BC location code.',
                    ]);
                }
            }
            if ($request->boolean('business_central_branch_routing_enabled')) {
                $submittedLocationIds = array_map('intval', array_keys($request->input('business_central_location_mappings', [])));
                $unseenCodes = BusinessCentralLocationMapping::where('business_id', (int) $request->input('business_central_business_id'))
                    ->where('enabled', true)
                    ->whereNotIn('pos_location_id', $submittedLocationIds)
                    ->pluck('bc_location_code');
                $codes = $requestedMappings->map(fn ($mapping) => $mapping['bc_location_code'])
                    ->concat($unseenCodes)
                    ->map(fn ($code) => mb_strtoupper(trim((string) $code)));
                if ($codes->duplicates()->isNotEmpty()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'business_central_location_mappings' => 'Each Business Central location may be mapped to only one POS branch.',
                    ]);
                }
            }
        }

        // handle logo upload separately
        if ($request->hasFile('company_logo')) {
            try {
                $path = $request->file('company_logo')->store('company_logos', 'public');
                // store public path
                $request->merge(['company_logo' => 'storage/' . $path]);
            } catch (\Exception $e) {
                // ignore upload errors; will be handled by validation in normal cases
            }
        }

        DB::transaction(function () use ($request, $settings, $branchBusinessChanged) {
            $lockedSettings = AdminSetting::whereKey($settings->id)->lockForUpdate()->firstOrFail();
            if ($request->has('business_central_branch_payments_enabled')
                && ! hash_equals($this->branchPaymentRevision($lockedSettings), (string) $request->input('business_central_branch_payment_revision'))) {
                throw ValidationException::withMessages(['business_central_branch_payment_methods' => 'Branch payment settings changed. Reload the page before saving.']);
            }
            $settings = $lockedSettings;
            $settings->update($request->only([
                'monthly_price', 'quarterly_price', 'yearly_price',
                'registration_price',
                'auto_renewal', 'grace_period_days', 'recent_limit',
                'company_name', 'company_logo', 'company_contact_phone', 'company_contact_email', 'invoice_pin', 'invoice_footer', 'statement_footer',
                // subscription sequence fields
                'subscription_invoice_prefix', 'subscription_invoice_next', 'subscription_vat_percent', 'subscription_round_precision',
                // eTIMS fields
                'etims_api_url', 'etims_api_token', 'etims_branch_id', 'etims_auto_transmit', 'etims_transmit_subscriptions', 'etims_transmit_registrations',
                'auto_close_register',
                'auto_close_register_time',
                'business_central_sync_schedule_enabled',
                'business_central_sync_interval_minutes',
                'business_central_sync_full_time',
                'accounting_backfill_enabled',
                'accounting_backfill_frequency',
                'accounting_backfill_time',
                'stock_costing_backfill_enabled',
                'stock_costing_backfill_frequency',
                'stock_costing_backfill_time',
                'stock_costing_backfill_business_id',
                'stock_costing_backfill_location_id',
                'top_selling_low_stock_alert_enabled',
                'top_selling_low_stock_alert_frequency',
                'top_selling_low_stock_alert_time',
                'top_selling_low_stock_alert_weekday_1',
                'top_selling_low_stock_alert_weekday_2',
                'top_selling_low_stock_alert_days',
                'top_selling_low_stock_alert_limit',
                'top_selling_low_stock_alert_business_id',
                'top_selling_low_stock_alert_send_in_app',
                'top_selling_low_stock_alert_send_email',
                'top_selling_low_stock_alert_send_sms',
                'top_selling_low_stock_alert_send_whatsapp',
                'top_selling_low_stock_alert_custom_emails',
                'top_selling_low_stock_alert_custom_phones',
                'top_selling_low_stock_alert_whatsapp_webhook_url',
                'top_selling_low_stock_alert_whatsapp_auth_header',
                'top_selling_low_stock_alert_whatsapp_auth_token',
                'top_selling_low_stock_alert_whatsapp_phone_param',
                'top_selling_low_stock_alert_whatsapp_message_param',
                'business_central_enabled',
                'business_central_require_sale_sync',
                'business_central_recover_held_sales',
                'business_central_pos_balance_sync_enabled',
                'business_central_item_tracking_enabled',
                'business_central_item_barcodes_enabled',
                'business_central_vat_enabled',
                'business_central_customer_kra_pin_enabled',
                'business_central_vat_catalog_group',
                'business_central_price_snapshot_sync_enabled',
                'business_central_pricing_checkout_enabled',
                'business_central_branch_routing_enabled',
                'business_central_business_id',
                'business_central_location_id',
                'business_central_api_url',
                'business_central_inventory_url',
                'business_central_salespeople_url',
                'business_central_sales_codeunit_url',
                'business_central_mpesa_payment_method',
                'business_central_mpesa_auto_post_enabled',
                'business_central_payment_methods',
                'business_central_show_optional_payment_codes',
                'business_central_change_methods',
                'business_central_company_id',
                'business_central_company_name',
                'business_central_location_code',
                'business_central_auth_type',
                'business_central_username',
                'business_central_token_url',
                'business_central_client_id',
                'business_central_scope',
            ]));

            if ($settings->wasChanged('business_central_sync_schedule_enabled')) {
                $settings->business_central_sync_scheduled_at = null;
                $settings->save();
            }

            if ($request->has('business_central_invoice_report_id')) {
                //Normalize to int or null so the nullable integer column never gets ''.
                $settings->business_central_invoice_report_id = $request->filled('business_central_invoice_report_id')
                    ? (int) $request->input('business_central_invoice_report_id')
                    : null;
                $settings->save();
            }

            if ($request->has('business_central_unregistered_invoice_report_id')) {
                $settings->business_central_unregistered_invoice_report_id = $request->filled('business_central_unregistered_invoice_report_id')
                    ? (int) $request->input('business_central_unregistered_invoice_report_id')
                    : null;
                $settings->save();
            }

            if ($request->filled('business_central_secret')) {
                $settings->business_central_secret = $request->input('business_central_secret');
                $settings->save();
            }

            if ($request->has('business_central_enabled')
                && ! $request->boolean('business_central_enabled')
                && ! empty($settings->business_central_business_id)) {
                $businessCentralSyncService = app(BusinessCentralSyncService::class);
                if (method_exists($businessCentralSyncService, 'ensureDefaultWalkInCustomer')) {
                    $businessCentralSyncService
                        ->ensureDefaultWalkInCustomer((int) $settings->business_central_business_id);
                } else {
                    \Log::warning('Business Central was disabled while an older service class was cached; the scheduled sync will restore the POS walk-in customer.', [
                        'business_id' => (int) $settings->business_central_business_id,
                    ]);
                }
            }

            if ($request->has('business_central_location_mappings')) {
                $businessId = (int) $request->input('business_central_business_id');
                $keptLocationIds = [];
                foreach ($request->input('business_central_location_mappings', []) as $locationId => $mapping) {
                    if (empty($mapping['enabled'])) {
                        continue;
                    }
                    $locationId = (int) $locationId;
                    $keptLocationIds[] = $locationId;
                    $locationCode = trim((string) $mapping['bc_location_code']);
                    $existingMapping = BusinessCentralLocationMapping::where('pos_location_id', $locationId)->first();
                    BusinessCentralLocationMapping::updateOrCreate(
                        ['pos_location_id' => $locationId],
                        [
                            'business_id' => $businessId,
                            'bc_location_code' => $locationCode,
                            'bc_location_id' => $existingMapping && $existingMapping->bc_location_code === $locationCode
                                ? $existingMapping->bc_location_id
                                : null,
                            'enabled' => true,
                        ]
                    );
                }
                BusinessCentralLocationMapping::where('business_id', $businessId)
                    ->whereIn('pos_location_id', collect(array_keys($request->input('business_central_location_mappings', [])))
                        ->map(fn ($id) => (int) $id)
                        ->diff($keptLocationIds)
                        ->all())
                    ->delete();
            }
            if ($request->has('business_central_branch_payments_enabled') && ! $branchBusinessChanged) {
                foreach ($request->input('business_central_branch_payment_methods', []) as $locationId => $methods) {
                    $mapping = BusinessCentralLocationMapping::where('business_id', $lockedSettings->business_central_business_id)
                        ->where('pos_location_id', $locationId)->where('enabled', true)->lockForUpdate()->first();
                    if ($mapping) {
                        $mapping->payment_methods = array_map(fn ($value) => trim((string) $value), $methods);
                        $mapping->save();
                    }
                }
                if ($request->boolean('business_central_branch_payments_enabled')
                    && ! $lockedSettings->business_central_branch_payments_enabled) {
                    $lockedSettings->business_central_branch_payments_activated_at = now();
                    \App\BusinessCentralMapping::where('business_id', $lockedSettings->business_central_business_id)
                        ->where('entity_type', 'sale')->whereIn('status', ['pending', 'failed', 'held'])
                        ->whereNull('payment_plan')
                        ->whereIn('local_id', \App\Transaction::where('business_id', $lockedSettings->business_central_business_id)
                            ->where('type', 'sell')
                            ->where(function ($query) use ($lockedSettings) {
                                $query->whereNull('created_at')
                                    ->orWhere('created_at', '<=', $lockedSettings->business_central_branch_payments_activated_at);
                            })
                            ->where(function ($query) {
                                $query->whereHas('payment_lines', fn ($payments) => $payments->where('amount', '!=', 0)
                                    ->where('is_return', false)->where('method', '!=', 'advance'))
                                    ->orWhereExists(function ($receipts) {
                                        $receipts->select(DB::raw(1))->from('mpesa_payments')
                                            ->whereColumn('mpesa_payments.consumed_by_transaction_id', 'transactions.id')
                                            ->whereColumn('mpesa_payments.business_id', 'transactions.business_id')
                                            ->where('payment_type', 'sell')->where('transaction_status', 'paid');
                                    });
                            })->select('id'))
                        ->update(['payment_review_required' => true]);
                }
                $lockedSettings->business_central_branch_payments_enabled = $request->boolean('business_central_branch_payments_enabled');
                $lockedSettings->business_central_branch_payment_missing = $request->input('business_central_branch_payment_missing', 'global');
                $lockedSettings->save();
            }
        });
        $settings->refresh();

        if ($request->has('business_central_salesperson_mappings')
            && Schema::hasTable('business_central_salespeople')) {
            $businessId = (int) $request->input('business_central_business_id');
            $assignments = collect($request->input('business_central_salesperson_mappings', []))
                ->filter(fn ($salespersonId) => $salespersonId !== null && $salespersonId !== '');
            if ($assignments->values()->duplicates()->isNotEmpty()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'business_central_salesperson_mappings' => 'A Business Central salesperson can only be assigned to one POS user.',
                ]);
            }

            BusinessCentralSalesperson::where('business_id', $businessId)->update(['pos_user_id' => null]);
            foreach ($assignments as $userId => $salespersonId) {
                $user = User::where('business_id', $businessId)->find($userId);
                $salesperson = BusinessCentralSalesperson::where('business_id', $businessId)
                    ->where('available_in_bc', true)
                    ->where('blocked', false)
                    ->find($salespersonId);
                if (! $user || ! $salesperson) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'business_central_salesperson_mappings' => 'Every mapping must use an active POS user and an active BC salesperson from the selected business.',
                    ]);
                }
                $salesperson->update(['pos_user_id' => $user->id]);
            }
        }

        // update payroll-related settings if present
        $payrollKeys = ['payroll_nssf_percent','payroll_shif_percent','payroll_housing_percent','payroll_tax_percent','payroll_personal_relief'];
        $updatePayroll = [];
        foreach ($payrollKeys as $k) {
            if ($request->has($k)) {
                $updatePayroll[$k] = $request->input($k);
            }
        }
        // allow saving payroll tax bands JSON
        if ($request->has('payroll_tax_bands')) {
            $updatePayroll['payroll_tax_bands'] = $request->input('payroll_tax_bands');
        }
        if (!empty($updatePayroll)) {
            $settings->update($updatePayroll);
        }

        if ($request->boolean('run_stock_costing_backfill_now') || $request->boolean('run_stock_costing_backfill_dry_run')) {
            $businessId = (int) ($settings->stock_costing_backfill_business_id ?? 0);
            $locationId = (int) ($settings->stock_costing_backfill_location_id ?? 0);
            $dryRun = $request->boolean('run_stock_costing_backfill_dry_run');

            if ($request->input('stock_costing_backfill_business_id') === null
                || $request->input('stock_costing_backfill_location_id') === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please select a Business and Location scope before running stock costing backfill manually.',
                ], 422);
            }

            $params = [
                '--business-id' => $businessId,
                '--location-id' => $locationId,
            ];
            if ($dryRun) {
                $params['--dry-run'] = true;
            }

            $exitCode = Artisan::call('stock:backfill-costing-scope', $params);

            if ($exitCode !== 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stock costing backfill run failed. Please check logs/console output.',
                ], 500);
            }

            $output = (string) Artisan::output();
            $needsLayer = null;
            $layerQty = null;
            if (preg_match_all('/Rows needing layer backfill:\s*(\d+)/', $output, $matches)) {
                $needsLayer = array_sum(array_map('intval', $matches[1]));
            }
            if (preg_match_all('/Layer qty backfilled:\s*([0-9.]+)/', $output, $matches)) {
                $layerQty = (string) round(array_sum(array_map('floatval', $matches[1])), 4);
            }

            if ($dryRun) {
                $runSummary = __('payment.stock_costing_repair_preview_completed');
            } elseif (($needsLayer ?? 0) === 0) {
                $runSummary = __('payment.stock_costing_repair_no_missing_layers');
            } else {
                $runSummary = __('payment.stock_costing_repair_completed');
            }

            if ($needsLayer !== null && $layerQty !== null) {
                $runSummary .= ' '.($dryRun
                    ? __('payment.stock_costing_repair_rows_needing', ['count' => $needsLayer, 'qty' => $layerQty])
                    : __('payment.stock_costing_repair_rows_repaired', ['count' => $needsLayer, 'qty' => $layerQty]));
            }

            if ($dryRun) {
                $runSummary .= ' '.__('payment.stock_costing_repair_preview_only');
            } elseif (($needsLayer ?? 0) > 0) {
                $runSummary .= ' '.__('payment.stock_costing_repair_physical_stock_unchanged');
            }

            return response()->json([
                'success' => true,
                'message' => $runSummary,
                'toast_type' => $dryRun ? 'info' : (($needsLayer ?? 0) === 0 ? 'info' : 'success'),
                'settings' => $settings->fresh(),
            ]);
        }

        if ($request->boolean('run_top_selling_low_stock_now') || $request->boolean('run_top_selling_low_stock_dry_run')) {
            $params = [
                '--days' => (int) ($settings->top_selling_low_stock_alert_days ?? 30),
                '--limit' => (int) ($settings->top_selling_low_stock_alert_limit ?? 5),
            ];
            if (! empty($settings->top_selling_low_stock_alert_business_id)) {
                $params['--business-id'] = (int) $settings->top_selling_low_stock_alert_business_id;
            }

            if ($request->boolean('run_top_selling_low_stock_dry_run')) {
                $params['--dry-run'] = true;
            }

            $exitCode = Artisan::call('inventory:notify-top-selling-low-stock', $params);
            if ($exitCode !== 0) {
                return response()->json([
                    'success' => false,
                    'message' => __('payment.top_selling_low_stock_alert_run_failed'),
                ], 500);
            }

            $output = trim((string) Artisan::output());
            $summary = $request->boolean('run_top_selling_low_stock_dry_run')
                ? __('payment.low_stock_alert_preview_completed')
                : __('payment.low_stock_alerts_sent_successfully');
            if ($output !== '') {
                $summary .= ' '.preg_replace('/\s+/', ' ', $output);
            }

            return response()->json([
                'success' => true,
                'message' => $summary,
                'toast_type' => $request->boolean('run_top_selling_low_stock_dry_run') ? 'info' : 'success',
                'settings' => $settings->fresh(),
            ]);
        }

        if ($request->boolean('run_business_central_sync_now')) {
            if ($this->startBusinessCentralBackgroundSync()) {
                return response()->json([
                    'success' => true,
                    'sync_started' => true,
                    'message' => 'Settings saved. Business Central synchronization is running in the background.',
                    'toast_type' => 'info',
                    'settings' => $settings->fresh(),
                ]);
            }

            // Background processes are unavailable on this host; fall back to
            // the previous synchronous run so the sync still happens.
            $exitCode = Artisan::call('business-central:sync');

            return response()->json([
                'success' => $exitCode === 0,
                'message' => trim((string) Artisan::output()) ?: 'Business Central synchronization finished.',
                'toast_type' => $exitCode === 0 ? 'success' : 'error',
                'settings' => $settings->fresh(),
            ], $exitCode === 0 ? 200 : 502);
        }

        return response()->json([
            'success' => true,
            'message' => 'Settings updated successfully',
            'toast_type' => 'success',
            'settings' => $settings->fresh()
        ]);
    }

    /**
     * Toggle subscription requirement on/off
     */
    public function toggleSubscriptionRequirement(Request $request)
    {
        $this->authorize('admin');

        $settings = AdminSetting::firstOrCreate([]);
        $settings->subscription_required = !($settings->subscription_required ?? false);
        $settings->save();

        $status = $settings->subscription_required ? 'enabled' : 'disabled';

        return response()->json([
            'success' => true,
            'message' => "Subscription requirement has been {$status} successfully",
            'subscription_required' => $settings->subscription_required
        ]);
    }

    /**
     * Update subscription-specific M-Pesa credentials.
     */
    public function updateSubscriptionMpesaCredentials(Request $request)
    {
        $this->authorize('admin');

        $validated = $request->validate([
            'subscription_mpesa_consumer_key' => 'nullable|string|max:255',
            'subscription_mpesa_consumer_secret' => 'nullable|string|max:255',
            'subscription_mpesa_shortcode' => 'nullable|string|max:50',
            'subscription_mpesa_passkey' => 'nullable|string|max:255',
            'subscription_mpesa_callback' => 'nullable|url|max:255',
        ]);

        // If any field is filled, all required fields must be filled
        $filledFields = array_filter($validated);
        if (!empty($filledFields) && count($filledFields) < 5) {
            return response()->json([
                'success' => false,
                'message' => 'All M-Pesa credential fields must be filled if you want to configure subscription-specific credentials'
            ], 422);
        }

        $settings = AdminSetting::firstOrCreate([]);
        $settings->update($validated);

        return response()->json([
            'success' => true,
            'message' => empty($filledFields) 
                ? 'Subscription M-Pesa credentials cleared. System will use default (.env) credentials.' 
                : 'Subscription M-Pesa credentials updated successfully'
        ]);
    }

    /**
     * Preview registration email for admins.
     */
    public function previewRegistrationEmail()
    {
        $this->authorize('admin');

        // Build sample data
        $settings = AdminSetting::first() ?? new AdminSetting();
        $registrationPrice = $settings->registration_price ?? 0;

        $business = (object) [ 'name' => config('app.name') . ' (Demo)' ];
        $user = (object) [ 'username' => 'demo_user' ];
        $receipt = 'TJPDEMO1234';

        return view('emails.registration', compact('business', 'user', 'registrationPrice', 'receipt'));
    }

   // ============================
// USER STATUS + STK PUSH
// ============================
public function updateUserStatus(Request $request, User $user)
{
    $this->authorize('admin');

    $request->validate([
        'status' => 'required|in:active,inactive,terminated',
    ]);

    $oldStatus = $user->status;
    $newStatus = $request->status;

    // 🔥 If status changed to active, trigger STK Push + mark subscription pending
    if ($newStatus === 'active' && $oldStatus !== 'active') {
        // Get the phone number from the latest successful M-Pesa payment
        $latestPayment = $user->mpesaPayments()
            ->where('result_code', 0) // Successful transaction
            ->orderBy('created_at', 'desc')
            ->first();
        
        $phoneNumber = $latestPayment->phone_number ?? null;

        if (!$phoneNumber) {
                    $message = 'User could not be activated because no payment phone number was found.';

                    if ($request->ajax()) {
                        return response()->json([
                            'success' => false,
                            'status' => $oldStatus,
                            'message' => $message,
                        ], 400);
                    }

                    return back()->with('error', $message);
        }

        $settings = AdminSetting::first();
        $amount = $settings->monthly_price ?? 0;

        // STK Push
        $mpesaController = app(\App\Http\Controllers\MpesaController::class);
        $mpesaRequest = new \Illuminate\Http\Request([
            'first_name'  => $user->first_name ?? $user->name,
            'middle_name' => $user->middle_name ?? '',
            'last_name'   => $user->last_name ?? '',
                    'phone'       => $phoneNumber,
                    'amount'      => $amount,
                    'payment_type' => \App\MpesaPayment::TYPE_SUBSCRIPTION,
        ]);
        $paymentResponse = $mpesaController->initiatePayment($mpesaRequest);

                $paymentStatusCode = method_exists($paymentResponse, 'getStatusCode')
                    ? $paymentResponse->getStatusCode()
                    : 200;
                $paymentPayload = method_exists($paymentResponse, 'getData')
                    ? $paymentResponse->getData(true)
                    : [];

                if ($paymentStatusCode >= 400 || ($paymentPayload['transaction_status'] ?? null) !== 'success') {
                    $message = $paymentPayload['message'] ?? 'Unable to initiate subscription payment.';

                    if ($request->ajax()) {
                        return response()->json([
                            'success' => false,
                            'status' => $oldStatus,
                            'message' => $message,
                        ], $paymentStatusCode >= 400 ? $paymentStatusCode : 400);
                    }

                    return back()->with('error', $message);
                }

                $user->update(['status' => $newStatus]);

                Subscription::create([
                    'user_id' => $user->id,
                    'plan_name' => 'Monthly Plan',
                    'billing_cycle' => 'monthly',
                    'amount' => $amount,
                    'start_date' => now(),
                    'end_date' => now()->addMonth(),
                    'status' => 'pending',
                ]);

        if ($request->ajax()) {
                    return response()->json([
                        'success' => true,
                        'status' => $user->status,
                        'message' => $paymentPayload['message'] ?? 'User activated and payment initiated (pending).',
                    ]);
        }

        return back()->with('success', 'User activated and payment initiated (pending).');
    }

            $user->update(['status' => $newStatus]);

    if ($request->ajax()) {
        return response()->json([
            'success' => true,
            'status' => $user->status,
            'message' => 'User status updated successfully',
        ]);
    }

    return back()->with('success', 'User status updated successfully');
}

    // ============================
    // BUSINESS STATUS
    // ============================
    public function updateBusinessStatus(Request $request, Business $business)
    {
        $this->authorize('admin');

        $request->validate([
            'is_active' => 'required|boolean'
        ]);

        $business->update(['is_active' => $request->is_active]);

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'is_active' => $business->is_active,
                'message' => 'Business status updated successfully',
            ]);
        }

        return back()->with('success', 'Business status updated successfully');
    }

    // ============================
    // SUBSCRIPTION STATUS
    // ============================
    public function updateSubscriptionStatus(Request $request, Subscription $subscription)
    {
        $this->authorize('admin');

        $request->validate([
            'status' => 'required|in:active,expired,canceled,pending',
        ]);

        $subscription->update(['status' => $request->status]);
        $this->autoUpdateBusinessStatus(optional($subscription->user)->business);

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'status' => $subscription->status,
                'message' => 'Subscription status updated successfully',
            ]);
        }

        return back()->with('success', 'Subscription status updated successfully');
    }

    // ============================
    // SUBSCRIPTION RENEW
    // ============================
    public function renewSubscription(Request $request, Subscription $subscription)
    {
        $user = auth()->user();

        if ($user->role !== 'admin' && $subscription->user_id !== $user->id) {
            abort(403, 'Unauthorized action');
        }

        // Calculate new end date
        $newEndDate = $this->calculateNewEndDate($subscription->billing_cycle, $subscription->end_date);

        // Mark as pending until Mpesa payment clears
        $subscription->update([
            'end_date' => $newEndDate,
            'status'   => 'pending'
        ]);

        // 🔥 STK Push if renewal requires payment
        if ($request->has('with_payment') && $request->with_payment) {
            $userToPay = $subscription->user;

            if (!$userToPay || !$userToPay->phone) {
                return back()->with('error', 'Cannot initiate payment — no phone number found.');
            }

            $mpesaController = app(\App\Http\Controllers\MpesaController::class);
            $mpesaRequest = new \Illuminate\Http\Request([
                'first_name'  => $userToPay->first_name ?? $userToPay->name,
                'middle_name' => $userToPay->middle_name ?? '',
                'last_name'   => $userToPay->last_name ?? '',
                'phone'       => $userToPay->phone,
            ]);
            $paymentResponse = $mpesaController->initiatePayment($mpesaRequest);

            if ($request->ajax()) {
                return $paymentResponse;
            }
        }

        return back()->with('success', 'Subscription renewal initiated (pending payment).');
    }

    public function createManualSubscription(Request $request)
    {
        $this->authorize('admin');

        $request->validate([
            'user_id' => 'required|exists:users,id',
            'billing_cycle' => 'required|in:monthly,quarterly,yearly',
            'custom_amount' => 'nullable|numeric|min:0'
        ]);

        $user = User::findOrFail($request->user_id);
        $settings = AdminSetting::first();
        $amount = $request->custom_amount ?? $settings->{$request->billing_cycle . '_price'};

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan_name' => ucfirst($request->billing_cycle) . ' Plan',
            'billing_cycle' => $request->billing_cycle,
            'amount' => $amount,
            'start_date' => now(),
            'end_date' => $this->calculateEndDate($request->billing_cycle),
            'status' => 'pending',
        ]);

        $user->update(['subscription_end_date' => $subscription->end_date]);
        $this->autoUpdateBusinessStatus($user->business);

        return back()->with('success', 'Manual subscription created (pending payment).');
    }

    public function activateSubscription(Subscription $subscription)
    {
        $this->authorize('admin');

        $subscription->update([
            'status' => 'active',
            'mpesa_receipt' => 'MANUAL-ACTIVATION-' . now()->timestamp
        ]);

        optional($subscription->user)->update(['subscription_end_date' => $subscription->end_date]);

        $this->autoUpdateBusinessStatus(optional($subscription->user)->business);

        return back()->with('success', 'Subscription activated successfully.');
    }

    // ============================
    // SHOW SUBSCRIPTION DETAILS
    // ============================
    public function showSubscription(Subscription $subscription)
    {
        if ($redirect = $this->redirectToSuperadminAdminRouteIfNeeded('superadmin.admin.subscriptions.show', ['subscription' => $subscription->id])) {
            return $redirect;
        }

        $this->authorize('admin');
        
        // Removed 'payments' from the load method to fix the error
        $subscription->load(['user', 'user.business']);
        
        return view('admin.subscriptions.show', compact('subscription'));
    }

    // ============================
    // USER DETAILS
    // ============================
    public function showUser(User $user)
    {
        if ($redirect = $this->redirectToSuperadminAdminRouteIfNeeded('superadmin.admin.users.show', ['user' => $user->id])) {
            return $redirect;
        }

        $this->authorize('admin');

        $user->load('subscriptions', 'business');

        return view('admin.users.show', compact('user'));
    }

    // ============================
    // HELPERS
    // ============================
    private function calculateNewEndDate(string $billingCycle, $currentEndDate)
    {
        $endDate = Carbon::parse($currentEndDate);

        return match($billingCycle) {
            'monthly' => $endDate->addMonth(),
            'quarterly' => $endDate->addMonths(3),
            'yearly' => $endDate->addYear(),
            default => $endDate->addMonth(),
        };
    }

    private function calculateEndDate(string $billingCycle)
    {
        return match($billingCycle) {
            'monthly' => Carbon::now()->addMonth(),
            'quarterly' => Carbon::now()->addMonths(3),
            'yearly' => Carbon::now()->addYear(),
            default => Carbon::now()->addMonth(),
        };
    }

    private function autoUpdateBusinessStatus(?Business $business)
    {
        if (!$business) return;

        $users = $business->users()->with('subscriptions')->get();

        $hasActiveSubscription = $users->pluck('subscriptions')
            ->flatten()
            ->contains(fn($sub) => $sub->status === 'active');

        $business->update(['is_active' => $hasActiveSubscription]);
    }
    // ============================
// DELETE SUBSCRIPTION
// ============================
public function destroySubscription(Subscription $subscription)
{
    $this->authorize('admin');
    
    $subscription->delete();
    
    if (request()->ajax()) {
        return response()->json([
            'success' => true,
            'message' => 'Subscription deleted successfully.',
        ]);
    }
    
    return back()->with('success', 'Subscription deleted successfully.');
}

}