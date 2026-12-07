<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\BusinessPosMpesaSetting;
use App\MpesaPayment;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

class PosMpesaC2bController extends Controller
{
    public function register(Request $request, BusinessLocation $location)
    {
        abort_unless($request->user()->can('business_settings.access'), 403);
        $this->authorizeLocation($request, $location);
        if (empty($location->pos_mpesa_store_number)) {
            throw ValidationException::withMessages(['store_number' => __('payment.c2b_store_required')]);
        }
        if (BusinessLocation::where('pos_mpesa_c2b_shortcode', $location->pos_mpesa_store_number)
            ->where('id', '!=', $location->id)->exists()) {
            throw ValidationException::withMessages(['store_number' => __('payment.c2b_store_duplicate')]);
        }
        $controller = app(MpesaController::class);
        $setting = BusinessPosMpesaSetting::where('business_id', $location->business_id)->first();
        if ($setting && $setting->enabled) {
            if (empty($setting->consumer_key) || empty($setting->consumer_secret)
                || empty($setting->shortcode) || empty($setting->passkey)) {
                throw ValidationException::withMessages(['credentials' => __('payment.mpesa_configuration_missing')]);
            }
            $controller->setCustomCredentials($setting->consumer_key, $setting->consumer_secret,
                $setting->shortcode, $setting->passkey, $setting->callback_url,
                $setting->shortcode_type, $location->pos_mpesa_store_number);
        }
        $validationUrl = URL::signedRoute('pos.mpesa.c2b.validation', ['location' => $location->id]);
        $confirmationUrl = URL::signedRoute('pos.mpesa.c2b.confirmation', ['location' => $location->id]);
        if (! str_starts_with($confirmationUrl, 'https://')) {
            throw ValidationException::withMessages(['callback' => __('payment.c2b_https_required')]);
        }
        try {
            $controller->registerC2bUrls($location->pos_mpesa_store_number, $validationUrl, $confirmationUrl);
        } catch (\Illuminate\Http\Client\ConnectionException | \Illuminate\Http\Client\RequestException $e) {
            Log::warning('Safaricom C2B registration request failed.', [
                'location_id' => $location->id, 'exception' => get_class($e),
                'status' => $e instanceof \Illuminate\Http\Client\RequestException ? $e->response->status() : null,
            ]);
            throw ValidationException::withMessages(['c2b' => __('payment.c2b_registration_failed')]);
        } catch (\RuntimeException $e) {
            Log::warning('Safaricom did not confirm C2B registration.', ['location_id' => $location->id]);
            throw ValidationException::withMessages(['c2b' => $e->getMessage()]);
        }
        $location->update(['pos_mpesa_c2b_shortcode' => $location->pos_mpesa_store_number]);

        return response()->json(['success' => true, 'message' => __('payment.c2b_registered')]);
    }

    public function validateIncoming(Request $request, BusinessLocation $location)
    {
        $this->incomingData($request, $location);
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function confirmIncoming(Request $request, BusinessLocation $location)
    {
        $data = $this->incomingData($request, $location);
        DB::transaction(function () use ($data, $location) {
            BusinessLocation::whereKey($location->id)->lockForUpdate()->firstOrFail();
            $existing = MpesaPayment::where('mpesa_receipt_number', $data['TransID'])->lockForUpdate()->first();
            if ($existing) {
                if ((int) $existing->business_id !== (int) $location->business_id
                    || (int) $existing->pos_location_id !== (int) $location->id
                    || (string) $existing->transaction_status !== 'paid'
                    || round((float) $existing->amount * 100) !== round((float) $data['TransAmount'] * 100)) {
                    throw ValidationException::withMessages(['receipt' => __('payment.c2b_receipt_conflict')]);
                }
                return;
            }
            MpesaPayment::create([
                'business_id' => $location->business_id,
                'pos_location_id' => $location->id,
                'c2b_receipt_id' => $data['TransID'],
                'mpesa_receipt_number' => $data['TransID'],
                'amount' => $data['TransAmount'],
                'phone_number' => $data['MSISDN'],
                'payer_name' => trim(implode(' ', array_filter([
                    $data['FirstName'] ?? '', $data['MiddleName'] ?? '', $data['LastName'] ?? '',
                ]))),
                'account_reference' => 'C2B-'.$data['TransID'],
                'payment_type' => MpesaPayment::TYPE_SELL,
                'transaction_status' => 'paid',
                'paid_at' => Carbon::createFromFormat('YmdHis', $data['TransTime']),
                'result_code' => '0',
                'result_desc' => 'Confirmed direct M-Pesa payment',
            ]);
        });
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Received']);
    }

    public function receipts(Request $request)
    {
        abort_unless($request->user()->can('sell.create') || $request->user()->can('direct_sell.access'), 403);
        $data = $request->validate(['location_id' => 'required|integer', 'search' => 'nullable|string|max:100']);
        $location = BusinessLocation::findOrFail($data['location_id']);
        $this->authorizeLocation($request, $location);
        $search = trim($data['search'] ?? '');
        $receipts = MpesaPayment::where('business_id', $location->business_id)
            ->where('pos_location_id', $location->id)
            ->where('payment_type', MpesaPayment::TYPE_SELL)->where('transaction_status', 'paid')
            ->whereNotNull('c2b_receipt_id')->whereNull('consumed_by_transaction_id')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('mpesa_receipt_number', 'like', '%'.$search.'%')
                        ->orWhere('phone_number', 'like', '%'.$search.'%')
                        ->orWhere('payer_name', 'like', '%'.$search.'%');
                });
            })->orderByDesc('paid_at')->limit(25)
            ->get(['id', 'mpesa_receipt_number', 'amount', 'phone_number', 'payer_name', 'paid_at']);
        return response()->json(['receipts' => $receipts]);
    }

    private function authorizeLocation(Request $request, BusinessLocation $location): void
    {
        abort_unless((int) $request->user()->business_id === (int) $location->business_id && $location->is_active, 403);
        $permitted = $request->user()->permitted_locations();
        abort_unless($permitted === 'all' || in_array($location->id, $permitted), 403);
    }

    private function incomingData(Request $request, BusinessLocation $location): array
    {
        $data = $request->validate([
            'TransID' => ['required', 'regex:/^[A-Z0-9]{5,20}$/'],
            'TransAmount' => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'BusinessShortCode' => ['required', 'regex:/^[0-9]{5,20}$/'],
            'TransTime' => 'required|date_format:YmdHis',
            'MSISDN' => 'required|string|max:255',
            'FirstName' => 'nullable|string|max:80', 'MiddleName' => 'nullable|string|max:80', 'LastName' => 'nullable|string|max:80',
        ]);
        if (empty($location->pos_mpesa_c2b_shortcode) || ! $location->is_active
            || (string) $data['BusinessShortCode'] !== $location->pos_mpesa_c2b_shortcode) {
            Log::warning('Rejected C2B recipient mismatch.', ['location_id' => $location->id]);
            throw ValidationException::withMessages(['BusinessShortCode' => __('payment.pos_mpesa_wrong_branch')]);
        }
        return $data;
    }
}
