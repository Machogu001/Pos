<?php

namespace App\Http\Controllers;

use App\Transaction;
use App\User;
use App\BusinessLocation;
use App\Contact;
use App\Services\BusinessCentralSyncService;
use App\Services\PosMpesaReceiptService;
use App\Utils\Util;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class PosSupervisorApprovalController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'password' => 'required|string|max:255',
            'action' => 'required|in:remove_line,reduce_quantity,cancel,mpesa_overpayment',
            'transaction_id' => 'nullable|integer',
            'line_id' => 'nullable|integer',
            'new_base_quantity' => 'required_if:action,reduce_quantity|nullable|numeric|min:0',
            'location_id' => 'required|integer',
            'contact_id' => 'required_if:action,mpesa_overpayment|nullable|integer',
            'final_total' => 'required_if:action,mpesa_overpayment|nullable|numeric|min:0',
            'change_return' => 'required_if:action,mpesa_overpayment|nullable|numeric|min:0',
            'change_return_id' => 'nullable|integer',
            'payment' => 'required_if:action,mpesa_overpayment|array|min:1|max:50',
            'payment.*' => 'array',
            'payment.*.method' => 'required_with:payment|string',
            'payment.*.amount' => 'nullable|string',
            'payment.*.mpesa_payment_id' => 'nullable|integer',
            'payment.*.mpesa_receipt_number' => 'nullable|string|max:255',
            'payment.*.checkout_request_id' => 'nullable|string|max:255',
            'payment.*.payment_id' => 'nullable|integer',
        ]);
        $cashier = $request->user();
        $businessId = (int) $request->session()->get('user.business_id');
        abort_unless($cashier->business_id == $businessId
            && ($cashier->hasAnyPermission(['sell.create', 'sell.update', 'sell.delete', 'direct_sell.delete']) || $cashier->isPosSupervisor()), 403);
        abort_unless(BusinessLocation::where('business_id', $businessId)->whereKey($data['location_id'])->exists()
            && User::can_access_this_location($data['location_id'], $businessId), 403);

        $sale = null;
        if (! empty($data['transaction_id'])) {
            $sale = Transaction::where('business_id', $businessId)->where('type', 'sell')
                ->where('is_direct_sale', 0)->findOrFail($data['transaction_id']);
            abort_unless((int) $sale->location_id === (int) $data['location_id'], 403);
            abort_unless($sale->is_suspend
                ? $cashier->canAccessSuspendedSale($sale)
                : $cashier->can('sell.update'), 403);
        }
        if (! empty($data['line_id'])) {
            abort_unless($sale && in_array($data['action'], ['remove_line', 'reduce_quantity'], true)
                && $sale->sell_lines()->whereNull('parent_sell_line_id')->whereKey($data['line_id'])->exists(), 422);
        }

        $rateKey = 'pos-supervisor:'.$businessId.':'.$cashier->id;
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json(['message' => __('lang_v1.pos_supervisor_rate_limited')], 429);
        }

        $matches = User::where('business_id', $businessId)
            ->where('status', 'active')->where('allow_login', 1)->get()
            ->filter(function (User $candidate) use ($data, $businessId) {
                if (! $candidate->isPosSupervisor()) {
                    return false;
                }
                $locations = $candidate->permitted_locations($businessId);
                if ($locations !== 'all' && ! in_array((int) $data['location_id'], $locations)) {
                    return false;
                }

                return ($candidate->password && Hash::check($data['password'], $candidate->password))
                    || ($candidate->pos_supervisor_pin && Hash::check($data['password'], $candidate->pos_supervisor_pin));
            });
        if ($matches->isEmpty()) {
            RateLimiter::hit($rateKey, 900);
            return response()->json(['message' => __('lang_v1.pos_supervisor_invalid')], 422);
        }
        if ($matches->count() !== 1) {
            RateLimiter::hit($rateKey, 900);
            return response()->json(['message' => __('lang_v1.pos_supervisor_ambiguous')], 422);
        }
        RateLimiter::clear($rateKey);
        $supervisor = $matches->first();

        $token = null;
        if ($data['action'] === 'mpesa_overpayment') {
            abort_unless($cashier->hasAnyPermission(['sell.create', 'sell.update']) || $cashier->isPosSupervisor(), 403);
            abort_unless(Contact::where('business_id', $businessId)->whereKey($data['contact_id'])
                ->whereIn('type', ['customer', 'both'])->exists(), 422);
            $token = DB::transaction(function () use ($data, $businessId, $cashier, $supervisor, $sale, $request) {
                $preview = new Transaction([
                    'business_id' => $businessId, 'location_id' => $data['location_id'],
                    'contact_id' => $data['contact_id'], 'final_total' => $data['final_total'],
                    'type' => 'sell', 'status' => 'final', 'is_suspend' => false, 'is_direct_sale' => false,
                ]);
                $preview->id = $sale?->id;
                $payments = $data['payment'];
                $change = $payments['change_return'] ?? ['method' => 'cash'];
                unset($payments['change_return']);
                foreach ($payments as &$payment) {
                    $payment['amount'] = app(Util::class)->num_uf($payment['amount'] ?? 0);
                }
                unset($payment);
                $change['amount'] = $data['change_return'];
                $change['is_return'] = 1;
                if (! empty($data['change_return_id'])) {
                    $change['payment_id'] = $data['change_return_id'];
                }
                $payments[] = $change;
                app(BusinessCentralSyncService::class)->validatePosChangeUntilCreditAvailable($preview, $payments, false);
                $context = app(PosMpesaReceiptService::class)->approvalContext($preview, $payments, false);
                if ($context === null || $context['mpesa_excess_cents'] <= 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payment' => __('payment.c2b_change_approval_not_required'),
                    ]);
                }
                $token = Str::random(64);
                $request->session()->put('pos_mpesa_approvals.'.$token, [
                    'cashier_id' => $cashier->id, 'supervisor_id' => $supervisor->id, 'sale_id' => $sale?->id,
                    'signature' => $context['signature'], 'expires_at' => now()->addMinutes(15)->timestamp,
                ]);

                return $token;
            });
        } elseif ($sale && (! empty($data['line_id']) || $data['action'] === 'cancel')) {
            $token = Str::random(64);
            $request->session()->put('pos_line_approvals.'.$token, [
                'cashier_id' => $cashier->id,
                'supervisor_id' => $supervisor->id,
                'sale_id' => $sale->id,
                'action' => $data['action'],
                'line_id' => ! empty($data['line_id']) ? (int) $data['line_id'] : null,
                'minimum_base_quantity' => $data['action'] === 'reduce_quantity' ? (float) $data['new_base_quantity'] : null,
                'expires_at' => now()->addMinutes(15)->timestamp,
            ]);
        }
        Log::info('POS supervisor approved an action.', [
            'business_id' => $businessId, 'cashier_id' => $cashier->id,
            'supervisor_id' => $supervisor->id, 'action' => $data['action'],
            'transaction_id' => $sale->id ?? null, 'line_id' => $data['line_id'] ?? null,
        ]);

        return response()->json(['success' => true, 'token' => $token]);
    }
}
