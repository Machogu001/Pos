<?php

namespace App\Services;

use App\Transaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Arr;
use RuntimeException;

class BusinessCentralSaleSubmission
{
    private static ?self $current = null;

    private bool $remoteStarted = false;

    private ?string $bcError = null;

    private function __construct(
        public readonly string $postingKey,
        private readonly int $businessId,
        private readonly int $userId
    ) {
    }

    public static function available(): bool
    {
        return Schema::hasTable('bc_sale_submission_guards');
    }

    public static function webKey(string $token, int $businessId, int $userId): string
    {
        if (! preg_match('/\A[0-9a-f]{32}\z/i', $token)) {
            throw new RuntimeException('The sale submission identity is missing or invalid. Reload the sale page before posting.');
        }

        return self::key('web|'.$businessId.'|'.$userId.'|'.strtolower($token));
    }

    public static function mobileKey(string $reference, int $businessId, int $userId): string
    {
        return self::key('mobile|'.$businessId.'|'.$userId.'|'.$reference);
    }

    public static function existingSaleKey(int $businessId, int $transactionId): string
    {
        return self::key('sale|'.$businessId.'|'.$transactionId);
    }

    public static function recoverySaleKey(int $businessId, string $originalKey): string
    {
        if (! preg_match('/\AP[0-9A-F]{40}\z/', $originalKey)) {
            throw new RuntimeException('The original sale reference is invalid.');
        }

        return self::key('recovery|'.$businessId.'|'.$originalKey);
    }

    public static function displayReference(string $postingKey): string
    {
        return 'P-'.implode('-', str_split(substr($postingKey, 1), 4));
    }

    public static function reconciliationMessage(string $postingKey, ?string $bcError = null): string
    {
        $message = 'Business Central could not confirm this sale. It is on hold for administrator reconciliation.'
            .' Reference: '.self::displayReference($postingKey);

        return $bcError !== null && trim($bcError) !== ''
            ? $message."\nBusiness Central error: ".$bcError
            : $message;
    }

    private static function key(string $value): string
    {
        $installationId = DB::table('bc_posting_guard_settings')->where('id', 1)->value('installation_id');
        if (! is_string($installationId) || ! preg_match('/\A[0-9a-f]{32}\z/i', $installationId)) {
            throw new RuntimeException('The Business Central posting guard installation identity is missing or invalid.');
        }

        return 'P'.strtoupper(substr(hash('sha256', $installationId.'|'.$value), 0, 40));
    }

    public static function acquire(string $postingKey, int $businessId, int $userId, bool $sharedSale = false, ?string $recoveryOriginalKey = null, ?string $recoverySnapshot = null): ?self
    {
        if (DB::transactionLevel() !== 0 || self::$current !== null) {
            throw new RuntimeException('The Business Central sale submission must be reserved before the POS transaction begins.');
        }

        try {
            $insert = function () use ($postingKey, $businessId, $userId, $recoveryOriginalKey, $recoverySnapshot) {
                if ($recoveryOriginalKey !== null) {
                    $original = DB::table('bc_sale_submission_guards')->where('posting_key', $recoveryOriginalKey)
                        ->where('business_id', $businessId)->lockForUpdate()->first();
                    if ($postingKey !== self::recoverySaleKey($businessId, $recoveryOriginalKey)
                        || ! $original || $original->status !== 'held' || $original->transaction_id !== null
                        || (int) $original->user_id !== $userId
                        || ! is_string($original->recovery_snapshot) || ! is_string($recoverySnapshot)
                        || ! hash_equals($original->recovery_snapshot, $recoverySnapshot)
                        || Transaction::where('business_id', $businessId)->where('bc_posting_key', $recoveryOriginalKey)->exists()) {
                        throw new RuntimeException('The original held sale changed before recovery could be reserved.');
                    }
                }
                DB::table('bc_sale_submission_guards')->insert([
                    'posting_key' => $postingKey,
                    'business_id' => $businessId,
                    'user_id' => $userId,
                    'status' => 'processing',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            };
            if ($recoveryOriginalKey !== null) {
                DB::transaction($insert);
            } else {
                $insert();
            }
        } catch (QueryException $error) {
            if (! in_array((string) $error->getCode(), ['23000', '23505', '19'], true)) {
                throw $error;
            }
            $existing = DB::table('bc_sale_submission_guards')->where('posting_key', $postingKey)->first();
            if ($existing === null) {
                throw $error;
            }
            if ((int) $existing->business_id !== $businessId
                || (! $sharedSale && (int) $existing->user_id !== $userId)) {
                throw new RuntimeException('The sale submission identity belongs to another user or business.', 0, $error);
            }

            return null;
        }

        return self::$current = new self($postingKey, $businessId, $userId);
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public function saveRecoverySnapshot(array $input, string $source): void
    {
        if (DB::transactionLevel() !== 0 || self::$current !== $this) {
            throw new RuntimeException('Sale recovery details must be saved before the POS transaction begins.');
        }

        $snapshot = array_filter(Arr::only($input, [
            'location_id', 'contact_id', 'status', 'invoice_no', 'transaction_date',
            'discount_type', 'discount_amount', 'tax_rate_id', 'final_total',
            'change_return', 'is_credit_sale', 'is_direct_sale', 'bc_routing_location_code',
            'client_reference',
        ]), 'is_scalar');
        $snapshot['source'] = $source;
        foreach (['products', 'items'] as $name) {
            if (isset($input[$name]) && is_array($input[$name])) {
                $snapshot[$name] = array_map(fn ($line) => is_array($line) ? array_filter(Arr::only($line, [
                    'product_id', 'variation_id', 'quantity', 'unit_price', 'unit_price_inc_tax',
                    'sub_unit_id', 'product_unit_id', 'line_discount_type', 'line_discount_amount',
                    'item_tax', 'tax_id', 'enable_stock', 'product_type',
                ]), 'is_scalar') : [], $input[$name]);
            }
        }
        foreach (['payment', 'payments'] as $name) {
            if (isset($input[$name]) && is_array($input[$name])) {
                $snapshot[$name] = array_map(fn ($payment) => is_array($payment) ? array_filter(Arr::only($payment, [
                    'method', 'amount', 'cash_tendered', 'account_id', 'mpesa_payment_id',
                    'mpesa_receipt_number', 'checkout_request_id',
                ]), 'is_scalar') : [], $input[$name]);
            }
        }

        $encrypted = Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR));
        $changed = DB::table('bc_sale_submission_guards')
            ->where('posting_key', $this->postingKey)->where('status', 'processing')
            ->update(['recovery_snapshot' => $encrypted, 'updated_at' => now()]);
        if ($changed !== 1) {
            throw new RuntimeException('The Business Central sale recovery details could not be saved.');
        }
    }

    public function markRemoteStarted(): void
    {
        $this->remoteStarted = true;
    }

    public function markRemoteRejectedBeforePosting(): void
    {
        $this->remoteStarted = false;
    }

    public function recordBcError(string $message): void
    {
        $this->bcError = mb_strcut($message, 0, 65000, 'UTF-8');
    }

    public function belongsTo(int $businessId, int $userId): bool
    {
        return $this->businessId === $businessId && $this->userId === $userId;
    }

    public function finish(): void
    {
        if (self::$current !== $this || DB::transactionLevel() !== 0) {
            throw new RuntimeException('Cannot finish the Business Central sale submission while a POS transaction is open.');
        }

        try {
            $transactionId = Transaction::where('business_id', $this->businessId)
                ->where('bc_posting_key', $this->postingKey)
                ->value('id');
            $guard = DB::table('bc_sale_submission_guards')
                ->where('posting_key', $this->postingKey)
                ->where('status', 'processing');
            if ($transactionId !== null) {
                $changed = $guard->update([
                    'status' => 'completed',
                    'transaction_id' => $transactionId,
                    'recovery_snapshot' => null,
                    'updated_at' => now(),
                ]);
            } elseif ($this->remoteStarted) {
                $changed = $guard->update([
                    'status' => 'held',
                    'last_error' => $this->bcError !== null
                        ? 'Business Central error: '.$this->bcError
                        : 'Business Central may have processed this sale. Reconcile it before retrying.',
                    'updated_at' => now(),
                ]);
            } else {
                $changed = $guard->delete();
            }
            if ($changed !== 1) {
                throw new RuntimeException('The Business Central sale submission reservation could not be finalized.');
            }
        } finally {
            self::$current = null;
        }
    }

    public static function duplicateOutcome(string $postingKey, int $businessId, int $userId, bool $sharedSale = false): array
    {
        $guard = DB::table('bc_sale_submission_guards')
            ->where('posting_key', $postingKey)
            ->where('business_id', $businessId)
            ->when(! $sharedSale, fn ($query) => $query->where('user_id', $userId))
            ->first();
        $transactionId = Transaction::where('business_id', $businessId)
            ->where('bc_posting_key', $postingKey)
            ->value('id');
        if ($transactionId === null && $guard !== null && $guard->status === 'reconciled') {
            $transactionId = Transaction::where('business_id', $businessId)
                ->where('id', $guard->transaction_id)
                ->where('bc_posting_key', self::recoverySaleKey($businessId, $postingKey))
                ->value('id');
        }
        if ($guard !== null && $transactionId !== null) {
            return [
                'completed' => true,
                'held' => false,
                'transaction_id' => $transactionId,
                'message' => 'This sale was already saved in POS. Check the sales list before making another sale.',
            ];
        }

        $held = $guard !== null && $guard->status === 'held';
        $prefix = 'Business Central error: ';
        $bcError = $held && is_string($guard->last_error) && str_starts_with($guard->last_error, $prefix)
            ? substr($guard->last_error, strlen($prefix))
            : null;

        return [
            'completed' => false,
            'held' => $held,
            'message' => $held
                ? self::reconciliationMessage($postingKey, $bcError)
                : 'This sale is still being processed. Do not submit it again. Reference: '.self::displayReference($postingKey),
        ];
    }
}
