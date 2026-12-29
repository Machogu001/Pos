<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Exports\MpesaTransactionsExport;
use App\Services\FailedMpesaPaymentDeletion;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class MpesaTransactionsController extends Controller
{
    public function index(Request $request)
    {
        [$user, $businessId, $isAdmin] = $this->authorizeHistory($request);
        $canDelete = $isAdmin || $user->can('mpesa_transactions.delete_failed');
        $cleanupSettings = $isAdmin && Schema::hasColumn('business', 'mpesa_failed_cleanup_enabled')
            ? DB::table('business')->where('id', $businessId)->first(['mpesa_failed_cleanup_enabled', 'mpesa_failed_cleanup_minutes'])
            : null;

        $input = $request->all();
        if (! $request->query->has('from') && ! $request->query->has('to')) {
            $input['from'] = $input['to'] = now()->format('d/m/Y');
        }
        foreach (['from', 'to'] as $date) {
            if (isset($input[$date]) && is_string($input[$date]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $input[$date])) {
                $input[$date] = substr($input[$date], 8, 2).'/'.substr($input[$date], 5, 2).'/'.substr($input[$date], 0, 4);
            }
        }
        $filters = Validator::make($input, [
            'search' => 'nullable|string|max:100',
            'status' => ['nullable', Rule::in(['paid', 'pending', 'failed', 'held', 'not_failed'])],
            'from' => 'nullable|date_format:d/m/Y',
            'to' => 'nullable|date_format:d/m/Y'.(! empty($input['from']) ? '|after_or_equal:from' : ''),
            'location_id' => 'nullable|integer',
            'export' => ['nullable', Rule::in(['xlsx', 'pdf'])],
        ])->validate();
        $permitted = $user->permitted_locations($businessId);
        $locations = BusinessLocation::where('business_id', $businessId)
            ->when($permitted !== 'all', fn ($query) => $query->whereIn('id', $permitted))
            ->orderBy('name')->get(['id', 'name']);
        if (! empty($filters['location_id'])
            && ! $locations->contains('id', (int) $filters['location_id'])) {
            abort(403);
        }

        $payments = DB::table('mpesa_payments as p')
            ->leftJoin('business_locations as l', function ($join) {
                $join->on('l.id', '=', 'p.pos_location_id')->on('l.business_id', '=', 'p.business_id');
            })
            ->leftJoin('transactions as t', function ($join) {
                $join->on('t.id', '=', 'p.consumed_by_transaction_id')->on('t.business_id', '=', 'p.business_id');
            })
            ->where('p.business_id', $businessId)
            ->when(! $isAdmin, function ($query) use ($permitted) {
                $query->whereNotNull('l.id');
                if ($permitted !== 'all') {
                    $query->whereIn('p.pos_location_id', $permitted);
                }
            })
            ->select([
                'p.id', 'p.created_at', 'p.paid_at', 'p.amount', 'p.phone_number', 'p.payer_name',
                'p.mpesa_receipt_number as receipt', 'p.account_reference', 'p.payment_type',
                'p.transaction_status as status', 'p.result_desc', 'p.consumed_by_transaction_id as sale_id',
                'p.pos_location_id as location_id', 'l.name as location_name', 't.invoice_no',
                'p.consumed_at', 'p.subscription_id',
            ])
            ->selectRaw("CASE WHEN p.c2b_receipt_id IS NULL THEN 'stk' ELSE 'c2b' END as source, 'payment' as record_kind");

        if ($isAdmin && Schema::hasTable('pos_c2b_parent_confirmations')) {
            $held = DB::table('pos_c2b_parent_confirmations as c')
                ->join('pos_c2b_parents as parent', 'parent.id', '=', 'c.parent_id')
                ->where('parent.business_id', $businessId)->where('c.status', 'held')
                ->selectRaw("c.id, c.created_at, c.paid_at, c.amount, c.phone_number, c.payer_name,
                    c.receipt, NULL as account_reference, 'sell' as payment_type, 'held' as status,
                    NULL as result_desc, NULL as sale_id, NULL as location_id, NULL as location_name,
                    NULL as invoice_no, NULL as consumed_at, NULL as subscription_id, 'c2b' as source, 'held' as record_kind");
            $payments->unionAll($held);
        }

        $query = DB::query()->fromSub($payments, 'payments');
        if (! empty($filters['search'])) {
            $search = trim($filters['search']);
            $query->where(function ($query) use ($search) {
                $query->where('receipt', 'like', '%'.$search.'%')
                    ->orWhere('phone_number', 'like', '%'.$search.'%')
                    ->orWhere('payer_name', 'like', '%'.$search.'%')
                    ->orWhere('account_reference', 'like', '%'.$search.'%')
                    ->orWhere('invoice_no', 'like', '%'.$search.'%');
                if (is_numeric($search) && (float) $search >= 0) {
                    $query->orWhere('amount', number_format((float) $search, 2, '.', ''));
                }
            });
        }
        if (($filters['status'] ?? '') === 'not_failed') {
            $query->where(function ($query) {
                $query->whereNull('status')->orWhereRaw('LOWER(status) <> ?', ['failed']);
            });
        } elseif (! empty($filters['status'])) {
            $statuses = $filters['status'] === 'paid' ? ['paid', 'success'] : [$filters['status']];
            $query->whereIn(DB::raw('LOWER(status)'), $statuses);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', \Carbon\Carbon::createFromFormat('!d/m/Y', $filters['from'])->format('Y-m-d'));
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', \Carbon\Carbon::createFromFormat('!d/m/Y', $filters['to'])->format('Y-m-d'));
        }
        if (! empty($filters['location_id'])) {
            $query->where('location_id', (int) $filters['location_id']);
        }

        $confirmedTotal = (clone $query)->whereIn(DB::raw('LOWER(status)'), ['paid', 'success', 'held'])->sum('amount');
        $query->orderByDesc('created_at')->orderBy('record_kind')->orderByDesc('id');
        if (! empty($filters['export'])) {
            $all = __('payment.mpesa_transactions_all');
            $location = ! empty($filters['location_id'])
                ? $locations->firstWhere('id', (int) $filters['location_id'])->name
                : $all;
            $export = new MpesaTransactionsExport($query, [
                __('payment.mpesa_transactions_from') => $filters['from'] ?? $all,
                __('payment.mpesa_transactions_to') => $filters['to'] ?? $all,
                __('messages.location') => $location,
                __('messages.status') => ! empty($filters['status']) ? __('payment.mpesa_transactions_status_'.$filters['status']) : $all,
                __('payment.mpesa_transactions_export_search') => ! empty($filters['search']) ? trim($filters['search']) : $all,
            ]);
            if ($filters['export'] === 'xlsx') {
                $response = Excel::download($export, 'mpesa-transactions.xlsx');
                $response->headers->set('Cache-Control', 'private, no-store');

                return $response;
            }

            $rows = $query->get()->map(fn ($transaction) => $export->map($transaction));

            return Pdf::loadView('mpesa.transactions-pdf', [
                'headings' => $export->columns(),
                'filters' => $export->filters(),
                'rows' => $rows,
                'confirmedTotal' => $confirmedTotal,
            ])->setPaper('a4', 'landscape')->download('mpesa-transactions.pdf')
                ->header('Cache-Control', 'private, no-store');
        }

        $transactions = $query->paginate(50)->appends($request->query());

        return response()->view('mpesa.transactions', compact('transactions', 'locations', 'filters', 'isAdmin', 'canDelete', 'confirmedTotal', 'cleanupSettings'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateCleanupSettings(Request $request)
    {
        [$user, $businessId, $isAdmin] = $this->authorizeHistory($request);
        abort_unless($isAdmin, 403);
        $data = $request->validate([
            'cleanup_enabled' => 'required|boolean',
            'retention_amount' => 'required|integer|min:1|max:2147483647',
            'retention_unit' => ['required', Rule::in(['minutes', 'hours', 'days'])],
        ]);
        $factor = ['minutes' => 1, 'hours' => 60, 'days' => 1440][$data['retention_unit']];
        if ((int) $data['retention_amount'] > intdiv(2147483647, $factor)) {
            throw ValidationException::withMessages(['retention_amount' => __('payment.mpesa_cleanup_invalid_period')]);
        }
        $minutes = (int) $data['retention_amount'] * $factor;

        DB::transaction(function () use ($businessId, $data, $minutes) {
            abort_unless(DB::table('business')->where('id', $businessId)->lockForUpdate()->first(), 403);
            DB::table('business')->where('id', $businessId)->update([
                'mpesa_failed_cleanup_enabled' => (bool) $data['cleanup_enabled'],
                'mpesa_failed_cleanup_minutes' => $minutes,
            ]);
        });
        Log::notice('Failed M-Pesa cleanup settings changed.', [
            'business_id' => $businessId, 'user_id' => $user->id,
            'enabled' => (bool) $data['cleanup_enabled'], 'retention_minutes' => $minutes,
        ]);

        return redirect()->route('mpesa.transactions', $request->query())
            ->with('status', ['success' => 1, 'msg' => __('payment.mpesa_cleanup_saved')]);
    }

    public function deleteFailed(Request $request, FailedMpesaPaymentDeletion $deletion)
    {
        [$user, $businessId, $isAdmin] = $this->authorizeHistory($request);
        abort_unless($isAdmin || $user->can('mpesa_transactions.delete_failed'), 403);
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:50',
            'ids.*' => 'required|integer|min:1|distinct',
        ]);
        $ids = array_map('intval', $data['ids']);
        $permitted = $user->permitted_locations($businessId);

        DB::transaction(function () use ($ids, $businessId, $isAdmin, $permitted, $deletion) {
            $payments = DB::table('mpesa_payments as p')
                ->where('p.business_id', $businessId)->whereIn('p.id', $ids)
                ->when(! $isAdmin, function ($query) use ($permitted, $businessId) {
                    $query->whereExists(function ($locations) use ($permitted, $businessId) {
                        $locations->selectRaw('1')->from('business_locations as l')
                            ->whereColumn('l.id', 'p.pos_location_id')->where('l.business_id', $businessId);
                        if ($permitted !== 'all') {
                            $locations->whereIn('l.id', $permitted);
                        }
                    });
                })
                ->orderBy('p.id')->lockForUpdate()->get([
                    'p.id', 'p.transaction_status', 'p.mpesa_receipt_number', 'p.c2b_receipt_id',
                    'p.paid_at', 'p.consumed_by_transaction_id', 'p.consumed_at', 'p.subscription_id', 'p.checkout_request_id',
                ]);
            if ($payments->count() !== count($ids)) {
                throw ValidationException::withMessages(['ids' => __('payment.mpesa_transactions_delete_invalid')]);
            }
            $deletion->assertDeletable($payments);
            DB::table('mpesa_payments')->whereIn('id', $ids)->delete();
        }, 3);

        Log::notice('Failed M-Pesa transactions deleted.', [
            'business_id' => $businessId, 'user_id' => $user->id, 'payment_ids' => $ids,
        ]);

        return redirect()->route('mpesa.transactions', $request->query())
            ->with('status', ['success' => 1, 'msg' => __('payment.mpesa_transactions_deleted', ['count' => count($ids)])]);
    }

    private function authorizeHistory(Request $request): array
    {
        $user = $request->user();
        $businessId = (int) $request->session()->get('user.business_id');
        abort_unless($businessId && (int) $user->business_id === $businessId, 403);
        $isAdmin = $user->hasRole('Admin#'.$businessId);
        abort_unless($isAdmin || $user->can('mpesa_transactions.view'), 403);

        return [$user, $businessId, $isAdmin];
    }
}
