<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\BusinessPosMpesaSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PosMpesaSettingsController extends Controller
{
    public function update(Request $request)
    {
        abort_unless($request->user()->can('business_settings.access'), 403);
        $data = $request->validateWithBag('posMpesa', [
            'enabled' => ['nullable', 'boolean'],
            'consumer_key' => ['nullable', 'string', 'max:255'],
            'consumer_secret' => ['nullable', 'string', 'max:255'],
            'shortcode' => ['nullable', 'regex:/^[0-9]{5,20}$/'],
            'shortcode_type' => ['required', 'in:paybill,till'],
            'passkey' => ['nullable', 'string', 'max:255'],
            'callback_url' => ['nullable', 'url', 'max:255'],
            'clear_credentials' => ['nullable', 'boolean'],
            'store_numbers' => ['nullable', 'array'],
            'store_numbers.*' => ['nullable', 'regex:/^[0-9]{5,20}$/'],
        ]);
        $businessId = (int) $request->session()->get('user.business_id');
        abort_unless((int) $request->user()->business_id === $businessId, 403);
        $locations = BusinessLocation::where('business_id', $businessId)->get()->keyBy('id');
        foreach (array_keys($data['store_numbers'] ?? []) as $locationId) {
            if (! $locations->has($locationId)) {
                throw ValidationException::withMessages(['store_numbers' => __('payment.pos_mpesa_invalid_location')])
                    ->errorBag('posMpesa');
            }
        }

        $setting = BusinessPosMpesaSetting::where('business_id', $businessId)->first();
        $clear = $request->boolean('clear_credentials');
        $enabled = $request->boolean('enabled');
        $credentials = [
            'consumer_key' => $request->filled('consumer_key') ? $data['consumer_key'] : ($setting->consumer_key ?? null),
            'consumer_secret' => $request->filled('consumer_secret') ? $data['consumer_secret'] : ($setting->consumer_secret ?? null),
            'shortcode' => $request->filled('shortcode') ? $data['shortcode'] : ($setting->shortcode ?? null),
            'shortcode_type' => $data['shortcode_type'],
            'passkey' => $request->filled('passkey') ? $data['passkey'] : ($setting->passkey ?? null),
            'callback_url' => $request->filled('callback_url') ? $data['callback_url'] : ($setting->callback_url ?? null),
        ];
        if (! $clear && ($enabled || $setting || collect($credentials)->except('shortcode_type')->filter()->isNotEmpty())) {
            Validator::make($credentials, [
                'consumer_key' => 'required|string',
                'consumer_secret' => 'required|string',
                'shortcode' => 'required|string',
                'passkey' => 'required|string',
                'callback_url' => 'required|url',
            ])->validateWithBag('posMpesa');
        }

        DB::transaction(function () use ($businessId, $clear, $credentials, $data, $enabled) {
            if ($clear) {
                BusinessPosMpesaSetting::where('business_id', $businessId)->delete();
            } elseif (! empty($credentials['consumer_key'])) {
                BusinessPosMpesaSetting::updateOrCreate(['business_id' => $businessId], $credentials + ['enabled' => $enabled]);
            }
            foreach ($data['store_numbers'] ?? [] as $id => $storeNumber) {
                BusinessLocation::where('business_id', $businessId)->whereKey($id)
                    ->update(['pos_mpesa_store_number' => $storeNumber ?: null]);
            }
        });

        return redirect()->route('business.getBusinessSettings')->with('status', [
            'success' => 1,
            'msg' => __('payment.pos_mpesa_settings_saved'),
        ]);
    }
}
