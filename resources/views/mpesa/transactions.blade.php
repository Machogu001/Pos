@extends('layouts.app')
@section('title', __('payment.mpesa_transactions'))

@section('css')
<style>
    .mpesa-page { max-width: 1600px; margin: 0 auto; color: #233247; }
    .mpesa-overview { position: sticky; top: 0; z-index: 20; display: grid; grid-template-columns: minmax(200px, 1fr) minmax(250px, 1fr) auto; align-items: center; gap: 16px 24px; margin-bottom: 18px; padding: 16px 20px; border: 1px solid #cbe8d6; border-radius: 14px; background: #fff; box-shadow: 0 6px 22px rgba(15, 43, 32, .12); }
    .mpesa-heading { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .mpesa-heading-icon, .mpesa-summary-icon { display: flex; align-items: center; justify-content: center; flex: 0 0 42px; width: 42px; height: 42px; border-radius: 12px; }
    .mpesa-heading-icon { background: #e5f5ec; color: #16834b; font-size: 19px; }
    .mpesa-heading h1 { margin: 0; color: #124d38; font-size: 20px; font-weight: 800; }
    .mpesa-title-with-help { display: flex; align-items: center; gap: 6px; min-width: 0; }
    .mpesa-help { position: relative; flex: 0 0 auto; }
    .mpesa-page .mpesa-help summary { display: flex; align-items: center; justify-content: center; width: 26px; height: 26px; border-radius: 50%; color: #47715a; font-size: 14px; list-style: none; }
    .mpesa-help summary::-webkit-details-marker { display: none; }
    .mpesa-help summary:hover, .mpesa-help summary:focus { background: #e3f7e9; outline: 2px solid #16834b; outline-offset: 1px; }
    .mpesa-page .mpesa-help p { position: absolute; z-index: 4; top: 100%; left: 0; width: min(320px, calc(100vw - 68px)); margin: 8px 0 0; padding: 12px 14px; border: 1px solid #d5e0dc; border-radius: 10px; background: #fff; box-shadow: 0 6px 20px rgba(15, 43, 32, .15); color: #475569; font-size: 12px; line-height: 1.45; }
    .mpesa-help-paragraph { display: block; margin-top: 8px; }
    .mpesa-card { margin-bottom: 18px; border: 1px solid #e0e9e5; border-radius: 16px; background: #fff; box-shadow: 0 6px 22px rgba(15, 43, 32, .06); }
    .mpesa-summary { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; min-width: 0; padding-left: 20px; border-left: 1px solid #dfece4; }
    .mpesa-summary-main { display: flex; align-items: center; gap: 10px; min-width: 0; }
    .mpesa-summary-icon { background: #e5f5ec; color: #16834b; font-size: 18px; }
    .mpesa-summary-label { display: block; color: #47715a; font-size: 12px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; }
    .mpesa-summary-value { display: block; margin-top: 3px; color: #155e37; font-size: 23px; font-weight: 800; line-height: 1.1; overflow-wrap: anywhere; }
    .mpesa-summary-detail { color: #526b5b; font-size: 12px; }
    .mpesa-summary-detail p { margin: 0 0 5px; }
    .mpesa-summary-detail details { position: relative; }
    .mpesa-page .mpesa-summary-detail details p, .mpesa-page .mpesa-delete-tools details p { position: absolute; z-index: 2; top: 100%; right: 0; width: min(320px, calc(100vw - 48px)); margin: 8px 0 0; padding: 12px 14px; border: 1px solid #d5e0dc; border-radius: 10px; background: #fff; box-shadow: 0 6px 20px rgba(15, 43, 32, .15); }
    .mpesa-page summary { cursor: pointer; color: #247248; font-weight: 600; }
    .mpesa-page details > p { margin: 7px 0 0; line-height: 1.45; }
    .mpesa-filter-area { position: relative; }
    .mpesa-filter { padding: 23px 26px; border-bottom: 1px solid #e3ebe7; }
    .mpesa-filter-info { position: static; }
    .mpesa-page .mpesa-filter-info summary { position: absolute; z-index: 3; top: 20px; right: 60px; }
    .mpesa-page .mpesa-filter-info p { top: 53px; right: 26px; left: auto; }
    .mpesa-filter-summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; list-style: none; }
    .mpesa-filter-summary::-webkit-details-marker { display: none; }
    .mpesa-filter-summary:focus-visible { outline: 2px solid #16834b; outline-offset: 4px; border-radius: 4px; }
    .mpesa-filter-chevron { color: #47715a; transition: transform .2s; }
    .mpesa-filter[open] .mpesa-filter-chevron { transform: rotate(180deg); }
    .mpesa-section-title { margin: 0; color: #172b4d; font-size: 17px; font-weight: 800; }
    .mpesa-filter-grid { display: grid; grid-template-columns: minmax(210px, 2fr) repeat(4, minmax(120px, 1fr)); gap: 14px; margin-top: 18px; }
    .mpesa-filter-grid .form-group { margin: 0; min-width: 0; }
    .mpesa-filter-grid label { display: block; margin-bottom: 6px; color: #475569; font-size: 12px; font-weight: 700; }
    .mpesa-filter-grid .form-control { height: 42px; border: 1px solid #d5e0dc; border-radius: 9px; background-color: #fff; color: #233247; box-shadow: none; }
    .mpesa-filter-grid select option, .mpesa-cleanup-period select option { background: #fff; color: #233247; }
    .mpesa-filter-grid .form-control:focus { border-color: #23a35d; box-shadow: 0 0 0 3px rgba(35, 163, 93, .12); }
    .mpesa-date-feedback { grid-column: 4 / -1; margin: -6px 0 0; color: #b42318; font-size: 12px; line-height: 1.5; }
    .mpesa-date-feedback:empty { display: none; }
    .mpesa-filter-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 17px; }
    .mpesa-filter-feedback { flex-basis: 100%; margin: 0; color: #64748b; font-size: 12px; line-height: 1.5; }
    .mpesa-filter-feedback:empty { display: none; }
    .mpesa-filter-feedback.is-error { color: #b42318; }
    .mpesa-page .mpesa-btn { min-height: 38px; padding: 8px 15px; border-radius: 8px; font-weight: 700; }
    .mpesa-page .mpesa-btn-primary { border-color: #16834b; background: #16834b; color: #fff; }
    .mpesa-page .mpesa-btn-primary:hover, .mpesa-page .mpesa-btn-primary:focus { border-color: #116b3c; background: #116b3c; color: #fff; }
    .mpesa-cleanup { position: relative; min-width: 0; }
    .mpesa-cleanup summary { color: #172b4d; font-size: 13px; font-weight: 800; }
    .mpesa-cleanup-state { display: inline-block; margin-left: 8px; padding: 3px 8px; border-radius: 999px; background: #e3f7e9; color: #18713c; font-size: 11px; font-weight: 700; vertical-align: middle; }
    .mpesa-cleanup-state.is-off { background: #edf2f7; color: #526375; }
    .mpesa-cleanup-form { position: absolute; z-index: 3; top: 100%; right: 0; width: min(440px, calc(100vw - 48px)); max-height: 60vh; overflow-y: auto; margin-top: 10px; padding: 18px; border: 1px solid #d5e0dc; border-radius: 12px; background: #fff; box-shadow: 0 6px 20px rgba(15, 43, 32, .15); }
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
    .mpesa-cleanup-info { display: inline-block; margin-left: 6px; vertical-align: middle; }
    .mpesa-cleanup .mpesa-cleanup-info summary { display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 26px; border-radius: 50%; color: #47715a; font-size: 15px; list-style: none; }
    .mpesa-cleanup-info summary::-webkit-details-marker { display: none; }
    .mpesa-cleanup-info summary:hover, .mpesa-cleanup-info summary:focus { background: #e3f7e9; outline: 2px solid #16834b; outline-offset: 1px; }
    .mpesa-page .mpesa-cleanup-info p { position: absolute; z-index: 3; top: auto; right: 12px; left: 12px; margin: 8px 0 0; padding: 12px 14px; border: 1px solid #d5e0dc; border-radius: 10px; background: #fff; box-shadow: 0 6px 20px rgba(15, 43, 32, .15); color: #475569; font-size: 12px; line-height: 1.5; }
    .mpesa-toolbar { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 23px 26px; }
    .mpesa-toolbar > .mpesa-title-with-help { position: relative; }
    .mpesa-toolbar > .mpesa-title-with-help .mpesa-help { position: static; }
    .mpesa-toolbar-actions { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: flex-end; gap: 12px; }
    .mpesa-export-tools { display: flex; flex-wrap: wrap; gap: 8px; }
    .mpesa-export-link[aria-disabled="true"] { pointer-events: none; opacity: .5; }
    .mpesa-delete-tools { text-align: right; }
    .mpesa-delete-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 10px; }
    .mpesa-selection { color: #64748b; font-size: 12px; font-weight: 600; }
    .mpesa-page .mpesa-delete-button { border: 1px solid #f1b9b9; background: #fff; color: #b42318; }
    .mpesa-page .mpesa-delete-button:hover:not(:disabled), .mpesa-page .mpesa-delete-button:focus:not(:disabled) { background: #fff1f0; color: #912018; }
    .mpesa-page .mpesa-delete-button:disabled { border-color: #e2e8f0; background: #f8fafc; color: #94a3b8; opacity: 1; }
    .mpesa-delete-tools details { position: relative; max-width: 380px; margin: 8px 0 0 auto; color: #64748b; font-size: 12px; }
    .mpesa-delete-tools summary { color: #247248; }
    .mpesa-scroll-hint { display: none; }
    .mpesa-table-wrap { max-height: clamp(280px, 60vh, 640px); overflow: auto; border-top: 1px solid #e3ebe7; }
    .mpesa-table-wrap:focus { outline: 2px solid #16834b; outline-offset: -2px; }
    .mpesa-table { width: 100%; margin: 0; border-collapse: separate; border-spacing: 0; }
    .mpesa-table > thead > tr > th { position: sticky; top: 0; z-index: 1; padding: 14px 16px; border-bottom: 1px solid #dce8e1; background: #f1f7f3; color: #466354; font-size: 11px; font-weight: 800; letter-spacing: .035em; text-transform: uppercase; white-space: nowrap; }
    .mpesa-table > tbody > tr > td { padding: 15px 16px; border-top: 1px solid #edf2ef; vertical-align: middle; }
    .mpesa-table > tbody > tr:hover { background: #f8fbf9; }
    .mpesa-table .mpesa-nowrap { white-space: nowrap; }
    .mpesa-table .mpesa-amount { color: #172b4d; font-weight: 700; text-align: right; white-space: nowrap; }
    .mpesa-status { display: inline-block; padding: 4px 9px; border-radius: 999px; background: #edf2f7; color: #526375; font-size: 12px; font-weight: 700; white-space: nowrap; }
    .mpesa-status-paid, .mpesa-status-success { background: #e3f7e9; color: #18713c; }
    .mpesa-status-failed { background: #fff0ef; color: #b42318; }
    .mpesa-status-pending { background: #fff6df; color: #916408; }
    .mpesa-status-held { background: #e9f2ff; color: #235a9d; }
    .mpesa-result-desc { max-width: 240px; margin-top: 5px; color: #64748b; font-size: 12px; line-height: 1.4; }
    .mpesa-empty { padding: 48px 20px !important; color: #64748b; text-align: center; }
    .mpesa-empty-icon { display: flex; align-items: center; justify-content: center; width: 46px; height: 46px; margin: 0 auto 12px; border-radius: 14px; background: #eff7f1; color: #4a8b62; font-size: 18px; }
    .mpesa-pagination { padding: 0 24px; }
    @media (max-width: 1100px) {
        .mpesa-overview { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
        .mpesa-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .mpesa-date-feedback { grid-column: 1 / 3; }
    }
    @media (max-width: 767px) {
        .mpesa-overview { grid-template-columns: 1fr; gap: 10px; padding: 12px 14px; }
        .mpesa-heading h1 { font-size: 17px; }
        .mpesa-heading .mpesa-help { position: static; }
        .mpesa-page .mpesa-heading .mpesa-help p { right: 14px; left: 14px; width: auto; }
        .mpesa-heading-icon, .mpesa-summary-icon { flex-basis: 34px; width: 34px; height: 34px; font-size: 15px; }
        .mpesa-summary { padding: 0; border: 0; }
        .mpesa-summary-value { font-size: 19px; }
        .mpesa-summary-detail details { position: static; }
        .mpesa-page .mpesa-summary-detail details p { right: 14px; left: 14px; width: auto; }
        .mpesa-cleanup-form { right: auto; left: 0; }
        .mpesa-filter, .mpesa-toolbar { padding: 18px; }
        .mpesa-page .mpesa-filter-info summary { top: 15px; right: 52px; }
        .mpesa-page .mpesa-filter-info p { top: 48px; right: 18px; }
        .mpesa-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .mpesa-date-feedback { grid-column: 1 / -1; }
        .mpesa-delete-tools { width: 100%; text-align: left; }
        .mpesa-toolbar-actions { justify-content: flex-start; }
        .mpesa-delete-row { justify-content: flex-start; }
        .mpesa-delete-tools details { margin-left: 0; }
        .mpesa-page .mpesa-delete-tools details p { right: auto; left: 0; width: min(320px, 100%); }
        .mpesa-scroll-hint { display: block; margin: 0; padding: 0 18px 10px; color: #64748b; font-size: 12px; }
        .mpesa-pagination { padding: 0 18px; }
    }
    @media (max-width: 420px) { .mpesa-filter-grid { grid-template-columns: 1fr; } }
    @media (max-height: 550px) {
        .mpesa-cleanup-form { position: fixed; top: 10vh; right: 12px; left: 12px; width: auto; max-height: 80vh; margin: 0; }
    }
</style>
@endsection

@section('content')
<section class="content mpesa-page">
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <div class="mpesa-overview">
    <header class="mpesa-heading">
        <span class="mpesa-heading-icon" aria-hidden="true"><i class="fas fa-mobile-alt"></i></span>
        <div class="mpesa-title-with-help">
            <h1>@lang('payment.mpesa_transactions')</h1>
            <details class="mpesa-help">
                <summary aria-label="{{ __('payment.mpesa_transactions_page_info') }}"><i class="fas fa-info-circle" aria-hidden="true"></i></summary>
                <p>@lang('payment.mpesa_transactions_description')</p>
            </details>
        </div>
    </header>
    <div class="mpesa-summary">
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
    @if ($isAdmin && $cleanupSettings)
        @php
            $cleanupMinutes = (int) $cleanupSettings->mpesa_failed_cleanup_minutes;
            $cleanupUnit = $cleanupMinutes % 1440 === 0 ? 'days' : ($cleanupMinutes % 60 === 0 ? 'hours' : 'minutes');
            $cleanupAmount = intdiv($cleanupMinutes, ['days' => 1440, 'hours' => 60, 'minutes' => 1][$cleanupUnit]);
        @endphp
        <div class="mpesa-cleanup">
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
                    <details class="mpesa-cleanup-info">
                        <summary aria-label="{{ __('payment.mpesa_cleanup_info') }}"><i class="fas fa-info-circle" aria-hidden="true"></i></summary>
                        <p>@lang('payment.mpesa_cleanup_help')</p>
                    </details>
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
                        <button class="btn btn-default mpesa-btn mpesa-cleanup-close" type="button">@lang('messages.close')</button>
                    </div>
                </form>
            </details>
        </div>
    @endif
    </div>
    <div class="mpesa-card">
    <div class="mpesa-filter-area">
    <details class="mpesa-filter">
        <summary class="mpesa-filter-summary">
            <h2 class="mpesa-section-title">@lang('payment.mpesa_transactions_filters')</h2>
            <i class="fas fa-chevron-down mpesa-filter-chevron" aria-hidden="true"></i>
        </summary>
            <form id="mpesa-filter-form" method="get" action="{{ route('mpesa.transactions') }}">
                <div class="mpesa-filter-grid">
                    <div class="form-group">
                        <label for="mpesa-search">@lang('payment.mpesa_transactions_search')</label>
                        <input id="mpesa-search" class="form-control" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100" aria-describedby="mpesa-filter-help">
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
                        <input id="mpesa-from" type="text" class="form-control mpesa-date" name="from" value="{{ $filters['from'] ?? '' }}" placeholder="dd/mm/yyyy" autocomplete="off" aria-describedby="mpesa-date-feedback">
                    </div>
                    <div class="form-group">
                        <label for="mpesa-to">@lang('payment.mpesa_transactions_to')</label>
                        <input id="mpesa-to" type="text" class="form-control mpesa-date" name="to" value="{{ $filters['to'] ?? '' }}" placeholder="dd/mm/yyyy" autocomplete="off" aria-describedby="mpesa-date-feedback">
                    </div>
                    <p id="mpesa-date-feedback" class="mpesa-date-feedback" role="status" aria-live="polite"></p>
                </div>
                <div class="mpesa-filter-actions">
                    <button class="btn mpesa-btn mpesa-btn-primary" type="submit"><i class="fas fa-filter" aria-hidden="true"></i> @lang('payment.mpesa_transactions_filter')</button>
                    <a class="btn btn-default mpesa-btn" href="{{ route('mpesa.transactions') }}">@lang('payment.mpesa_transactions_clear')</a>
                    <p id="mpesa-filter-feedback" class="mpesa-filter-feedback" role="status" aria-live="polite"></p>
                </div>
            </form>
    </details>
    <details class="mpesa-help mpesa-filter-info">
        <summary aria-label="{{ __('payment.mpesa_transactions_filters_info') }}"><i class="fas fa-info-circle" aria-hidden="true"></i></summary>
        <p>
            @lang('payment.mpesa_transactions_filters_help')
            @if ($isAdmin)
                <span class="mpesa-help-paragraph">@lang('payment.mpesa_transactions_unassigned_help')</span>
            @endif
            <span id="mpesa-filter-help" class="mpesa-help-paragraph">@lang('payment.mpesa_transactions_auto_filter_help')</span>
        </p>
    </details>
    </div>
    <div class="mpesa-transactions">
        <div class="mpesa-toolbar">
            <div class="mpesa-title-with-help">
                <h2 class="mpesa-section-title">@lang('payment.mpesa_transactions')</h2>
                <details class="mpesa-help">
                    <summary aria-label="{{ __('payment.mpesa_transactions_list_info') }}"><i class="fas fa-info-circle" aria-hidden="true"></i></summary>
                    <p>@lang('payment.mpesa_transactions_list_help')</p>
                </details>
            </div>
            <div class="mpesa-toolbar-actions">
            @php
                $exportFilters = array_merge(\Illuminate\Support\Arr::only($filters, ['search', 'status', 'location_id']), [
                    'from' => $filters['from'] ?? '',
                    'to' => $filters['to'] ?? '',
                ]);
            @endphp
            <div class="mpesa-export-tools">
                <a class="btn btn-default mpesa-btn mpesa-export-link" href="{{ route('mpesa.transactions', array_merge($exportFilters, ['export' => 'xlsx'])) }}"><i class="fas fa-file-excel" aria-hidden="true"></i> @lang('payment.mpesa_transactions_export_excel')</a>
                <a class="btn btn-default mpesa-btn mpesa-export-link" href="{{ route('mpesa.transactions', array_merge($exportFilters, ['export' => 'pdf'])) }}"><i class="fas fa-file-pdf" aria-hidden="true"></i> @lang('payment.mpesa_transactions_export_pdf')</a>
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
        </div>
            <p class="mpesa-scroll-hint">@lang('payment.mpesa_transactions_scroll_hint') <i class="fas fa-arrow-right" aria-hidden="true"></i></p>
            <div class="table-responsive mpesa-table-wrap" role="region" aria-label="{{ __('payment.mpesa_transactions') }}" tabindex="0">
                <table class="table mpesa-table">
                    <thead>
                        <tr>
                            @if ($canDelete)
                                <th scope="col"><input type="checkbox" id="mpesa-select-all" aria-label="{{ __('payment.mpesa_transactions_select_all') }}"></th>
                            @endif
                            <th scope="col">@lang('messages.date')</th><th scope="col">@lang('messages.location')</th>
                            <th scope="col">@lang('payment.mpesa_transactions_type')</th><th scope="col">@lang('payment.mpesa_transactions_payer')</th>
                            <th scope="col">@lang('payment.mpesa_phone')</th><th scope="col">@lang('payment.mpesa_transactions_amount')</th>
                            <th scope="col">@lang('payment.mpesa_receipt')</th><th scope="col">@lang('messages.status')</th>
                            <th scope="col">@lang('payment.mpesa_transactions_sale')</th>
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
                            <tr><td colspan="{{ $canDelete ? 10 : 9 }}" class="mpesa-empty"><span class="mpesa-empty-icon" aria-hidden="true"><i class="fas fa-receipt"></i></span>@lang('payment.mpesa_transactions_empty')</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mpesa-pagination">{{ $transactions->links() }}</div>
    </div>
    </div>
</section>
@endsection

@section('javascript')
<script>
document.addEventListener('DOMContentLoaded', function () {
    $('.mpesa-date').datepicker({ format: 'dd/mm/yyyy', autoclose: true, todayHighlight: true });
    const cleanupClose = document.querySelector('.mpesa-cleanup-close');
    if (cleanupClose) {
        cleanupClose.addEventListener('click', function () {
            cleanupClose.closest('.mpesa-cleanup > details').open = false;
        });
    }
    const filterForm = document.getElementById('mpesa-filter-form');
    const search = document.getElementById('mpesa-search');
    const feedback = document.getElementById('mpesa-filter-feedback');
    const dateFeedback = document.getElementById('mpesa-date-feedback');
    let filterTimer;
    let filterRequest;
    let filterVersion = 0;
    let appliedQuery = new URLSearchParams(new FormData(filterForm)).toString();

    function showFilterFeedback(message, isError) {
        feedback.textContent = message;
        feedback.classList.toggle('is-error', !!isError);
    }

    function setExportsAvailable(available) {
        document.querySelectorAll('.mpesa-export-link').forEach(function (link) {
            link.setAttribute('aria-disabled', String(!available));
            link.tabIndex = available ? 0 : -1;
        });
    }
    document.addEventListener('click', function (event) {
        if (event.target.closest('.mpesa-export-link[aria-disabled="true"]')) event.preventDefault();
    });

    function parseFilterDate(value) {
        if (!value) return null;
        const parts = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(value);
        if (!parts) return NaN;
        const day = Number(parts[1]), month = Number(parts[2]), year = Number(parts[3]);
        const date = new Date(0);
        date.setUTCHours(0, 0, 0, 0);
        date.setUTCFullYear(year, month - 1, day);
        if (year < 1 || date.getUTCFullYear() !== year || date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return NaN;
        return date.getTime();
    }

    function scheduleFilter(delay) {
        setExportsAvailable(false);
        const version = ++filterVersion;
        clearTimeout(filterTimer);
        if (filterRequest) {
            filterRequest.abort();
            filterRequest = null;
        }
        const from = parseFilterDate(filterForm.elements.from.value.trim());
        const to = parseFilterDate(filterForm.elements.to.value.trim());
        const invalidRange = from !== null && to !== null && from > to;
        const invalidFrom = Number.isNaN(from) || invalidRange;
        const invalidTo = Number.isNaN(to) || invalidRange;
        filterForm.elements.from.setAttribute('aria-invalid', String(invalidFrom));
        filterForm.elements.to.setAttribute('aria-invalid', String(invalidTo));
        if (invalidFrom || invalidTo) {
            dateFeedback.textContent = @json(__('payment.mpesa_transactions_filter_invalid_dates'));
            showFilterFeedback('', false);
            return;
        }
        dateFeedback.textContent = '';

        const params = new URLSearchParams(new FormData(filterForm));
        const term = search.value.trim();
        params.set('search', Array.from(term).length >= 4 ? term : '');
        const query = params.toString();
        if (query === appliedQuery) {
            setExportsAvailable(true);
            showFilterFeedback('', false);
            return;
        }
        filterTimer = setTimeout(function () {
            const url = new URL(filterForm.action, window.location.href);
            url.search = query;
            filterRequest = new AbortController();
            showFilterFeedback(@json(__('payment.mpesa_transactions_filtering')), false);
            fetch(url.toString(), {
                headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                signal: filterRequest.signal
            }).then(function (response) {
                if (!response.ok) throw new Error('M-Pesa filters returned HTTP ' + response.status);
                return response.text();
            }).then(function (html) {
                if (version !== filterVersion) return;
                const next = new DOMParser().parseFromString(html, 'text/html');
                const summary = next.querySelector('.mpesa-summary');
                const transactions = next.querySelector('.mpesa-transactions');
                if (!summary || !transactions) throw new Error('M-Pesa filter response is missing transaction content');
                document.querySelector('.mpesa-summary').replaceWith(summary);
                document.querySelector('.mpesa-transactions').replaceWith(transactions);
                const cleanupForm = document.querySelector('.mpesa-cleanup-form');
                const nextCleanupForm = next.querySelector('.mpesa-cleanup-form');
                if (cleanupForm && nextCleanupForm) cleanupForm.action = nextCleanupForm.action;
                initializeDeletion();
                appliedQuery = query;
                window.history.replaceState(window.history.state, '', url.pathname + url.search + window.location.hash);
                showFilterFeedback('', false);
            }).catch(function (error) {
                if (version !== filterVersion || error.name === 'AbortError') return;
                console.error('Unable to update M-Pesa transaction filters.', error);
                showFilterFeedback(@json(__('payment.mpesa_transactions_filter_failed')), true);
            });
        }, delay);
    }

    search.addEventListener('input', function (event) {
        if (!event.isComposing) scheduleFilter(500);
    });
    search.addEventListener('compositionend', function () { scheduleFilter(500); });
    ['mpesa-status', 'mpesa-location'].forEach(function (id) {
        document.getElementById(id).addEventListener('change', function () { scheduleFilter(0); });
    });
    $('.mpesa-date').on('changeDate change', function () { scheduleFilter(100); });
    $('.mpesa-date').on('input', function () { scheduleFilter(500); });

    function initializeDeletion() {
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
    }
    initializeDeletion();
});
</script>
@endsection
