@extends('layouts.app')
@section('title', __('payment.c2b_parent_title'))

@section('styles')
<style>
    .c2b-page { --c2b-ink: #172b3b; --c2b-muted: #526977; --c2b-border: #dce8e4; max-width: 1540px; margin: 0 auto; padding: 26px 28px 48px; color: var(--c2b-ink); }
    .c2b-page * { box-sizing: border-box; }
    .c2b-page .c2b-back { display: inline-flex; align-items: center; gap: 8px; margin-bottom: 15px; color: #49675f; font-size: 13px; font-weight: 700; text-decoration: none; }
    .c2b-page .c2b-back:hover { color: #116e4f; }
    .c2b-page .c2b-hero { position: sticky; top: 0; z-index: 20; display: flex; align-items: center; justify-content: space-between; gap: 24px; padding: 20px 26px; border: 1px solid #d5e9dd; border-radius: 20px; background: linear-gradient(115deg, #effaf3 0%, #fff 48%, #eaf3ff 100%); box-shadow: 0 10px 28px rgba(20, 69, 47, .08); }
    .c2b-page .c2b-hero-copy { position: relative; z-index: 1; max-width: 760px; }
    .c2b-page .c2b-eyebrow { display: inline-flex; align-items: center; gap: 7px; padding: 6px 10px; border-radius: 999px; background: #e3f5e9; color: #176f49; font-size: 11px; font-weight: 800; letter-spacing: .07em; text-transform: uppercase; }
    .c2b-page .c2b-title-row { display: flex; align-items: center; gap: 10px; }
    .c2b-page .c2b-hero h1 { margin: 9px 0 6px; color: #143b2d; font-size: 27px; font-weight: 800; letter-spacing: -.025em; line-height: 1.2; }
    .c2b-page .c2b-hero p { max-width: 580px; margin: 0; color: #526977; font-size: 14px; line-height: 1.6; }
    .c2b-page .c2b-help { position: relative; flex: 0 0 auto; }
    .c2b-page .c2b-help summary { display: flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 50%; color: #177553; font-size: 15px; list-style: none; cursor: pointer; }
    .c2b-page .c2b-help summary::-webkit-details-marker { display: none; }
    .c2b-page .c2b-help summary:hover, .c2b-page .c2b-help summary:focus { background: #d7f0e2; outline: 2px solid #16866a; outline-offset: 2px; }
    .c2b-page .c2b-help p { position: absolute; z-index: 5; top: calc(100% + 8px); right: -12px; width: min(360px, calc(100vw - 48px)); max-width: none; margin: 0; padding: 14px 16px; border: 1px solid #d5e5dc; border-radius: 12px; background: #fff; box-shadow: 0 10px 28px rgba(17, 58, 45, .18); color: #354e46; font-size: 12px; line-height: 1.6; }
    .c2b-page .c2b-hero-action { margin-top: 10px; }
    .c2b-page .c2b-stats { display: grid; grid-template-columns: repeat(3, minmax(120px, 1fr)); gap: 10px; min-width: 420px; }
    .c2b-page .c2b-stat { min-width: 0; padding: 12px; border: 1px solid #cce9d5; border-radius: 14px; background: linear-gradient(145deg, #e2f6e9, #f8fffa); box-shadow: 0 4px 14px rgba(18, 74, 45, .06); }
    .c2b-page .c2b-stat:nth-child(2) { border-color: #f0dba9; background: linear-gradient(145deg, #fff0cf, #fffaf0); }
    .c2b-page .c2b-stat:nth-child(3) { border-color: #cfe2fa; background: linear-gradient(145deg, #e2efff, #f7fbff); }
    .c2b-page .c2b-stat-icon { display: inline-flex; align-items: center; justify-content: center; width: 30px; height: 30px; border-radius: 9px; background: #e8f6ed; color: #188452; font-size: 13px; }
    .c2b-page .c2b-stat:nth-child(2) .c2b-stat-icon { background: #ffe4a8; color: #885600; }
    .c2b-page .c2b-stat:nth-child(3) .c2b-stat-icon { background: #d5e7ff; color: #235d9e; }
    .c2b-page .c2b-stat strong { display: block; margin-top: 8px; color: #153f30; font-size: 23px; line-height: 1.1; }
    .c2b-page .c2b-stat-label { display: block; margin-top: 5px; color: #526977; font-size: 12px; font-weight: 600; line-height: 1.35; }
    .c2b-page .c2b-layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(300px, 370px); gap: 20px; align-items: start; margin-top: 20px; }
    .c2b-page .c2b-main, .c2b-page .c2b-side { display: grid; gap: 22px; min-width: 0; }
    .c2b-page .c2b-card { min-width: 0; overflow: hidden; scroll-margin-top: 210px; border: 1px solid var(--c2b-border); border-radius: 18px; background: #fff; box-shadow: 0 8px 26px rgba(20, 69, 47, .05); }
    .c2b-page .c2b-card-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 23px 24px 18px; }
    .c2b-page .c2b-card-accounts .c2b-card-header { background: linear-gradient(110deg, #e8f8ee, #f8fefa); }
    .c2b-page .c2b-card-held .c2b-card-header { background: linear-gradient(110deg, #fff2d8, #fffdf8); }
    .c2b-page .c2b-card-add .c2b-card-header { background: linear-gradient(110deg, #e8f2ff, #f8fbff); }
    .c2b-page .c2b-card-add .c2b-icon { background: #d8eaff; color: #2764a4; }
    .c2b-page .c2b-heading { display: flex; align-items: flex-start; gap: 12px; min-width: 0; }
    .c2b-page .c2b-icon { display: inline-flex; flex: 0 0 40px; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 12px; background: #e8f6f1; color: #138165; font-size: 16px; }
    .c2b-page .c2b-icon-warning { background: #fff4dc; color: #b97709; }
    .c2b-page h2, .c2b-page h3, .c2b-page h4 { color: var(--c2b-ink); }
    .c2b-page .c2b-card-header h2 { margin: 0; font-size: 18px; font-weight: 800; line-height: 1.35; }
    .c2b-page .c2b-subtitle { margin: 5px 0 0; color: var(--c2b-muted); font-size: 13px; line-height: 1.55; }
    .c2b-page .c2b-count { display: inline-flex; align-items: center; justify-content: center; min-width: 29px; height: 29px; padding: 0 9px; border-radius: 10px; background: #eef5f5; color: #526f74; font-size: 12px; font-weight: 700; }
    .c2b-page .c2b-card-body { padding: 18px 24px 24px; }
    .c2b-page .c2b-empty { padding: 28px 20px; border: 1px dashed #ccdddd; border-radius: 14px; background: #f9fcfb; text-align: center; }
    .c2b-page .c2b-empty-icon { display: inline-flex; align-items: center; justify-content: center; width: 46px; height: 46px; border-radius: 50%; background: #eaf5f1; color: #58a18e; font-size: 18px; }
    .c2b-page .c2b-empty h3 { margin: 12px 0 4px; font-size: 14px; font-weight: 700; }
    .c2b-page .c2b-empty p { max-width: 420px; margin: 0 auto; color: var(--c2b-muted); font-size: 13px; line-height: 1.55; }
    .c2b-page .c2b-account { margin-top: 14px; overflow: hidden; border: 1px solid #dcebe3; border-radius: 15px; }
    .c2b-page .c2b-account:first-child { margin-top: 0; }
    .c2b-page .c2b-account-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 19px; background: #f2f9f5; }
    .c2b-page .c2b-account-name { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .c2b-page .c2b-account-name h3 { margin: 0; overflow-wrap: anywhere; font-size: 16px; font-weight: 700; }
    .c2b-page .c2b-account-code { display: block; margin-top: 4px; color: var(--c2b-muted); font-size: 12px; }
    .c2b-page .c2b-status { display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border-radius: 999px; background: #edf2f2; color: #536b70; font-size: 11px; font-weight: 700; }
    .c2b-page .c2b-status-registered { background: #e1f5ea; color: #24784d; }
    .c2b-page .c2b-status-unverified { background: #fff4dc; color: #855b12; }
    .c2b-page .c2b-status i { font-size: 8px; }
    .c2b-page .c2b-account-section { padding: 20px; border-top: 1px solid #edf2f1; }
    .c2b-page .c2b-section-title { margin: 0 0 5px; font-size: 15px; font-weight: 800; }
    .c2b-page .c2b-section-help { margin: 0 0 15px; color: var(--c2b-muted); font-size: 12px; line-height: 1.55; }
    .c2b-page .c2b-registration-note { display: flex; align-items: flex-start; gap: 9px; margin: 10px 0 14px; padding: 12px; border-radius: 10px; background: #fff8e9; color: #805711; }
    .c2b-page .c2b-registration-note i { margin-top: 2px; }
    .c2b-page .c2b-registration-note p { margin: 0; font-size: 12px; line-height: 1.55; }
    .c2b-page .c2b-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    .c2b-page .c2b-field { min-width: 0; margin-bottom: 14px; }
    .c2b-page .c2b-field label { display: block; margin-bottom: 6px; color: #405962; font-size: 12px; font-weight: 700; }
    .c2b-page .c2b-field .form-control { width: 100%; height: 42px; padding: 9px 12px; border: 1px solid #d5e2e1; border-radius: 9px; background: #fff; color: var(--c2b-ink); box-shadow: none; font-size: 13px; }
    .c2b-page .c2b-field .form-control:focus { border-color: #198e72; outline: 0; box-shadow: 0 0 0 3px rgba(25,142,114,.14); }
    .c2b-page select.form-control option { background: #fff; color: #172b3b; }
    .c2b-page .c2b-button { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 39px; padding: 9px 14px; border: 1px solid #cddedb; border-radius: 9px; background: #fff; color: #285d56; font-size: 12px; font-weight: 700; text-decoration: none; transition: background .15s, border-color .15s; }
    .c2b-page .c2b-button:hover { border-color: #8dbfb1; background: #f2faf7; color: #195e4d; }
    .c2b-page .c2b-button:focus-visible, .c2b-page .c2b-remove:focus-visible, .c2b-page a:focus-visible { outline: 3px solid #67c8aa; outline-offset: 3px; }
    .c2b-page .c2b-button-primary { border-color: #16866a; background: #16866a; color: #fff; }
    .c2b-page .c2b-button-primary:hover { border-color: #106e57; background: #106e57; color: #fff; }
    .c2b-page .c2b-button-warning { border-color: #edd39b; background: #fff8e9; color: #855b12; }
    .c2b-page .c2b-button-warning:hover { border-color: #ddbb78; background: #fff1d2; color: #734a07; }
    .c2b-page .c2b-button-danger { border-color: #ecc8c5; background: #fff4f3; color: #a13e37; }
    .c2b-page .c2b-button-danger:hover { border-color: #d99a94; background: #ffe8e5; color: #87302a; }
    .c2b-page .c2b-button-block { width: 100%; }
    .c2b-page .c2b-mapping { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px; padding: 10px 12px; border: 1px solid #e5eeec; border-radius: 10px; background: #fbfdfc; }
    .c2b-page .c2b-mapping strong { display: block; color: #2a514b; font-size: 13px; }
    .c2b-page .c2b-mapping span { display: block; margin-top: 2px; color: var(--c2b-muted); font-size: 12px; }
    .c2b-page .c2b-remove { padding: 6px 8px; border: 0; border-radius: 7px; background: transparent; color: #a45c5c; font-size: 12px; }
    .c2b-page .c2b-remove:hover { background: #fff0ef; color: #943d3d; }
    .c2b-page .c2b-mapping-form { margin-top: 14px; }
    .c2b-page .c2b-held-item { margin-top: 12px; padding: 16px; border: 1px solid #f0dfbb; border-radius: 13px; background: #fffdf8; }
    .c2b-page .c2b-held-item:first-child { margin-top: 0; }
    .c2b-page .c2b-held-top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; margin-bottom: 14px; }
    .c2b-page .c2b-held-top strong { font-size: 14px; overflow-wrap: anywhere; }
    .c2b-page .c2b-held-parent { color: #8b6c35; font-size: 12px; }
    .c2b-page .c2b-details { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin: 0 0 16px; }
    .c2b-page .c2b-details div { min-width: 0; }
    .c2b-page .c2b-details dt { color: #7a8a88; font-size: 11px; font-weight: 600; }
    .c2b-page .c2b-details dd { margin-top: 3px; color: #334e4b; font-size: 13px; overflow-wrap: anywhere; }
    .c2b-page .c2b-alert { margin-top: 20px; padding: 14px 18px; border: 1px solid #f1c8c3; border-radius: 12px; background: #fff4f3; color: #993e35; }
    .c2b-page .c2b-alert ul { margin: 0; padding-left: 20px; }
    .c2b-page .c2b-empty-action { margin-top: 14px; }
    @media (max-width: 1050px) {
        .c2b-page .c2b-hero { align-items: stretch; flex-direction: column; gap: 8px; padding: 10px 16px; }
        .c2b-page .c2b-hero-copy { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; }
        .c2b-page .c2b-eyebrow, .c2b-page .c2b-hero-copy > p, .c2b-page .c2b-stat-icon { display: none; }
        .c2b-page .c2b-hero h1 { margin: 0; font-size: 18px; }
        .c2b-page .c2b-hero-action { min-height: 34px; margin: 0; padding: 6px 10px; }
        .c2b-page .c2b-help { position: static; }
        .c2b-page .c2b-help p { top: calc(100% + 8px); right: auto; left: 0; width: min(360px, calc(100vw - 64px)); }
        .c2b-page .c2b-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; min-width: 0; }
        .c2b-page .c2b-stat { display: flex; align-items: center; gap: 6px; padding: 6px 9px; }
        .c2b-page .c2b-stat strong { margin: 0; font-size: 16px; }
        .c2b-page .c2b-stat-label { margin: 0; font-size: 10px; overflow-wrap: anywhere; }
    }
    @media (max-width: 800px) { .c2b-page { padding: 18px 15px 35px; } .c2b-page .c2b-layout { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 480px) { .c2b-page .c2b-hero h1 { font-size: 16px; } .c2b-page .c2b-stat { padding: 5px 6px; } .c2b-page .c2b-card-header { padding: 19px 18px 16px; } .c2b-page .c2b-card-body { padding: 16px 18px 18px; } .c2b-page .c2b-fields, .c2b-page .c2b-details { grid-template-columns: minmax(0, 1fr); } }
</style>
@endsection

@section('content')
<section class="content c2b-page">
    <a class="c2b-back" href="{{ route('business.getBusinessSettings') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> @lang('messages.back')</a>
    <header class="c2b-hero">
        <div class="c2b-hero-copy">
            <span class="c2b-eyebrow"><i class="fas fa-wallet" aria-hidden="true"></i> @lang('payment.c2b_parent_overview')</span>
            <div class="c2b-title-row">
                <h1>@lang('payment.c2b_parent_title')</h1>
                <details class="c2b-help">
                    <summary aria-label="{{ __('payment.c2b_parent_safety_title') }}" title="{{ __('payment.c2b_parent_safety_title') }}"><i class="fas fa-info-circle" aria-hidden="true"></i></summary>
                    <p>@lang('payment.c2b_parent_help')</p>
                </details>
            </div>
            <p>@lang('payment.c2b_parent_intro')</p>
            <a class="c2b-button c2b-button-primary c2b-hero-action" href="#c2b-add-parent"><i class="fas fa-plus" aria-hidden="true"></i> @lang('payment.c2b_parent_add')</a>
        </div>
        <div class="c2b-stats">
            <div class="c2b-stat"><span class="c2b-stat-icon"><i class="fas fa-building" aria-hidden="true"></i></span><strong>{{ $parents->count() }}</strong><span class="c2b-stat-label">@lang('payment.c2b_parent_accounts')</span></div>
            <div class="c2b-stat"><span class="c2b-stat-icon"><i class="fas fa-inbox" aria-hidden="true"></i></span><strong>{{ $confirmations->count() }}</strong><span class="c2b-stat-label">@lang('payment.c2b_parent_held_short')</span></div>
            <div class="c2b-stat"><span class="c2b-stat-icon"><i class="fas fa-map-marker-alt" aria-hidden="true"></i></span><strong>{{ $locations->where('is_active', true)->count() }}</strong><span class="c2b-stat-label">@lang('payment.c2b_parent_branches')</span></div>
        </div>
    </header>

    @if($errors->any())
        <div class="c2b-alert" role="alert"><ul>
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul></div>
    @endif

    <div class="c2b-layout">
        <div class="c2b-main">
            <section class="c2b-card c2b-card-accounts" aria-labelledby="c2b-accounts-title">
                <div class="c2b-card-header">
                    <div class="c2b-heading">
                        <span class="c2b-icon"><i class="fas fa-building" aria-hidden="true"></i></span>
                        <div><h2 id="c2b-accounts-title">@lang('payment.c2b_parent_accounts')</h2><p class="c2b-subtitle">@lang('payment.c2b_parent_accounts_help')</p></div>
                    </div>
                    <span class="c2b-count">{{ $parents->count() }}</span>
                </div>
                <div class="c2b-card-body">
                    @forelse($parents as $parent)
                        <article class="c2b-account">
                            <div class="c2b-account-top">
                                <div class="c2b-account-name">
                                    <span class="c2b-icon"><i class="fas fa-store" aria-hidden="true"></i></span>
                                    <div><h3>{{ $parent->name }}</h3><span class="c2b-account-code">@lang('payment.shortcode'): {{ $parent->shortcode }}</span></div>
                                </div>
                                <span class="c2b-status @if($parent->registered_at) c2b-status-registered @elseif($parent->manually_registered_at) c2b-status-unverified @endif">
                                    <i class="fas fa-circle" aria-hidden="true"></i>
                                    @if($parent->registered_at)
                                        {{ __('payment.c2b_parent_registered_at').': '.$parent->registered_at }}
                                    @elseif($parent->manually_registered_at)
                                        @lang('payment.c2b_parent_manual_registration')
                                    @else
                                        @lang('payment.c2b_parent_not_registered')
                                    @endif
                                </span>
                            </div>
                            <div class="c2b-account-section">
                                <h4 class="c2b-section-title">@lang('payment.c2b_parent_credentials')</h4>
                                <p class="c2b-section-help">@lang('payment.c2b_parent_credential_help')</p>
                                <form method="post" action="{{ route('business.pos-c2b-parents.credentials', $parent->id) }}">
                                    @csrf
                                    <div class="c2b-field">
                                        <label for="parent-name-{{ $parent->id }}">@lang('payment.c2b_parent_name')</label>
                                        <input id="parent-name-{{ $parent->id }}" name="name" class="form-control" value="{{ $parent->name }}" required>
                                    </div>
                                    <div class="c2b-fields">
                                        <div class="c2b-field">
                                            <label for="parent-key-{{ $parent->id }}">@lang('payment.consumer_key')</label>
                                            <input id="parent-key-{{ $parent->id }}" type="password" name="consumer_key" class="form-control" autocomplete="new-password">
                                        </div>
                                        <div class="c2b-field">
                                            <label for="parent-secret-{{ $parent->id }}">@lang('payment.consumer_secret')</label>
                                            <input id="parent-secret-{{ $parent->id }}" type="password" name="consumer_secret" class="form-control" autocomplete="new-password">
                                        </div>
                                    </div>
                                    <button class="c2b-button" type="submit">@lang('messages.save')</button>
                                </form>
                            </div>
                            <div class="c2b-account-section">
                                <h4 class="c2b-section-title">@lang('payment.c2b_parent_registration')</h4>
                                <div class="c2b-registration-note"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i><p>@lang('payment.c2b_parent_registration_help')</p></div>
                                <form method="post" action="{{ route('business.pos-c2b-parents.register', $parent->id) }}"
                                      data-confirm="{{ __('payment.c2b_parent_register_confirm') }}"
                                      onsubmit="if (!window.confirmParentC2bAction) { if (!confirm(this.dataset.confirm)) { event.stopPropagation(); return false; } return true; } return window.confirmParentC2bAction(event, this)">
                                    @csrf
                                    <button class="c2b-button c2b-button-warning" type="submit"><i class="fas fa-link" aria-hidden="true"></i> @lang('payment.c2b_register')</button>
                                </form>
                            </div>
                            <div class="c2b-account-section">
                                <h4 class="c2b-section-title">@lang('payment.c2b_parent_mappings')</h4>
                                <p class="c2b-section-help">@lang('payment.c2b_parent_mapping_help')</p>
                                @php $visibleMappings = $parent->mappings->whereIn('location_id', $locations->modelKeys()); @endphp
                                @forelse($visibleMappings as $mapping)
                                    <div class="c2b-mapping">
                                        <div><strong>{{ $mapping->location->name }}</strong><span>{{ $mapping->shortcode }}</span></div>
                                        <form method="post" action="{{ route('business.pos-c2b-parents.mapping.delete', [$parent->id, $mapping->id]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button class="c2b-remove" type="submit" aria-label="{{ __('messages.delete').' '.$mapping->shortcode }}">@lang('messages.delete')</button>
                                        </form>
                                    </div>
                                @empty
                                    <p class="c2b-section-help">@lang('payment.c2b_parent_no_mappings')</p>
                                @endforelse
                                <form class="c2b-mapping-form" method="post" action="{{ route('business.pos-c2b-parents.map', $parent->id) }}">
                                    @csrf
                                    <div class="c2b-fields">
                                        <div class="c2b-field">
                                            <label for="mapping-number-{{ $parent->id }}">@lang('payment.c2b_parent_recipient')</label>
                                            <input id="mapping-number-{{ $parent->id }}" name="shortcode" class="form-control" inputmode="numeric" required>
                                        </div>
                                        <div class="c2b-field">
                                            <label for="mapping-location-{{ $parent->id }}">@lang('business.business_location')</label>
                                            <select id="mapping-location-{{ $parent->id }}" name="location_id" class="form-control" required>
                                                <option value="" selected disabled>@lang('payment.c2b_parent_choose_branch')</option>
                                                @foreach($locations->where('is_active', true) as $location)
                                                    <option value="{{ $location->id }}">{{ $location->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>
                                    <button class="c2b-button" type="submit"><i class="fas fa-plus" aria-hidden="true"></i> @lang('payment.c2b_mapping_add')</button>
                                </form>
                            </div>
                            @if(\Illuminate\Support\Facades\Route::has('business.pos-c2b-parents.destroy'))
                                <div class="c2b-account-section">
                                    <form method="post" action="{{ route('business.pos-c2b-parents.destroy', $parent->id) }}"
                                          data-confirm="{{ __('payment.c2b_parent_delete_confirm') }}"
                                          data-confirm-button="{{ __('payment.c2b_parent_delete') }}"
                                          onsubmit="if (!window.confirmParentC2bAction) { if (!confirm(this.dataset.confirm)) { event.stopPropagation(); return false; } return true; } return window.confirmParentC2bAction(event, this)">
                                        @csrf
                                        @method('DELETE')
                                        <button class="c2b-button c2b-button-danger" type="submit"><i class="fas fa-trash-alt" aria-hidden="true"></i> @lang('payment.c2b_parent_delete')</button>
                                    </form>
                                </div>
                            @endif
                        </article>
                    @empty
                        <div class="c2b-empty">
                            <span class="c2b-empty-icon"><i class="fas fa-building" aria-hidden="true"></i></span>
                            <h3>@lang('payment.c2b_parent_empty')</h3>
                            <p>@lang('payment.c2b_parent_empty_help')</p>
                            <a class="c2b-button c2b-empty-action" href="#c2b-add-parent">@lang('payment.c2b_parent_add')</a>
                        </div>
                    @endforelse
                </div>
            </section>

            <section class="c2b-card c2b-card-held" aria-labelledby="c2b-held-title">
                <div class="c2b-card-header">
                    <div class="c2b-heading">
                        <span class="c2b-icon c2b-icon-warning"><i class="fas fa-inbox" aria-hidden="true"></i></span>
                        <div><h2 id="c2b-held-title">@lang('payment.c2b_parent_held')</h2><p class="c2b-subtitle">@lang('payment.c2b_parent_held_help')</p></div>
                    </div>
                    <span class="c2b-count">{{ $confirmations->count() }}</span>
                </div>
                <div class="c2b-card-body">
                    @forelse($confirmations as $confirmation)
                        <form method="post" action="{{ route('business.pos-c2b-parents.assign', $confirmation->id) }}" class="c2b-held-item">
                            @csrf
                            <div class="c2b-held-top"><strong>{{ $confirmation->receipt }}</strong><span class="c2b-held-parent">{{ $confirmation->parent->name }}</span></div>
                            <dl class="c2b-details">
                                <div><dt>@lang('payment.amount_paid')</dt><dd>{{ $confirmation->amount }}</dd></div>
                                <div><dt>@lang('payment.c2b_parent_recipient')</dt><dd>{{ $confirmation->recipient }}</dd></div>
                                <div><dt>@lang('payment.paid_on')</dt><dd>{{ $confirmation->paid_at }}</dd></div>
                                <div><dt>@lang('payment.name')</dt><dd>{{ $confirmation->payer_name ?: '—' }}</dd></div>
                                <div><dt>@lang('payment.phone')</dt><dd>{{ $confirmation->phone_number ?: '—' }}</dd></div>
                            </dl>
                            <div class="c2b-field">
                                <label for="held-location-{{ $confirmation->id }}">@lang('business.business_location')</label>
                                <select id="held-location-{{ $confirmation->id }}" name="location_id" class="form-control" required>
                                    <option value="" selected disabled>@lang('payment.c2b_parent_choose_branch')</option>
                                    @foreach($locations->where('is_active', true) as $location)
                                        <option value="{{ $location->id }}">{{ $location->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <button class="c2b-button c2b-button-warning" type="submit">@lang('payment.c2b_parent_assign')</button>
                        </form>
                    @empty
                        <div class="c2b-empty">
                            <span class="c2b-empty-icon"><i class="fas fa-check" aria-hidden="true"></i></span>
                            <h3>@lang('payment.c2b_parent_none_held')</h3>
                            <p>@lang('payment.c2b_parent_held_empty_help')</p>
                        </div>
                    @endforelse
                </div>
            </section>
        </div>

        <aside class="c2b-side">
            <section class="c2b-card c2b-card-add" id="c2b-add-parent" aria-labelledby="c2b-add-title">
                <div class="c2b-card-header">
                    <div class="c2b-heading">
                        <span class="c2b-icon"><i class="fas fa-plus" aria-hidden="true"></i></span>
                        <div><h2 id="c2b-add-title">@lang('payment.c2b_parent_add')</h2><p class="c2b-subtitle">@lang('payment.c2b_parent_add_help')</p></div>
                    </div>
                </div>
                <div class="c2b-card-body">
                    <form method="post" action="{{ route('business.pos-c2b-parents.store') }}">
                        @csrf
                        <div class="c2b-field">
                            <label for="parent-name">@lang('payment.c2b_parent_name')</label>
                            <input id="parent-name" name="name" class="form-control" required>
                        </div>
                        <div class="c2b-field">
                            <label for="parent-shortcode">@lang('payment.c2b_parent_shortcode')</label>
                            <input id="parent-shortcode" name="shortcode" class="form-control" inputmode="numeric" required>
                        </div>
                        <div class="c2b-field">
                            <label for="parent-key">@lang('payment.consumer_key')</label>
                            <input id="parent-key" type="password" name="consumer_key" class="form-control" autocomplete="new-password" required>
                        </div>
                        <div class="c2b-field">
                            <label for="parent-secret">@lang('payment.consumer_secret')</label>
                            <input id="parent-secret" type="password" name="consumer_secret" class="form-control" autocomplete="new-password" required>
                        </div>
                        <button class="c2b-button c2b-button-primary c2b-button-block" type="submit"><i class="fas fa-plus" aria-hidden="true"></i> @lang('payment.c2b_parent_add')</button>
                    </form>
                </div>
            </section>
        </aside>
    </div>
</section>
@endsection

@section('javascript')
<script>
    window.confirmParentC2bAction = function (event, form) {
        if (form.dataset.confirmed === 'true') {
            return true;
        }
        if (!window.Swal || typeof window.Swal.fire !== 'function') {
            if (confirm(form.dataset.confirm)) {
                return true;
            }
            event.stopPropagation();
            return false;
        }
        event.stopPropagation();
        if (form.dataset.confirming) {
            return false;
        }

        form.dataset.confirming = 'true';
        window.Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'warning',
            title: form.dataset.confirm,
            showCancelButton: true,
            confirmButtonText: form.dataset.confirmButton || @json(__('messages.yes')),
            cancelButtonText: @json(__('messages.cancel')),
            timer: 15000,
            timerProgressBar: true,
            topLayer: typeof HTMLElement.prototype.showPopover === 'function'
        }).then(function (result) {
            delete form.dataset.confirming;
            if (result.isConfirmed) {
                var button = form.querySelector('button[type="submit"]');
                form.dataset.confirmed = 'true';
                try {
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit(button);
                    } else {
                        button.click();
                    }
                } finally {
                    delete form.dataset.confirmed;
                }
            }
        }, function (error) {
            delete form.dataset.confirming;
            console.error('Unable to show the C2B confirmation.', error);
            if (window.toastr) {
                toastr.error(@json(__('payment.request_failed')));
            } else {
                alert(@json(__('payment.request_failed')));
            }
        });

        return false;
    };
</script>
@endsection
