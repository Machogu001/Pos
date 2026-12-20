<?php

namespace App\Console\Commands;

use App\AdminSetting;
use App\CashRegister;
use App\CashRegisterTransaction;
use App\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AutoCloseRegister extends Command
{
    protected $signature   = 'pos:autoCloseRegister {--scheduled : Run only at the configured closing time}';
    protected $description = 'Auto-close open cash registers with sales';

    public function handle(): int
    {
        $settings = AdminSetting::first();

        if (! $settings || ! $settings->auto_close_register) {
            if (! $this->option('scheduled')) {
                $this->info('Auto close register is disabled. Skipping.');
            }
            return 0;
        }

        if ($this->option('scheduled')) {
            $closeTime = $settings->auto_close_register_time ?? '23:59';
            if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $closeTime)) {
                $this->error('Invalid auto-close register time.');
                \Log::error('Invalid auto-close register time.');
                return 1;
            }
            if (now()->format('H:i') !== $closeTime) {
                return 0;
            }
        }

        /** @var \Illuminate\Database\Eloquent\Collection $openRegisters */
        $openRegisters = CashRegister::where('status', 'open')->get();

        if ($openRegisters->isEmpty()) {
            $this->info('No open registers found. Nothing to do.');
            return 0;
        }

        $closed  = 0;
        $skipped = 0;

        foreach ($openRegisters as $register) {
            // Count sales since the register opened, including unpaid POS sales.
            $hasSales = CashRegisterTransaction::where('cash_register_id', $register->id)
                ->where('transaction_type', 'sell')
                ->where('created_at', '>=', $register->created_at)
                ->exists();
            if (! $hasSales) {
                $hasSales = Transaction::where('business_id', $register->business_id)
                    ->where('location_id', $register->location_id)
                    ->where('created_by', $register->user_id)
                    ->where('created_at', '>=', $register->created_at)
                    ->where('type', 'sell')
                    ->where('status', 'final')
                    ->where('is_direct_sale', 0)
                    ->exists();
            }

            if (! $hasSales) {
                \Log::info("pos:autoCloseRegister — register #{$register->id} skipped (no sales since open, user {$register->user_id})");
                $this->line("  Register #{$register->id} (user {$register->user_id}): no sales since open — skipped.");
                $skipped++;
                continue;
            }

            $updated = DB::transaction(function () use ($register) {
                $openRegister = CashRegister::whereKey($register->id)->where('status', 'open')
                    ->lockForUpdate()->first();
                if (! $openRegister) {
                    return false;
                }
                $expectedCash = CashRegisterTransaction::where('cash_register_id', $register->id)
                    ->selectRaw("COALESCE(SUM(CASE
                        WHEN transaction_type = 'initial' THEN amount
                        WHEN pay_method = 'cash' AND transaction_type = 'sell' THEN amount
                        WHEN pay_method = 'cash' AND transaction_type IN ('refund', 'expense') THEN -amount
                        ELSE 0 END), 0) AS expected_cash")
                    ->first()->expected_cash;
                $openRegister->update([
                    'status' => 'close',
                    'closed_at' => now()->format('Y-m-d H:i:s'),
                    'closing_amount' => $expectedCash,
                    'closing_note' => 'Auto-closed at scheduled time. Closing cash is an estimate, not a physical count.',
                ]);

                return true;
            });
            if (! $updated) {
                continue;
            }

            \Log::info("pos:autoCloseRegister — register #{$register->id} closed (user {$register->user_id}, business {$register->business_id})");
            $this->info("  Register #{$register->id} (user {$register->user_id}): closed ✓");
            $closed++;
        }

        $this->info("Done. Closed: {$closed} | Skipped (no sales): {$skipped}");
        return 0;
    }
}
