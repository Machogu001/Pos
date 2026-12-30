# Dual M-Pesa Credentials Feature

## Overview
The system can use different M-Pesa credentials for subscription/registration
payments and POS sales. Current POS and direct-payment setup is documented in
the [M-Pesa guide](docs/BUSINESS_CENTRAL.md#confirmed-pos-m-pesa-payments).

### Use Case
- **Subscription and registration payments**: Use configured admin credentials,
  falling back to the default configuration when they are unavailable.
- **POS/sell payments**: Use enabled business-level POS credentials; otherwise
  use the default configuration. Till and child PayBill setups may require a
  store number or child PayBill for the sale's permitted location.
- **Parent Till C2B callbacks**: Use separate parent credentials, not STK
  credentials. Confirm forwarding and recipient values with Safaricom before
  setting up branch mappings.

## Implementation Details

### Database Changes
**Migration**: `2026_01_09_000000_add_subscription_mpesa_credentials_to_admin_settings.php`

The original migration added the following columns to `admin_settings`:
- `subscription_mpesa_consumer_key` (nullable)
- `subscription_mpesa_consumer_secret` (nullable)
- `subscription_mpesa_shortcode` (nullable)
- `subscription_mpesa_passkey` (nullable)
- `subscription_mpesa_callback` (nullable)

### Code Changes

`MpesaController::applySubscriptionCredentials()` loads the admin settings
and applies complete credentials, falling back to defaults if unavailable.
Subscription payment initiation calls this helper. The admin dashboard submits
the credential form to `admin.settings.update-subscription-mpesa`; its controller
requires all five credential fields when any are provided.

The dashboard also displays shortcode type and Till store number fields, but
the current subscription-credentials update action validates and saves only the
five fields listed above. Do not assume changes to those two fields have been
saved; verify the Till configuration in a test environment before relying on it.

## Configuration

### Admin Dashboard
1. Navigate to the Admin Dashboard
2. Locate the "Subscription M-Pesa Credentials" card
3. Fill in all 5 M-Pesa credential fields:
   - Consumer Key
   - Consumer Secret
   - Shortcode
   - Passkey
   - Callback URL
4. Click "Save M-Pesa Credentials"

### Behavior
- **If credentials are configured**: All subscription payments will use the admin-configured credentials
- **If credentials are NOT configured**: All subscription payments will fall back to the `.env` credentials (backward compatible)
- **POS/Sell payments**: Use enabled business POS credentials when configured;
otherwise use the default `.env` credentials. Subscription settings do not
replace the POS credentials.

## Testing

### Test Subscription Payment
1. In a Safaricom-approved test environment, configure subscription credentials.
2. Test registration or subscription payment and verify the configured shortcode.

### Test POS Payment
1. In a test environment, make a POS sale and verify the configured POS shortcode.
2. If business POS settings are disabled, verify the default configuration is used.

### Test Fallback
In a test environment, clear the test subscription credentials and verify that
a subscription payment uses the default credentials.

Do not clear production credentials or initiate real payments merely to test.

## Security Notes
- Credentials are stored in the database (ensure proper backup procedures)
- Password fields use input type="password" with toggle visibility
- All credential fields are nullable to maintain backward compatibility
- The system requires admin authorization to update credentials

## Backward Compatibility
- Existing installations without subscription credentials configured will continue to work
- Subscription and registration payments use default credentials until subscription credentials are configured. POS sales can independently use enabled business POS credentials.
- Apply the relevant application migrations before configuring the newer settings; existing payment data does not require entering new credentials.

## Migration Command
```bash
php artisan migrate
```

## Files Modified
1. `database/migrations/2026_01_09_000000_add_subscription_mpesa_credentials_to_admin_settings.php` (NEW)
2. `app/AdminSetting.php`
3. `app/Http/Controllers/MpesaController.php`
4. `app/Http/Controllers/SubscriptionController.php`
5. `app/Http/Controllers/AdminController.php`
6. `resources/views/admin/dashboard.blade.php`
7. `routes/web.php`

## Author
Implemented on January 9, 2026
