<?php

namespace App\Http\Controllers;

use App\Transaction;
use App\User;
use App\BusinessLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class PosSupervisorApprovalController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'password' => 'required|string|max:255',
            'action' => 'required|in:remove_line,cancel',
            'transaction_id' => 'nullable|integer',
            'line_id' => 'nullable|integer',
            'location_id' => 'required|integer',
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
            abort_unless($sale && $data['action'] === 'remove_line'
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
        if ($sale && (! empty($data['line_id']) || $data['action'] === 'cancel')) {
            $token = Str::random(64);
            $request->session()->put('pos_line_approvals.'.$token, [
                'cashier_id' => $cashier->id,
                'supervisor_id' => $supervisor->id,
                'sale_id' => $sale->id,
                'action' => $data['action'],
                'line_id' => ! empty($data['line_id']) ? (int) $data['line_id'] : null,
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
