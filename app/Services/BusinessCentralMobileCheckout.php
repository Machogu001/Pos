<?php

namespace App\Services;

use App\AdminSetting;

class BusinessCentralMobileCheckout
{
    public function requiresWebPos(int $businessId): bool
    {
        return $this->requiresWebPosForSettings(AdminSetting::first(), $businessId);
    }

    public function requiresWebPosForSettings(?AdminSetting $settings, int $businessId): bool
    {
        return $settings !== null
            && (bool) $settings->business_central_pricing_checkout_enabled
            && (bool) $settings->business_central_enabled
            && (int) $settings->business_central_business_id === $businessId;
    }
}
