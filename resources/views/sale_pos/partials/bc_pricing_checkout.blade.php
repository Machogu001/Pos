@php
    $bcPricingSettings = \App\AdminSetting::first();
    $bcPricingCheckoutEnabled = $bcPricingSettings
        && $bcPricingSettings->business_central_pricing_checkout_enabled
        && (int) $bcPricingSettings->business_central_business_id === (int) session('user.business_id');
@endphp
@if($bcPricingCheckoutEnabled)
    <input type="hidden" class="bc-pricing-checkout-config"
        data-url="{{ url('/sells/pos/bc-price-quote') }}"
        data-message="{{ __('lang_v1.some_error_in_input_field') }}">
    <div class="alert alert-warning bc-pricing-checkout-status" role="status" aria-live="polite" hidden></div>
@endif
