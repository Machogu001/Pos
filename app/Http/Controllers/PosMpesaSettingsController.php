<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\BusinessPosMpesaSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
            'use_child_paybills' => ['nullable', 'boolean'],
            'child_paybills' => ['nullable', 'array'],
            'child_paybills.*' => ['nullable', 'regex:/^[0-9]{5,20}$/'],
            'c2b_paybill_numbers' => ['nullable', 'array'],
            'c2b_paybill_numbers.*' => ['nullable', 'regex:/^[0-9]{5,20}$/'],
            'c2b_till_numbers' => ['nullable', 'array'],
            'c2b_till_numbers.*' => ['nullable', 'regex:/^[0-9]{5,20}$/'],
            'c2b_shared' => ['nullable', 'array'],
            'c2b_shared.*' => ['boolean'],
        ]);
        $businessId = (int) $request->session()->get('user.business_id');
        abort_unless((int) $request->user()->business_id === $businessId, 403);
        $locations = BusinessLocation::where('business_id', $businessId)->get()->keyBy('id');
        foreach (['store_numbers', 'child_paybills', 'c2b_paybill_numbers', 'c2b_till_numbers', 'c2b_shared'] as $field) {
            foreach (array_keys($data[$field] ?? []) as $locationId) {
                if (! $locations->has($locationId)) {
                    throw ValidationException::withMessages([$field => __('payment.pos_mpesa_invalid_location')])
                        ->errorBag('posMpesa');
                }
            }
            $c2bFields = ['c2b_paybill_numbers', 'c2b_till_numbers', 'c2b_shared'];
            if (collect($c2bFields)->contains(fn ($field) => array_key_exists($field, $data))) {
                $ids = array_keys($data['c2b_paybill_numbers'] ?? []);
                foreach ($c2bFields as $field) {
                    $fieldIds = array_keys($data[$field] ?? []);
                    sort($fieldIds);
                    $expectedIds = $ids;
                    sort($expectedIds);
                    if ($fieldIds !== $expectedIds) {
                        throw ValidationException::withMessages(['c2b' => __('payment.c2b_setup_changed')])
                            ->errorBag('posMpesa');
                    }
                }
            }
        }

        $setting = BusinessPosMpesaSetting::where('business_id', $businessId)->first();
        $clear = $request->boolean('clear_credentials');
        $enabled = $request->boolean('enabled');
        $useChildPaybills = array_key_exists('use_child_paybills', $data)
            ? $request->boolean('use_child_paybills')
            : ($setting->use_child_paybills ?? false);
        $credentials = [
            'consumer_key' => $request->filled('consumer_key') ? $data['consumer_key'] : ($setting->consumer_key ?? null),
            'consumer_secret' => $request->filled('consumer_secret') ? $data['consumer_secret'] : ($setting->consumer_secret ?? null),
            'shortcode' => $request->filled('shortcode') ? $data['shortcode'] : ($setting->shortcode ?? null),
            'shortcode_type' => $data['shortcode_type'],
            'passkey' => $request->filled('passkey') ? $data['passkey'] : ($setting->passkey ?? null),
            'callback_url' => $request->filled('callback_url') ? $data['callback_url'] : ($setting->callback_url ?? null),
        ];
        if (! $clear && ($enabled || $useChildPaybills || $setting || collect($credentials)->except('shortcode_type')->filter()->isNotEmpty())) {
            Validator::make($credentials, [
                'consumer_key' => 'required|string',
                'consumer_secret' => 'required|string',
                'shortcode' => 'required|string',
                'passkey' => 'required|string',
                'callback_url' => 'required|url',
            ])->validateWithBag('posMpesa');
        }

        DB::transaction(function () use ($businessId, $clear, $credentials, $data, $enabled, $useChildPaybills) {
            if ($clear) {
                BusinessPosMpesaSetting::where('business_id', $businessId)->delete();
            } elseif (! empty($credentials['consumer_key'])) {
                BusinessPosMpesaSetting::updateOrCreate(['business_id' => $businessId], $credentials + [
                    'enabled' => $enabled, 'use_child_paybills' => $useChildPaybills,
                ]);
            }
            foreach ($data['store_numbers'] ?? [] as $id => $storeNumber) {
                BusinessLocation::where('business_id', $businessId)->whereKey($id)
                    ->update(['pos_mpesa_store_number' => $storeNumber ?: null]);
            }
            foreach ($data['child_paybills'] ?? [] as $id => $number) {
                BusinessLocation::where('business_id', $businessId)->whereKey($id)
                    ->update(['pos_mpesa_child_paybill' => $number ?: null]);
            }
            if (Schema::hasColumn('business_locations', 'pos_c2b_paybill_number')) {
                foreach ($data['c2b_paybill_numbers'] ?? [] as $id => $number) {
                    BusinessLocation::where('business_id', $businessId)->whereKey($id)->update([
                        'pos_c2b_paybill_number' => $number ?: null,
                        'pos_c2b_till_number' => ($data['c2b_till_numbers'][$id] ?? null) ?: null,
                        'pos_c2b_paybill_shared' => (bool) ($data['c2b_shared'][$id] ?? false),
                    ]);
                }
            } elseif (! empty($data['c2b_paybill_numbers']) || ! empty($data['c2b_till_numbers'])) {
                throw ValidationException::withMessages(['c2b' => __('payment.c2b_setup_migration_required')])
                    ->errorBag('posMpesa');
            }
        });

        return redirect()->route('business.getBusinessSettings')->with('status', [
            'success' => 1,
            'msg' => __('payment.pos_mpesa_settings_saved'),
        ]);
    }
}
