<?php

namespace Tests\Feature;

use App\AccountTransaction;
use App\TransactionPayment;
use Tests\TestCase;

class SalePaymentAccountingTest extends TestCase
{
    public function test_cash_change_reverses_the_payment_accounting_entries(): void
    {
        config(['constants.default_account_mappings.accounts_receivable' => 38]);
        $method = new \ReflectionMethod(AccountTransaction::class, 'buildPaymentEntries');

        foreach ([false, true] as $isReturn) {
            $payment = new TransactionPayment([
                'method' => 'cash', 'amount' => 125, 'is_return' => $isReturn,
            ]);
            $payment->setRelation('transaction', null);
            $entries = $method->invoke(null, $payment, 'sell', 27);

            $this->assertSame([
                ['account_id' => 27, 'type' => $isReturn ? 'credit' : 'debit', 'note' => 'sell_payment_account', 'amount' => 125.0],
                ['account_id' => 38, 'type' => $isReturn ? 'debit' : 'credit', 'note' => 'sell_payment_receivable', 'amount' => 125.0],
            ], $entries);
        }
    }
}
