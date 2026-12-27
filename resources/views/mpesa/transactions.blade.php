@extends('layouts.app')
@section('title', __('payment.mpesa_transactions'))

@section('css')
<style>
    .mpesa-page { max-width: 1600px; margin: 0 auto; color: #233247; }
    .mpesa-heading { display: flex; align-items: center; gap: 14px; margin-bottom: 20px; }
    .mpesa-heading-icon, .mpesa-summary-icon { display: flex; align-items: center; justify-content: center; flex: 0 0 48px; width: 48px; height: 48px; border-radius: 14px; }
    .mpesa-heading-icon { background: #e5f5ec; color: #16834b; font-size: 21px; }
    .mpesa-heading h1 { margin: 0 0 4px; color: #172b4d; font-size: 25px; font-weight: 800; }
    .mpesa-heading p { margin: 0; color: #64748b; }
    .mpesa-card { margin-bottom: 18px; border: 1px solid #dfe7ed; border-radius: 14px; background: #fff; box-shadow: 0 5px 20px rgba(15, 23, 42, .05); }
    .mpesa-summary { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px 24px; padding: 21px 24px; border-color: #bde8cf; background: linear-gradient(110deg, #f1fbf5, #fff 75%); }
    .mpesa-summary-main { display: flex; align-items: center; gap: 14px; min-width: 0; }
    .mpesa-summary-icon { background: #d7f3e1; color: #16834b; font-size: 20px; }
    .mpesa-summary-label { display: block; color: #47715a; font-size: 12px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; }
    .mpesa-summary-value { display: block; margin-top: 3px; color: #155e37; font-size: 29px; font-weight: 800; line-height: 1.1; overflow-wrap: anywhere; }
    .mpesa-summary-detail { max-width: 360px; color: #526b5b; font-size: 13px; }
    .mpesa-summary-detail p { margin: 0 0 5px; }
    .mpesa-page summary { cursor: pointer; color: #247248; font-weight: 600; }
    .mpesa-page details p { margin: 7px 0 0; line-height: 1.45; }
    .mpesa-filter { padding: 21px 24px; }
    .mpesa-section-title { margin: 0; color: #172b4d; font-size: 17px; font-weight: 800; }
    .mpesa-section-subtitle { margin: 5px 0 0; color: #64748b; font-size: 13px; }
    .mpesa-filter-grid { display: grid; grid-template-columns: minmax(210px, 2fr) repeat(4, minmax(120px, 1fr)); gap: 14px; margin-top: 18px; }
    .mpesa-filter-grid .form-group { margin: 0; min-width: 0; }
    .mpesa-filter-grid label { display: block; margin-bottom: 6px; color: #475569; font-size: 12px; font-weight: 700; }
    .mpesa-filter-grid .form-control { height: 40px; border: 1px solid #d5dee7; border-radius: 8px; box-shadow: none; }
    .mpesa-filter-grid .form-control:focus { border-color: #23a35d; box-shadow: 0 0 0 3px rgba(35, 163, 93, .12); }
    .mpesa-filter-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 17px; }
    .mpesa-page .mpesa-btn { min-height: 38px; padding: 8px 15px; border-radius: 8px; font-weight: 700; }
    .mpesa-page .mpesa-btn-primary { border-color: #16834b; background: #16834b; color: #fff; }
    .mpesa-page .mpesa-btn-primary:hover, .mpesa-page .mpesa-btn-primary:focus { border-color: #116b3c; background: #116b3c; color: #fff; }
    .mpesa-filter-note { margin: 0 0 0 auto; color: #64748b; font-size: 12px; }
    .mpesa-cleanup { padding: 18px 24px; }
    .mpesa-cleanup summary { color: #172b4d; font-size: 15px; font-weight: 800; }
    .mpesa-cleanup-state { display: inline-block; margin-left: 8px; padding: 3px 8px; border-radius: 999px; background: #e3f7e9; color: #18713c; font-size: 11px; font-weight: 700; vertical-align: middle; }
    .mpesa-cleanup-state.is-off { background: #edf2f7; color: #526375; }
    .mpesa-cleanup-form { margin-top: 15px; }
    .mpesa-cleanup-form label { color: #475569; font-size: 13px; font-weight: 700; }
    .mpesa-cleanup-toggle { display: inline-flex; align-items: center; gap: 10px; cursor: pointer; }
    .mpesa-cleanup-toggle input { position: absolute; width: 44px; height: 24px; margin: 0; opacity: 0; cursor: pointer; }
    .mpesa-cleanup-switch { position: relative; flex: 0 0 44px; width: 44px; height: 24px; border-radius: 12px; background: #94a3b8; transition: background .2s; }
    .mpesa-cleanup-switch::after { position: absolute; top: 3px; left: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; content: ''; transition: transform .2s; }
    .mpesa-cleanup-toggle input:checked + .mpesa-cleanup-switch { background: #16834b; }
    .mpesa-cleanup-toggle input:checked + .mpesa-cleanup-switch::after { transform: translateX(20px); }
    .mpesa-cleanup-toggle input:focus + .mpesa-cleanup-switch { outline: 2px solid #16834b; outline-offset: 3px; }
    .mpesa-cleanup-period { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; margin-top: 12px; }
    .mpesa-cleanup-period .form-control { width: 140px; height: 40px; border-radius: 8px; }
    .mpesa-cleanup-help { max-width: 760px; color: #64748b; font-size: 12px; }
    .mpesa-transactions { overflow: hidden; }
    .mpesa-toolbar { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 21px 24px; }
    .mpesa-delete-tools { text-align: right; }
    .mpesa-delete-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 10px; }
    .mpesa-selection { color: #64748b; font-size: 12px; font-weight: 600; }
    .mpesa-page .mpesa-delete-button { border: 1px solid #f1b9b9; background: #fff; color: #b42318; }
    .mpesa-page .mpesa-delete-button:hover:not(:disabled), .mpesa-page .mpesa-delete-button:focus:not(:disabled) { background: #fff1f0; color: #912018; }
    .mpesa-page .mpesa-delete-button:disabled { border-color: #e2e8f0; background: #f8fafc; color: #94a3b8; opacity: 1; }
    .mpesa-delete-tools details { max-width: 380px; margin: 8px 0 0 auto; color: #64748b; font-size: 12px; }
    .mpesa-delete-tools summary { color: #64748b; }
    .mpesa-scroll-hint { display: none; }
    .mpesa-table-wrap { border-top: 1px solid #e8eef3; }
    .mpesa-table { width: 100%; margin: 0; }
    .mpesa-table > thead > tr > th { padding: 12px 16px; border-bottom: 1px solid #e1e9ef; background: #f8fafc; color: #64748b; font-size: 11px; font-weight: 800; letter-spacing: .035em; text-transform: uppercase; white-space: nowrap; }
    .mpesa-table > tbody > tr > td { padding: 14px 16px; border-top: 1px solid #edf2f6; vertical-align: middle; }
    .mpesa-table > tbody > tr:hover { background: #f8fbf9; }
    .mpesa-table .mpesa-nowrap { white-space: nowrap; }
    .mpesa-table .mpesa-amount { color: #172b4d; font-weight: 700; text-align: right; white-space: nowrap; }
    .mpesa-status { display: inline-block; padding: 4px 9px; border-radius: 999px; background: #edf2f7; color: #526375; font-size: 12px; font-weight: 700; white-space: nowrap; }
    .mpesa-status-paid, .mpesa-status-success { background: #e3f7e9; color: #18713c; }
    .mpesa-status-failed { background: #fff0ef; color: #b42318; }
    .mpesa-status-pending { background: #fff6df; color: #916408; }
    .mpesa-status-held { background: #e9f2ff; color: #235a9d; }
    .mpesa-result-desc { max-width: 240px; margin-top: 5px; color: #64748b; font-size: 12px; line-height: 1.4; }
    .mpesa-empty { padding: 35px 20px !important; color: #64748b; text-align: center; }
    .mpesa-pagination { padding: 0 24px; }
    @media (max-width: 1100px) { .mpesa-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 767px) {
        .mpesa-heading h1 { font-size: 21px; }
        .mpesa-summary, .mpesa-filter, .mpesa-toolbar, .mpesa-cleanup { padding: 18px; }
        .mpesa-summary-detail { max-width: none; }
        .mpesa-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .mpesa-filter-note { flex-basis: 100%; margin: 4px 0 0; }
        .mpesa-delete-tools { width: 100%; text-align: left; }
        .mpesa-delete-row { justify-content: flex-start; }
        .mpesa-delete-tools details { margin-left: 0; }
        .mpesa-scroll-hint { display: block; margin: 0; padding: 0 18px 10px; color: #64748b; font-size: 12px; }
        .mpesa-pagination { padding: 0 18px; }
    }
    @media (max-width: 420px) { .mpesa-filter-grid { grid-template-columns: 1fr; } }
</style>
@endsection

@section('content')
<section class="content mpesa-page">
    <header class="mpesa-heading">
        <span class="mpesa-heading-icon" aria-hidden="true"><i class="fas fa-mobile-alt"></i></span>
        <div>
            <h1>@lang('payment.mpesa_transactions')</h1>
            <p>@lang('payment.mpesa_transactions_description')</p>
        </div>
    </header>
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <div class="mpesa-card mpesa-summary">
        <div class="mpesa-summary-main">
            <span class="mpesa-summary-icon" aria-hidden="true"><i class="fas fa-check-circle"></i></span>
            <div>
                <span class="mpesa-summary-label">@lang('payment.mpesa_transactions_confirmed_total')</span>
                <strong class="mpesa-summary-value">{{ number_format((float) $confirmedTotal, 2) }}</strong>
            </div>
        </div>
        <div class="mpesa-summary-detail">
            <p>@lang('payment.mpesa_transactions_total_scope')</p>
            <details>
                <summary>@lang('payment.mpesa_transactions_total_details')</summary>
                <p>@lang('payment.mpesa_transactions_confirmed_total_help')</p>
            </details>
        </div>
    </div>
    <div class="mpesa-card mpesa-filter">
        <h2 class="mpesa-section-title">@lang('payment.mpesa_transactions_filters')</h2>
        <p class="mpesa-section-subtitle">@lang('payment.mpesa_transactions_filters_help')</p>
            <form method="get" action="{{ route('mpesa.transactions') }}">
                <div class="mpesa-filter-grid">
                    <div class="form-group">
                        <label for="mpesa-search">@lang('payment.mpesa_transactions_search')</label>
                        <input id="mpesa-search" class="form-control" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100">
                    </div>
                    <div class="form-group">
                        <label for="mpesa-status">@lang('messages.status')</label>
                        <select id="mpesa-status" class="form-control" name="status">
                            <option value="">@lang('payment.mpesa_transactions_all')</option>
                            @foreach (['paid', 'pending', 'failed', 'not_failed', 'held'] as $status)
                                <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>@lang('payment.mpesa_transactions_status_'.$status)</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="mpesa-location">@lang('messages.location')</label>
                        <select id="mpesa-location" class="form-control" name="location_id">
                            <option value="">@lang('payment.mpesa_transactions_all')</option>
                            @foreach ($locations as $location)
                                <option value="{{ $location->id }}" @selected((string) ($filters['location_id'] ?? '') === (string) $location->id)>{{ $location->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="mpesa-from">@lang('payment.mpesa_transactions_from')</label>
                        <input id="mpesa-from" type="text" class="form-control mpesa-date" name="from" value="{{ $filters['from'] ?? '' }}" placeholder="dd/mm/yyyy" autocomplete="off">
                    </div>
                    <div class="form-group">
                        <label for="mpesa-to">@lang('payment.mpesa_transactions_to')</label>
                        <input id="mpesa-to" type="text" class="form-control mpesa-date" name="to" value="{{ $filters['to'] ?? '' }}" placeholder="dd/mm/yyyy" autocomplete="off">
                    </div>
                </div>
                <div class="mpesa-filter-actions">
                    <button class="btn mpesa-btn mpesa-btn-primary" type="submit"><i class="fas fa-filter" aria-hidden="true"></i> @lang('payment.mpesa_transactions_filter')</button>
                    <a class="btn btn-default mpesa-btn" href="{{ route('mpesa.transactions') }}">@lang('payment.mpesa_transactions_clear')</a>
                    @if ($isAdmin)
                        <p class="mpesa-filter-note">@lang('payment.mpesa_transactions_unassigned_help')</p>
                    @endif
                </div>
            </form>
    </div>
    @if ($isAdmin && $cleanupSettings)
        @php
            $cleanupMinutes = (int) $cleanupSettings->mpesa_failed_cleanup_minutes;
            $cleanupUnit = $cleanupMinutes % 1440 === 0 ? 'days' : ($cleanupMinutes % 60 === 0 ? 'hours' : 'minutes');
            $cleanupAmount = intdiv($cleanupMinutes, ['days' => 1440, 'hours' => 60, 'minutes' => 1][$cleanupUnit]);
        @endphp
        <div class="mpesa-card mpesa-cleanup">
            <details @if($errors->has('retention_amount') || $errors->has('retention_unit') || $errors->has('cleanup_enabled')) open @endif>
                <summary>@lang('payment.mpesa_cleanup_title')
                    <span class="mpesa-cleanup-state {{ $cleanupSettings->mpesa_failed_cleanup_enabled ? '' : 'is-off' }}">
                        {{ $cleanupSettings->mpesa_failed_cleanup_enabled ? __('payment.mpesa_cleanup_on') : __('payment.mpesa_cleanup_off') }}
                    </span>
                </summary>
                <form class="mpesa-cleanup-form" method="post" action="{{ url('/mpesa/transactions/cleanup-settings').(request()->getQueryString() ? '?'.request()->getQueryString() : '') }}">
                    @csrf
                    <input type="hidden" name="cleanup_enabled" value="0">
                    <label class="mpesa-cleanup-toggle">
                        <input type="checkbox" role="switch" name="cleanup_enabled" value="1" @checked(old('cleanup_enabled', $cleanupSettings->mpesa_failed_cleanup_enabled))>
                        <span class="mpesa-cleanup-switch" aria-hidden="true"></span>
                        @lang('payment.mpesa_cleanup_enable')
                    </label>
                    <div class="mpesa-cleanup-period">
                        <div>
                            <label for="mpesa-retention-amount">@lang('payment.mpesa_cleanup_period')</label>
                            <input id="mpesa-retention-amount" class="form-control" type="number" name="retention_amount" min="1" step="1" value="{{ old('retention_amount', $cleanupAmount) }}" required>
                        </div>
                        <div>
                            <label for="mpesa-retention-unit">@lang('payment.mpesa_cleanup_unit')</label>
                            <select id="mpesa-retention-unit" class="form-control" name="retention_unit">
                                @foreach (['minutes', 'hours', 'days'] as $unit)
                                    <option value="{{ $unit }}" @selected(old('retention_unit', $cleanupUnit) === $unit)>@lang('payment.mpesa_cleanup_'.$unit)</option>
                                @endforeach
                            </select>
                        </div>
                        <button class="btn mpesa-btn mpesa-btn-primary" type="submit">@lang('payment.mpesa_cleanup_save')</button>
                    </div>
                    <p class="mpesa-cleanup-help">@lang('payment.mpesa_cleanup_help')</p>
                </form>
            </details>
        </div>
    @endif
    <div class="mpesa-card mpesa-transactions">
        <div class="mpesa-toolbar">
            <div>
                <h2 class="mpesa-section-title">@lang('payment.mpesa_transactions')</h2>
                <p class="mpesa-section-subtitle">@lang('payment.mpesa_transactions_list_help')</p>
            </div>
            @if ($canDelete)
                <div class="mpesa-delete-tools">
                    <div class="mpesa-delete-row">
                        <span id="mpesa-selection-count" class="mpesa-selection" aria-live="polite" data-template="{{ __('payment.mpesa_transactions_selected') }}">{{ __('payment.mpesa_transactions_selected', ['count' => 0]) }}</span>
                        <form id="mpesa-delete-form" method="post" action="{{ url('/mpesa/transactions/failed').(request()->getQueryString() ? '?'.request()->getQueryString() : '') }}"
                            data-confirm="{{ __('payment.mpesa_transactions_delete_confirm') }}">
                            @csrf
                            @method('DELETE')
                            <button id="mpesa-delete-selected" type="submit" class="btn mpesa-btn mpesa-delete-button" disabled><i class="fas fa-trash-alt" aria-hidden="true"></i> @lang('payment.mpesa_transactions_delete_selected')</button>
                        </form>
                    </div>
                    <details>
                        <summary>@lang('payment.mpesa_transactions_delete_details')</summary>
                        <p>@lang('payment.mpesa_transactions_delete_help')</p>
                    </details>
                </div>
            @endif
        </div>
            <p class="mpesa-scroll-hint">@lang('payment.mpesa_transactions_scroll_hint') <i class="fas fa-arrow-right" aria-hidden="true"></i></p>
            <div class="table-responsive mpesa-table-wrap">
                <table class="table mpesa-table">
                    <thead>
                        <tr>
                            @if ($canDelete)
                                <th><input type="checkbox" id="mpesa-select-all" aria-label="{{ __('payment.mpesa_transactions_select_all') }}"></th>
                            @endif
                            <th>@lang('messages.date')</th><th>@lang('messages.location')</th>
                            <th>@lang('payment.mpesa_transactions_type')</th><th>@lang('payment.mpesa_transactions_payer')</th>
                            <th>@lang('payment.mpesa_phone')</th><th>@lang('payment.mpesa_transactions_amount')</th>
                            <th>@lang('payment.mpesa_receipt')</th><th>@lang('messages.status')</th>
                            <th>@lang('payment.mpesa_transactions_sale')</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($transactions as $transaction)
                            <tr>
                                @if ($canDelete)
                                    <td>
                                        @if ($transaction->record_kind === 'payment' && $transaction->source === 'stk' && strtolower($transaction->status ?? '') === 'failed'
                                            && ($transaction->receipt === null || $transaction->receipt === '')
                                            && $transaction->paid_at === null && $transaction->sale_id === null
                                            && $transaction->consumed_at === null && $transaction->subscription_id === null)
                                            <input type="checkbox" class="mpesa-delete-item" form="mpesa-delete-form" name="ids[]"
                                                value="{{ $transaction->id }}" aria-label="{{ __('payment.mpesa_transactions_select_one') }}">
                                        @endif
                                    </td>
                                @endif
                                <td class="mpesa-nowrap">{{ \Carbon\Carbon::parse($transaction->created_at)->format('d/m/Y H:i:s') }}</td>
                                <td>{{ $transaction->location_name ?: __('payment.mpesa_transactions_unassigned') }}</td>
                                <td>{{ strtoupper($transaction->source) }} / {{ ucfirst($transaction->payment_type ?: '—') }}</td>
                                <td>{{ $transaction->payer_name ?: '—' }}</td>
                                <td class="mpesa-nowrap">{{ $transaction->phone_number ?: '—' }}</td>
                                <td class="mpesa-amount">{{ number_format((float) $transaction->amount, 2) }}</td>
                                <td class="mpesa-nowrap">{{ $transaction->receipt ?: '—' }}</td>
                                <td>
                                    @php $statusClass = strtolower($transaction->status ?? ''); @endphp
                                    <span class="mpesa-status {{ in_array($statusClass, ['paid', 'success', 'failed', 'pending', 'held'], true) ? 'mpesa-status-'.$statusClass : '' }}">{{ ucfirst($transaction->status ?: '—') }}</span>
                                    @if ($transaction->result_desc)
                                        <div class="mpesa-result-desc">{{ $transaction->result_desc }}</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($transaction->sale_id)
                                        {{ $transaction->invoice_no ?: '#'.$transaction->sale_id }}
                                    @elseif (in_array(strtolower($transaction->status ?? ''), ['paid', 'success'], true))
                                        @lang('payment.mpesa_transactions_not_linked')
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $canDelete ? 10 : 9 }}" class="mpesa-empty">@lang('payment.mpesa_transactions_empty')</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mpesa-pagination">{{ $transactions->links() }}</div>
    </div>
</section>
@endsection

@section('javascript')
<script>
document.addEventListener('DOMContentLoaded', function () {
    $('.mpesa-date').datepicker({ format: 'dd/mm/yyyy', autoclose: true, todayHighlight: true });
    const selectAll = document.getElementById('mpesa-select-all');
    const deleteButton = document.getElementById('mpesa-delete-selected');
    const form = document.getElementById('mpesa-delete-form');
    const selectionCount = document.getElementById('mpesa-selection-count');
    const items = Array.from(document.querySelectorAll('.mpesa-delete-item'));
    if (!selectAll || !deleteButton || !form) return;
    function updateSelection() {
        const selected = items.filter(item => item.checked).length;
        if (selectionCount) selectionCount.textContent = selectionCount.dataset.template.replace(':count', selected);
        deleteButton.disabled = selected === 0;
        selectAll.disabled = items.length === 0;
        selectAll.checked = items.length > 0 && selected === items.length;
        selectAll.indeterminate = selected > 0 && selected < items.length;
    }
    selectAll.addEventListener('change', function () {
        items.forEach(item => { item.checked = selectAll.checked; });
        updateSelection();
    });
    items.forEach(item => item.addEventListener('change', updateSelection));
    updateSelection();

    form.addEventListener('submit', function (event) {
        if (form.dataset.confirmed === 'true') return;
        event.preventDefault();
        event.stopPropagation();
        if (form.dataset.confirming) return;
        if (!window.Swal || typeof window.Swal.fire !== 'function') {
            console.error('Unable to show the M-Pesa deletion confirmation.');
            if (window.toastr) toastr.error(@json(__('payment.request_failed')));
            return;
        }
        form.dataset.confirming = 'true';
        window.Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'warning',
            title: form.dataset.confirm,
            showCancelButton: true,
            confirmButtonText: @json(__('messages.yes')),
            cancelButtonText: @json(__('messages.cancel')),
            timer: 15000,
            timerProgressBar: true,
            topLayer: typeof HTMLElement.prototype.showPopover === 'function'
        }).then(function (result) {
            delete form.dataset.confirming;
            if (!result.isConfirmed) return;
            form.dataset.confirmed = 'true';
            try {
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(deleteButton);
                } else {
                    deleteButton.click();
                }
            } finally {
                delete form.dataset.confirmed;
            }
        }, function (error) {
            delete form.dataset.confirming;
            console.error('Unable to show the M-Pesa deletion confirmation.', error);
            if (window.toastr) toastr.error(@json(__('payment.request_failed')));
        });
    });
});
</script>
@endsection
