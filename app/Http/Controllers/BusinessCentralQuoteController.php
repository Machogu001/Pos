<?php

namespace App\Http\Controllers;

use App\AdminSetting;
use App\BusinessLocation;
use App\Contact;
use App\Exceptions\BusinessCentralConfigurationException;
use App\Services\BusinessCentralPosQuoteService;
use App\Services\BusinessCentralSaleSubmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BusinessCentralQuoteController extends Controller
{
    public function __invoke(Request $request, BusinessCentralPosQuoteService $quotes): JsonResponse
    {
        $user = $request->user();
        if (! $user || (! $user->can('sell.create') && ! $user->can('direct_sell.access') && ! $user->can('so.create'))) {
            abort(403, 'Unauthorized action.');
        }

        $data = $request->validate([
            'location_id' => ['required', 'integer', 'min:1'],
            'contact_id' => ['nullable', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.variation_id' => ['required', 'integer', 'min:1'],
            'items.*.unit_id' => ['nullable', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price_override' => ['sometimes', 'required', 'numeric', 'min:0'],
            'items.*.line_discount_percent' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
        ]);
        foreach ($data['items'] as $line) {
            if (array_key_exists('unit_price_override', $line)
                && ! $user->can('edit_product_price_from_pos_screen')
                && ! $user->can('edit_product_price_from_sale_screen')) {
                abort(403, 'Unauthorized action.');
            }
            if (array_key_exists('line_discount_percent', $line)
                && ! $user->can('edit_product_discount_from_pos_screen')
                && ! $user->can('edit_product_discount_from_sale_screen')) {
                abort(403, 'Unauthorized action.');
            }
        }
        $businessId = (int) $user->business_id;
        $locationId = (int) $data['location_id'];
        $permitted = $user->permitted_locations($businessId);
        if (! BusinessLocation::where('business_id', $businessId)->whereKey($locationId)->exists()
            || ($permitted !== 'all' && ! in_array($locationId, $permitted, true)
                && ! in_array((string) $locationId, $permitted, true))) {
            abort(403, 'Unauthorized action.');
        }
        $settings = AdminSetting::first() ?? new AdminSetting();
        try {
            $contactId = $data['contact_id'] ?? Contact::where('business_id', $businessId)
                ->where('is_default', 1)->value('id');
            if (! $contactId) {
                throw new BusinessCentralConfigurationException('Select a customer before requesting a Business Central quote.');
            }
            $quote = $quotes->quote($settings, $businessId, (int) $contactId, $data['date'], array_values($data['items']));
        } catch (BusinessCentralConfigurationException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        $checkoutReady = $settings->business_central_pricing_checkout_enabled
            && $settings->business_central_vat_enabled
            && BusinessCentralSaleSubmission::available()
            && trim((string) $settings->business_central_sales_codeunit_url) !== ''
            && ! $quote['giftEligibilityRequired'];
        if ($checkoutReady) {
            try {
                $vat = \App\Services\BusinessCentralVatService::forCurrentSettings();
                foreach ($quote['lines'] as &$line) {
                    $line['taxId'] = (int) $vat->taxFor($line['itemNumber'], (int) $contactId)['taxId'];
                }
                unset($line);
            } catch (BusinessCentralConfigurationException $exception) {
                return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
            }
        }

        return response()->json(['success' => true, 'data' => $quote + [
            'checkoutReady' => $checkoutReady,
            'checkoutBlockReason' => $quote['giftEligibilityRequired']
                ? 'BC gift eligibility is not yet available for checkout for this sale. Contact an administrator.'
                : null,
        ]]);
    }
}
