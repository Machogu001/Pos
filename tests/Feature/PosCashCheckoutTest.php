<?php

namespace Tests\Feature;

use App\Services\PosCashCheckout;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosCashCheckoutTest extends TestCase
{
    public function test_cash_and_split_payments_calculate_change_from_tendered_amounts(): void
    {
        session(['currency' => ['decimal_separator' => '.', 'thousand_separator' => ',']]);
        $checkout = app(PosCashCheckout::class);

        $this->assertSame('5.00', $checkout->change([['method' => 'cash', 'amount' => '30', 'cash_tendered' => '30']], 25, 'cash'));
        $this->assertSame('0.00', $checkout->change([
            ['method' => 'mpesa', 'amount' => '15'],
            ['method' => 'cash', 'amount' => '10', 'cash_tendered' => '10'],
        ], 25, 'cash'));
        $this->assertSame('5.00', $checkout->change([
            ['method' => 'card', 'amount' => '15'],
            ['method' => 'cash', 'amount' => '15', 'cash_tendered' => '15'],
        ], 25, 'cash'));
        $this->assertNull($checkout->change([['method' => 'card', 'amount' => '10']], 25, 'card'));
    }

    public function test_cash_requires_a_valid_tender_and_a_fully_paid_balance(): void
    {
        session(['currency' => ['decimal_separator' => '.', 'thousand_separator' => ',']]);
        $checkout = app(PosCashCheckout::class);
        foreach ([
            [[['method' => 'cash', 'amount' => '']], 25, 'cash', 'payment.cash_amount_required'],
            [[['method' => 'cash', 'amount' => '25']], 25, 'cash', 'payment.cash_amount_required'],
            [[['method' => 'cash', 'amount' => '25', 'cash_tendered' => '20']], 25, 'cash', 'payment.cash_amount_required'],
            [[['method' => 'cash', 'amount' => '0', 'cash_tendered' => '0']], 25, 'cash', 'payment.cash_amount_required'],
            [[['method' => 'cash', 'amount' => '5abc', 'cash_tendered' => '5abc']], 25, 'cash', 'payment.cash_amount_required'],
            [[['method' => 'cash', 'amount' => '5.00001', 'cash_tendered' => '5.00001']], 25, 'cash', 'payment.cash_amount_required'],
            [[['method' => 'cash', 'amount' => '5', 'cash_tendered' => '5'], ['method' => 'card', 'amount' => '19.99']], 25, 'cash', 'payment.cash_balance_required'],
            [[['method' => 'cash', 'amount' => '30', 'cash_tendered' => '30']], 25, 'card', 'payment.cash_change_only'],
        ] as [$payments, $total, $method, $message]) {
            try {
                $checkout->change($payments, $total, $method);
                $this->fail('Invalid cash payment was accepted.');
            } catch (ValidationException $exception) {
                $this->assertSame(__($message), $exception->errors()['payment'][0]);
            }
        }
    }

    public function test_retained_mpesa_excess_does_not_create_a_cash_payout(): void
    {
        $checkout = app(PosCashCheckout::class);
        $this->assertSame('0', $checkout->change([['method' => 'mpesa', 'amount' => '20']], 15, 'cash', true));
        $this->assertSame('1.00', $checkout->change([
            ['method' => 'mpesa', 'amount' => '20'],
            ['method' => 'cash', 'amount' => '1', 'cash_tendered' => '1'],
        ], 15, 'cash', true));
        $this->assertSame('5.00', $checkout->change([
            ['method' => 'mpesa', 'amount' => '10'],
            ['method' => 'cash', 'amount' => '10', 'cash_tendered' => '10'],
        ], 15, 'cash', true));
    }

    public function test_cash_amounts_use_the_business_currency_separators(): void
    {
        session(['currency' => ['decimal_separator' => ',', 'thousand_separator' => '.']]);
        $checkout = app(PosCashCheckout::class);
        $this->assertSame('50,50', $checkout->change([['method' => 'cash', 'amount' => '1.250,50', 'cash_tendered' => '1.250,50']], 1200, 'cash'));
    }

    public function test_cash_change_preserves_fractional_amounts_with_zero_decimal_display_settings(): void
    {
        session([
            'currency' => ['decimal_separator' => '.', 'thousand_separator' => ','],
            'business.currency_precision' => 0,
        ]);
        $this->assertSame('0.01', app(PosCashCheckout::class)->change([['method' => 'cash', 'amount' => '25.01', 'cash_tendered' => '25.01']], 25, 'cash'));
    }
}
