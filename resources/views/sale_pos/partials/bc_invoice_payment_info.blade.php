@if($transaction->usesBusinessCentralPayments())
    <div class="alert alert-info">
        <strong>Business Central invoice settlement</strong>
        @if($transaction->businessCentralSaleMapping?->last_error)
            <div class="text-danger"><strong>{{ $transaction->businessCentralSaleMapping->last_error }}</strong></div>
        @endif
        @if($transaction->bc_invoice_payment_synced_at)
            <div>Status: {{ __('lang_v1.' . $transaction->businessCentralPaymentStatus()) }}</div>
            <div>{{ __('sale.total_remaining') }}:
                <span class="display_currency" data-currency_symbol="true">{{ $transaction->bc_invoice_remaining_amount }}</span>
            </div>
            <div>Ledger invoice: {{ $transaction->bc_invoice_open ? 'Open' : 'Closed' }}.
                Last checked: {{ @format_datetime($transaction->bc_invoice_payment_synced_at) }}.</div>
        @else
            <div>Awaiting the BC customer ledger balance. This invoice is not confirmed paid.</div>
        @endif
        <div>BC settlements are not over-the-counter POS receipts. Any payment history below is local history, not confirmation of BC settlement.</div>
    </div>
@endif
