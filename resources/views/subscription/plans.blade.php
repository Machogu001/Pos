@extends('layouts.app')

@section('title', auth()->user()->is_admin ? __('payment.admin_dashboard') : __('payment.subscription_plans'))

@section('content')
@php
    $user = auth()->user();
    $businessName = optional($user->business)->name ?? '';
    $userName = $user->name ?? $user->username ?? '';
    $userSubscription = !$user->is_admin ? $user->subscriptions()->latest()->first() : null;
    $settings = \App\AdminSetting::first();
    $plans = [
        'monthly' => ['name' => __('payment.monthly'), 'price' => $settings->monthly_price],
        'quarterly' => ['name' => __('payment.quarterly'), 'price' => $settings->quarterly_price],
        'yearly' => ['name' => __('payment.yearly'), 'price' => $settings->yearly_price],
    ];
    
    // Get latest payment for this user
    $latestPayment = !$user->is_admin ? $user->mpesaPayments()->latest()->first() : null;
    
    // Check if user has active subscription (not expired)
    $hasActiveSubscription = $userSubscription && 
                           $userSubscription->status === 'active' && 
                           \Carbon\Carbon::parse($userSubscription->end_date)->isFuture();
    
    // Check if user has expired subscription
    $hasExpiredSubscription = $userSubscription && 
                            $userSubscription->status === 'expired';

    // Buttons should show when user does not have an active subscription
    // (expired/pending/cancelled subscriptions are allowed to show action buttons)
    $canShowActionButtons = !$hasActiveSubscription;
@endphp

<div class="subscription-page">
<!-- Header Section (match Home dashboard styling) -->
<div class="subscription-hero tw-pb-6 tw-bg-gradient-to-r tw-from-@if(!empty(session('business.theme_color'))){{session('business.theme_color')}}@else{{'primary'}}@endif-800 tw-to-@if(!empty(session('business.theme_color'))){{session('business.theme_color')}}@else{{'primary'}}@endif-900 xl:tw-pb-0">
    <div class="tw-px-5 tw-pt-3">
        <div class="sm:tw-flex sm:tw-items-center sm:tw-justify-between sm:tw-gap-12">
            <div class="tw-mt-2 sm:tw-w-1/2 md:tw-w-1/2">
                <p class="subscription-eyebrow">{{ __('payment.subscription_management') }}</p>
                <h1 class="tw-text-2xl md:tw-text-4xl tw-tracking-tight tw-text-white tw-font-semibold tw-mb-2">
                    @if($user->is_admin)
                        <i class="fas fa-tachometer-alt me-3"></i>{{ __('payment.admin_dashboard') }}
                    @else
                        <i class="fas fa-crown me-3"></i>{{ __('payment.subscription_plans') }}
                    @endif
                </h1>
                <p class="tw-mb-0 tw-text-white">
                    @if($user->is_admin)
                        {{ __('payment.manage_users_subscriptions_settings') }}
                    @else
                        {{ __('payment.choose_plan_for_business_needs') }}
                    @endif
                </p>
            </div>

            <div class="tw-mt-2 sm:tw-w-1/3 md:tw-w-1/4 tw-flex sm:tw-justify-end">
                @if(!$user->is_admin && $hasActiveSubscription)
                    <div class="subscription-active-until tw-inline-flex tw-flex-col tw-items-center tw-justify-center tw-rounded-xl tw-bg-white/15 tw-ring-1 tw-ring-white/20 tw-px-4 tw-py-3">
                        <i class="fas fa-check-circle tw-text-white/90 tw-text-2xl tw-mb-1"></i>
                        <div class="tw-text-sm tw-text-white">{{ __('payment.active_until') }}</div>
                        <div class="tw-text-white tw-font-semibold">
                            {{ \Carbon\Carbon::parse($userSubscription->end_date)->format('M j, Y') }}
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="subscription-content tw-px-5 tw-py-4">

    @if(session('error'))
        <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0" role="alert">
            <i class="fas fa-exclamation-triangle me-2"></i>
            {{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <!-- Dashboard Stats (match Home dashboard styling) -->
    <div class="subscription-stats tw-grid tw-grid-cols-1 tw-gap-4 tw-mb-6 sm:tw-grid-cols-2 xl:tw-grid-cols-4 sm:tw-gap-5">
        <div class="tw-transition-all tw-duration-200 tw-bg-white tw-shadow-sm hover:tw-shadow-md tw-rounded-xl hover:tw--translate-y-0.5 tw-ring-1 tw-ring-gray-200">
            <div class="tw-p-4 sm:tw-p-5">
                <div class="tw-flex tw-items-center tw-gap-4">
                    <div class="tw-inline-flex tw-items-center tw-justify-center tw-w-10 tw-h-10 tw-rounded-full sm:tw-w-12 sm:tw-h-12 tw-shrink-0 tw-bg-sky-100 tw-text-sky-500">
                        <i class="fas fa-building"></i>
                    </div>
                    <div class="tw-flex-1 tw-min-w-0">
                        <p class="tw-text-sm tw-font-medium tw-text-gray-500 tw-truncate tw-whitespace-nowrap">{{ __('payment.total_businesses') }}</p>
                        <p class="tw-mt-0.5 tw-text-gray-900 tw-text-2xl tw-truncate tw-font-semibold tw-tracking-tight tw-font-mono">
                            <span id="card-total-businesses">{{ $user->is_admin ? ($totalUsers ?? 0) : ($user->business ? 1 : 0) }}</span>
                        </p>
                        <p class="tw-mt-1 tw-text-xs tw-text-gray-500">{{ __('payment.total_registered') }}</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="tw-transition-all tw-duration-200 tw-bg-white tw-shadow-sm hover:tw-shadow-md tw-rounded-xl hover:tw--translate-y-0.5 tw-ring-1 tw-ring-gray-200">
            <div class="tw-p-4 sm:tw-p-5">
                <div class="tw-flex tw-items-center tw-gap-4">
                    <div class="tw-inline-flex tw-items-center tw-justify-center tw-w-10 tw-h-10 tw-rounded-full sm:tw-w-12 sm:tw-h-12 tw-shrink-0 tw-bg-green-100 tw-text-green-500">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <div class="tw-flex-1 tw-min-w-0">
                        <p class="tw-text-sm tw-font-medium tw-text-gray-500 tw-truncate tw-whitespace-nowrap">{{ __('payment.active') }}</p>
                        <p class="tw-mt-0.5 tw-text-gray-900 tw-text-2xl tw-truncate tw-font-semibold tw-tracking-tight tw-font-mono">
                            <span id="card-active-count">{{ $user->is_admin ? ($activeUsers ?? 0) : ($hasActiveSubscription ? 1 : 0) }}</span>
                        </p>
                        <p class="tw-mt-1 tw-text-xs tw-text-gray-500">{{ __('payment.currently_active') }}</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="tw-transition-all tw-duration-200 tw-bg-white tw-shadow-sm hover:tw-shadow-md tw-rounded-xl hover:tw--translate-y-0.5 tw-ring-1 tw-ring-gray-200">
            <div class="tw-p-4 sm:tw-p-5">
                <div class="tw-flex tw-items-center tw-gap-4">
                    <div class="tw-inline-flex tw-items-center tw-justify-center tw-w-10 tw-h-10 tw-rounded-full sm:tw-w-12 sm:tw-h-12 tw-shrink-0 tw-bg-yellow-100 tw-text-yellow-500">
                        <i class="fas fa-hourglass-half"></i>
                    </div>
                    <div class="tw-flex-1 tw-min-w-0">
                        <p class="tw-text-sm tw-font-medium tw-text-gray-500 tw-truncate tw-whitespace-nowrap">{{ __('payment.pending') }}</p>
                        <p class="tw-mt-0.5 tw-text-gray-900 tw-text-2xl tw-truncate tw-font-semibold tw-tracking-tight tw-font-mono">
                            <span id="card-pending-count">{{ $user->is_admin ? ($pendingSubscriptions ?? 0) : ($userSubscription?->status === 'pending' ? 1 : 0) }}</span>
                        </p>
                        <p class="tw-mt-1 tw-text-xs tw-text-gray-500">{{ __('payment.awaiting_payment') }}</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="tw-transition-all tw-duration-200 tw-bg-white tw-shadow-sm hover:tw-shadow-md tw-rounded-xl hover:tw--translate-y-0.5 tw-ring-1 tw-ring-gray-200">
            <div class="tw-p-4 sm:tw-p-5">
                <div class="tw-flex tw-items-center tw-gap-4">
                    <div class="tw-inline-flex tw-items-center tw-justify-center tw-w-10 tw-h-10 tw-rounded-full sm:tw-w-12 sm:tw-h-12 tw-shrink-0 tw-bg-indigo-100 tw-text-indigo-500">
                        <i class="fas fa-coins"></i>
                    </div>
                    <div class="tw-flex-1 tw-min-w-0">
                        <p class="tw-text-sm tw-font-medium tw-text-gray-500 tw-truncate tw-whitespace-nowrap">{{ __('payment.monthly_revenue') }}</p>
                        <p class="tw-mt-0.5 tw-text-gray-900 tw-text-2xl tw-truncate tw-font-semibold tw-tracking-tight tw-font-mono">
                            {{ __('payment.ksh') }} <span id="card-monthly-revenue">{{ $user->is_admin ? number_format($monthlyRevenue ?? 0, 0) : number_format($userSubscription?->amount ?? 0, 0) }}</span>
                        </p>
                        <p class="tw-mt-1 tw-text-xs tw-text-gray-500">{{ __('payment.monthly_revenue_label') }}</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if(!$user->is_admin)
    {{-- ═══════════════════════════════════════════════════
         REDESIGNED USER SUBSCRIPTION PAGE
    ═══════════════════════════════════════════════════ --}}
    <div class="subscription-layout tw-flex tw-flex-col lg:tw-flex-row tw-gap-5">

        {{-- ── LEFT COLUMN (subscription status + plan + payment form) ── --}}
        <div class="subscription-primary tw-w-full lg:tw-w-[60%] tw-flex tw-flex-col tw-gap-5">

            {{-- Subscription Status Card --}}
            <div class="subscription-card subscription-summary tw-bg-white tw-rounded-xl tw-shadow-sm tw-ring-1 tw-ring-gray-200 tw-overflow-hidden">
                <div class="subscription-card-header tw-flex tw-items-center tw-justify-between tw-px-5 tw-py-4 tw-border-b tw-border-gray-100">
                    <div class="tw-flex tw-items-center tw-gap-2">
                        <div class="tw-w-8 tw-h-8 tw-rounded-lg tw-bg-amber-50 tw-flex tw-items-center tw-justify-center">
                            <i class="fas fa-crown tw-text-amber-500 tw-text-sm"></i>
                        </div>
                        <h3 class="tw-text-sm tw-font-semibold tw-text-gray-800 tw-mb-0">{{ __('payment.subscription_management') }}</h3>
                    </div>
                    @if($userSubscription)
                        <span data-status="{{ $userSubscription->status }}" class="subscription-status-badge tw-inline-flex tw-items-center tw-gap-1.5 tw-rounded-full tw-px-2.5 tw-py-1 tw-text-xs tw-font-semibold
                            @if($userSubscription->status === 'active') tw-bg-emerald-50 tw-text-emerald-700 tw-ring-1 tw-ring-emerald-200
                            @elseif($userSubscription->status === 'pending') tw-bg-amber-50 tw-text-amber-700 tw-ring-1 tw-ring-amber-200
                            @elseif($userSubscription->status === 'expired') tw-bg-red-50 tw-text-red-700 tw-ring-1 tw-ring-red-200
                            @else tw-bg-gray-50 tw-text-gray-600 tw-ring-1 tw-ring-gray-200 @endif">
                            <span class="tw-w-1.5 tw-h-1.5 tw-rounded-full
                                @if($userSubscription->status === 'active') tw-bg-emerald-500
                                @elseif($userSubscription->status === 'pending') tw-bg-amber-500 tw-animate-pulse
                                @elseif($userSubscription->status === 'expired') tw-bg-red-500
                                @else tw-bg-gray-400 @endif"></span>
                            {{ ucfirst($userSubscription->status) }}
                            @if($userSubscription->status === 'pending')
                                <span class="spinner-border" style="width:.55rem;height:.55rem;border-width:.12em" role="status"></span>
                            @endif
                        </span>
                    @endif
                </div>

                @if($userSubscription)
                <div class="subscription-card-body tw-px-5 tw-py-4">
                    {{-- Key info grid --}}
                    <div class="subscription-details-grid tw-grid tw-grid-cols-2 sm:tw-grid-cols-4 tw-gap-x-4 tw-gap-y-3 tw-mb-4">
                        <div>
                            <p class="tw-text-xs tw-font-medium tw-text-gray-400 tw-uppercase tw-tracking-wide tw-mb-0.5">{{ __('payment.plan') }}</p>
                            <p class="tw-text-sm tw-font-semibold tw-text-gray-900 tw-mb-0">{{ $userSubscription->plan_name }}</p>
                        </div>
                        <div>
                            <p class="tw-text-xs tw-font-medium tw-text-gray-400 tw-uppercase tw-tracking-wide tw-mb-0.5">{{ __('payment.amount') }}</p>
                            <p class="tw-text-sm tw-font-semibold tw-text-gray-900 tw-mb-0">{{ __('payment.ksh') }} {{ number_format($userSubscription->amount, 2) }}</p>
                        </div>
                        @if($userSubscription->status === 'active')
                        <div>
                            <p class="tw-text-xs tw-font-medium tw-text-gray-400 tw-uppercase tw-tracking-wide tw-mb-0.5">{{ __('payment.expires') }}</p>
                            <p class="tw-text-sm tw-font-semibold tw-text-gray-900 tw-mb-0">{{ \Carbon\Carbon::parse($userSubscription->end_date)->format('d M Y') }}</p>
                        </div>
                        @elseif($userSubscription->status === 'pending')
                        <div>
                            <p class="tw-text-xs tw-font-medium tw-text-gray-400 tw-uppercase tw-tracking-wide tw-mb-0.5">{{ __('payment.status') }}</p>
                            <p class="tw-text-sm tw-font-medium tw-text-amber-600 tw-mb-0">{{ __('payment.waiting_payment_confirmation') }}</p>
                        </div>
                        @endif
                        @if($userSubscription->mpesa_receipt)
                        <div>
                            <p class="tw-text-xs tw-font-medium tw-text-gray-400 tw-uppercase tw-tracking-wide tw-mb-0.5">{{ __('payment.mpesa_receipt') }}</p>
                            <p class="tw-text-sm tw-font-mono tw-font-semibold tw-text-gray-900 tw-mb-0">{{ $userSubscription->mpesa_receipt }}</p>
                        </div>
                        @endif
                    </div>

                    @if($userSubscription->status === 'active' && $userSubscription->billing_cycle === 'monthly' &&
                        \Carbon\Carbon::parse($userSubscription->end_date)->diffInMonths(now()) > 1)
                        <div class="tw-flex tw-items-start tw-gap-2 tw-rounded-lg tw-bg-amber-50 tw-p-3 tw-mb-4 tw-ring-1 tw-ring-amber-100">
                            <i class="fas fa-exclamation-triangle tw-text-amber-500 tw-mt-0.5 tw-shrink-0 tw-text-xs"></i>
                            <p class="tw-text-xs tw-text-amber-700 tw-mb-0">{{ __('payment.date_calculation_issue') }}</p>
                        </div>
                    @endif

                    {{-- Action buttons + download --}}
                    <div class="subscription-downloads tw-flex tw-flex-wrap tw-items-center tw-gap-2 tw-pt-3 tw-border-t tw-border-gray-100">
                        <a href="{{ route('subscription.invoice.download', $userSubscription->id) }}"
                           class="tw-inline-flex tw-items-center tw-gap-1.5 tw-text-xs tw-font-medium tw-text-blue-700 tw-bg-blue-50 hover:tw-bg-blue-100 tw-rounded-lg tw-px-3 tw-py-1.5 tw-transition-colors tw-ring-1 tw-ring-blue-100"
                           target="_blank">
                            <i class="fas fa-file-invoice"></i> {{ __('payment.download_invoice') }}
                        </a>

                        @php
                            $prefillStart = $userSubscription->start_date ? \Carbon\Carbon::parse($userSubscription->start_date)->format('Y-m-d') : '';
                            $prefillEnd   = $userSubscription->end_date   ? \Carbon\Carbon::parse($userSubscription->end_date)->format('Y-m-d')   : '';
                        @endphp
                        <form method="GET" action="{{ route('subscription.statement.download', $userSubscription->id) }}" class="tw-inline-flex tw-items-center tw-gap-1.5 tw-flex-wrap">
                            <label class="sr-only" for="subscription-statement-start">{{ __('payment.start_date') }}</label>
                            <input type="date" id="subscription-statement-start" name="start" class="tw-text-xs tw-rounded-lg tw-border tw-border-gray-200 tw-px-2 tw-py-1.5 tw-text-gray-600 focus:tw-outline-none focus:tw-ring-1 focus:tw-ring-blue-400" value="{{ $prefillStart }}" />
                            <label class="sr-only" for="subscription-statement-end">{{ __('payment.end_date') }}</label>
                            <input type="date" id="subscription-statement-end" name="end" class="tw-text-xs tw-rounded-lg tw-border tw-border-gray-200 tw-px-2 tw-py-1.5 tw-text-gray-600 focus:tw-outline-none focus:tw-ring-1 focus:tw-ring-blue-400" value="{{ $prefillEnd }}" />
                            <button type="submit" class="tw-inline-flex tw-items-center tw-gap-1.5 tw-text-xs tw-font-medium tw-text-gray-700 tw-bg-gray-50 hover:tw-bg-gray-100 tw-rounded-lg tw-px-3 tw-py-1.5 tw-transition-colors tw-ring-1 tw-ring-gray-200">
                                <i class="fas fa-file-alt"></i> {{ __('payment.download_statement') }}
                            </button>
                        </form>
                    </div>

                    {{-- Renew / Complete button --}}
                    @if($canShowActionButtons)
                    <div class="tw-mt-3">
                        @if($userSubscription->status === 'pending')
                            <button id="renewSubscriptionBtn" type="button"
                                class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-lg tw-bg-amber-500 hover:tw-bg-amber-600 tw-text-white tw-text-sm tw-font-medium tw-px-4 tw-py-2 tw-transition-colors tw-shadow-sm">
                                <i class="fas fa-clock"></i> {{ __('payment.complete_pending_payment') }}
                            </button>
                        @elseif($userSubscription->status === 'expired')
                            <button id="renewSubscriptionBtn" type="button"
                                class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-lg tw-bg-emerald-600 hover:tw-bg-emerald-700 tw-text-white tw-text-sm tw-font-medium tw-px-4 tw-py-2 tw-transition-colors tw-shadow-sm">
                                <i class="fas fa-redo"></i> {{ __('payment.renew_plan') }}
                            </button>
                        @elseif($userSubscription->status === 'cancelled')
                            <button id="renewSubscriptionBtn" type="button"
                                class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-lg tw-bg-blue-600 hover:tw-bg-blue-700 tw-text-white tw-text-sm tw-font-medium tw-px-4 tw-py-2 tw-transition-colors tw-shadow-sm">
                                <i class="fas fa-plus-circle"></i> {{ __('payment.create_subscription') }}
                            </button>
                        @endif
                    </div>
                    @endif
                </div>
                @else
                <div class="subscription-summary-empty tw-px-5 tw-py-8 tw-text-center">
                    @if($hasExpiredSubscription)
                        <div class="tw-w-14 tw-h-14 tw-rounded-full tw-bg-red-50 tw-flex tw-items-center tw-justify-center tw-mx-auto tw-mb-3">
                            <i class="fas fa-exclamation-triangle tw-text-red-400 tw-text-xl"></i>
                        </div>
                        <p class="tw-text-sm tw-font-semibold tw-text-gray-800 tw-mb-1">{{ __('payment.subscription_expired') }}</p>
                        <p class="tw-text-xs tw-text-gray-400">{{ __('payment.expired_on', ['date' => \Carbon\Carbon::parse($userSubscription->end_date)->format('F j, Y')]) }}</p>
                    @else
                        <div class="tw-w-14 tw-h-14 tw-rounded-full tw-bg-blue-50 tw-flex tw-items-center tw-justify-center tw-mx-auto tw-mb-3">
                            <i class="fas fa-info-circle tw-text-blue-400 tw-text-xl"></i>
                        </div>
                        <p class="tw-text-sm tw-font-semibold tw-text-gray-800 tw-mb-1">{{ __('payment.no_active_subscription') }}</p>
                        <p class="tw-text-xs tw-text-gray-400">{{ __('payment.select_plan_below') }}</p>
                    @endif
                </div>
                @endif
            </div>
            {{-- /Subscription Status Card --}}

            {{-- Active subscription notice (no action needed) --}}
            @if($hasActiveSubscription)
            <div class="subscription-active-notice tw-flex tw-items-start tw-gap-3 tw-rounded-xl tw-bg-emerald-50 tw-p-4 tw-ring-1 tw-ring-emerald-100">
                <div class="tw-w-8 tw-h-8 tw-rounded-full tw-bg-emerald-100 tw-flex tw-items-center tw-justify-center tw-shrink-0">
                    <i class="fas fa-check tw-text-emerald-600 tw-text-sm"></i>
                </div>
                <div>
                    <p class="tw-text-sm tw-font-semibold tw-text-emerald-800 tw-mb-0.5">{{ __('payment.subscription_active') }}</p>
                    <p class="tw-text-xs tw-text-emerald-600 tw-mb-0">{{ __('payment.your_subscription_active_until', ['date' => \Carbon\Carbon::parse($userSubscription->end_date)->format('F j, Y')]) }}</p>
                </div>
            </div>
            @endif

            {{-- Payment Action Panel --}}
            <div id="subscriptionActionPanel" class="tw-flex tw-flex-col tw-gap-4 {{ $hasActiveSubscription ? 'd-none' : '' }}">

                @if($canShowActionButtons)
                {{-- Plan Cards --}}
                <div class="subscription-card tw-bg-white tw-rounded-xl tw-shadow-sm tw-ring-1 tw-ring-gray-200 tw-overflow-hidden">
                    <div class="subscription-card-header tw-px-5 tw-py-3.5 tw-border-b tw-border-gray-100 tw-flex tw-items-center tw-gap-2">
                        <div class="tw-w-7 tw-h-7 tw-rounded-lg tw-bg-blue-50 tw-flex tw-items-center tw-justify-center">
                            <i class="fas fa-tags tw-text-blue-500 tw-text-xs"></i>
                        </div>
                        <h4 class="tw-text-sm tw-font-semibold tw-text-gray-800 tw-mb-0">
                            @if($userSubscription && $userSubscription->status === 'pending')
                                {{ __('payment.complete_your_payment') }}
                            @else
                                {{ __('payment.select_plan') }}
                            @endif
                        </h4>
                    </div>
                    <div class="subscription-card-body tw-p-4">
                        {{-- Hidden select kept for JS compatibility --}}
                        <select id="subscription_plan" class="tw-hidden">
                            @foreach($plans as $key => $plan)
                                <option value="{{ $key }}" data-price="{{ $plan['price'] }}"
                                    {{ ($userSubscription && ($userSubscription->billing_cycle ?? '') === $key) ? 'selected' : '' }}>
                                    {{ $plan['name'] }} - {{ __('payment.ksh') }} {{ number_format($plan['price'], 2) }}
                                </option>
                            @endforeach
                        </select>

                        {{-- Visual plan cards --}}
                        <div class="tw-grid tw-grid-cols-3 tw-gap-3" id="planCardsGrid">
                            @foreach($plans as $key => $plan)
                            @php $isSelected = ($userSubscription && ($userSubscription->billing_cycle ?? '') === $key) || (!$userSubscription && $key === 'monthly'); @endphp
                            <button type="button"
                                onclick="selectPlan('{{ $key }}')"
                                data-plan-key="{{ $key }}"
                                data-plan-price="{{ $plan['price'] }}"
                                aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                                class="plan-btn tw-relative tw-flex tw-flex-col tw-items-center tw-gap-1 tw-rounded-xl tw-border-2 tw-p-3 tw-text-center tw-transition-all tw-duration-150 tw-cursor-pointer
                                    {{ $isSelected
                                        ? 'tw-border-blue-500 tw-bg-blue-50 tw-shadow-md'
                                        : 'tw-border-gray-200 tw-bg-white hover:tw-border-blue-300 hover:tw-bg-blue-50/40' }}">
                                <i class="fas {{ $key === 'monthly' ? 'fa-calendar-day' : ($key === 'quarterly' ? 'fa-calendar-week' : 'fa-calendar-check') }}
                                    tw-text-lg {{ $isSelected ? 'tw-text-blue-600' : 'tw-text-gray-400' }}"></i>
                                <span class="tw-text-xs tw-font-semibold tw-text-gray-700">{{ $plan['name'] }}</span>
                                <span class="plan-price tw-text-base tw-font-bold {{ $isSelected ? 'tw-text-blue-700' : 'tw-text-gray-800' }}">
                                    {{ __('payment.ksh') }} {{ number_format($plan['price'], 0) }}
                                </span>
                                @if($isSelected)
                                <span class="plan-check tw-absolute tw-top-1.5 tw-right-1.5 tw-w-4 tw-h-4 tw-rounded-full tw-bg-blue-600 tw-flex tw-items-center tw-justify-center" aria-hidden="true">
                                    <i class="fas fa-check tw-text-white" style="font-size:8px"></i>
                                </span>
                                @endif
                            </button>
                            @endforeach
                        </div>
                    </div>
                </div>

                {{-- Phone input + action buttons --}}
                <div class="subscription-card tw-bg-white tw-rounded-xl tw-shadow-sm tw-ring-1 tw-ring-gray-200 tw-overflow-hidden">
                    <div class="subscription-card-header tw-px-5 tw-py-3.5 tw-border-b tw-border-gray-100 tw-flex tw-items-center tw-gap-2">
                        <div class="tw-w-7 tw-h-7 tw-rounded-lg tw-bg-green-50 tw-flex tw-items-center tw-justify-center">
                            <i class="fas fa-mobile-alt tw-text-green-500 tw-text-xs"></i>
                        </div>
                        <h4 class="tw-text-sm tw-font-semibold tw-text-gray-800 tw-mb-0">{{ __('payment.phone_number_format') }}</h4>
                    </div>
                    <div class="subscription-card-body tw-p-4">
                        <div class="subscription-phone-field tw-relative tw-mb-4">
                            <div class="subscription-phone-icon tw-absolute tw-inset-y-0 tw-left-0 tw-flex tw-items-center tw-pl-3.5 tw-pointer-events-none" aria-hidden="true">
                                <i class="fas fa-phone tw-text-gray-400 tw-text-sm"></i>
                            </div>
                            <label class="sr-only" for="phone">{{ __('payment.phone_number') }}</label>
                            <input type="tel" id="phone" aria-describedby="subscription-phone-help"
                                class="tw-w-full tw-pl-9 tw-pr-4 tw-py-2.5 tw-text-sm tw-rounded-lg tw-border tw-border-gray-200 tw-text-gray-800 focus:tw-outline-none focus:tw-ring-2 focus:tw-ring-blue-400 focus:tw-border-transparent tw-transition-all"
                                placeholder="254712345678 / 0712345678 / 0112345678"
                                value="{{ $latestPayment->phone_number ?? '' }}">
                            <p id="subscription-phone-help" class="tw-text-xs tw-text-gray-400 tw-mt-1.5">{{ __('payment.we_will_send') }}</p>
                        </div>

                        <div class="subscription-actions tw-flex tw-flex-wrap tw-gap-2">
                            <button id="stkPushBtn" type="button"
                                class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-lg tw-bg-emerald-600 hover:tw-bg-emerald-700 tw-text-white tw-text-sm tw-font-semibold tw-px-5 tw-py-2.5 tw-transition-colors tw-shadow-sm">
                                <img src="{{ asset('img/mpesa-logo.svg') }}" alt="M-Pesa" class="tw-h-4 tw-w-auto">
                                @if($userSubscription && $userSubscription->status === 'pending')
                                    {{ __('payment.complete_payment') }}
                                @else
                                    {{ __('payment.mpesa') }}
                                @endif
                            </button>
                            <button id="createSubscriptionBtn" type="button"
                                class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-lg tw-bg-blue-600 hover:tw-bg-blue-700 tw-text-white tw-text-sm tw-font-semibold tw-px-5 tw-py-2.5 tw-transition-colors tw-shadow-sm">
                                <i class="fas fa-plus-circle"></i>
                                {{ __('payment.create_subscription') }}
                            </button>
                            @if($userSubscription && $userSubscription->status === 'pending')
                            <button id="manualCheckStatus" type="button"
                                class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-lg tw-bg-gray-100 hover:tw-bg-gray-200 tw-text-gray-700 tw-text-sm tw-font-medium tw-px-4 tw-py-2.5 tw-transition-colors tw-ring-1 tw-ring-gray-200">
                                <i class="fas fa-sync-alt"></i> {{ __('payment.check_payment_status') }}
                            </button>
                            @endif
                        </div>

                        {{-- Response + pending section --}}
                        <div id="stkResponse" class="tw-mt-3"></div>

                        <div id="paymentPendingSection" class="tw-mt-3 tw-rounded-xl tw-bg-blue-50 tw-ring-1 tw-ring-blue-100 tw-p-4" style="display:none;">
                            <div class="tw-flex tw-items-start tw-gap-3">
                                <div class="tw-w-8 tw-h-8 tw-rounded-full tw-bg-blue-100 tw-flex tw-items-center tw-justify-center tw-shrink-0">
                                    <i class="fas fa-clock tw-text-blue-600 tw-text-sm"></i>
                                </div>
                                <div class="tw-flex-1">
                                    <p class="tw-text-sm tw-font-semibold tw-text-blue-800 tw-mb-0.5">{{ __('payment.payment_processing') }}</p>
                                    <p class="tw-text-xs tw-text-blue-600 tw-mb-2">{{ __('payment.waiting_payment') }}</p>
                                    <div class="tw-w-full tw-bg-blue-100 tw-rounded-full tw-h-1.5 tw-mb-3 tw-overflow-hidden">
                                        <div id="paymentProgress" class="tw-h-full tw-bg-blue-500 tw-rounded-full tw-transition-all tw-duration-500" style="width:0%"></div>
                                    </div>
                                    <button id="checkPaymentStatus" type="button"
                                        class="tw-inline-flex tw-items-center tw-gap-1.5 tw-text-xs tw-font-medium tw-text-blue-700 tw-bg-white hover:tw-bg-blue-50 tw-rounded-lg tw-px-3 tw-py-1.5 tw-ring-1 tw-ring-blue-200 tw-transition-colors">
                                        <i class="fas fa-sync-alt"></i> {{ __('payment.check_status_now') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                @endif {{-- canShowActionButtons --}}
            </div>
            {{-- /Payment Action Panel --}}

        </div>
        {{-- /LEFT COLUMN --}}

        {{-- ── RIGHT COLUMN (payment history + invoices) ── --}}
        <div class="subscription-secondary tw-w-full lg:tw-w-[40%] tw-flex tw-flex-col tw-gap-5">

            {{-- Payment History --}}
            <div class="subscription-card subscription-history tw-bg-white tw-rounded-xl tw-shadow-sm tw-ring-1 tw-ring-gray-200 tw-overflow-hidden">
                <div class="subscription-card-header tw-px-5 tw-py-3.5 tw-border-b tw-border-gray-100 tw-flex tw-items-center tw-gap-2">
                    <div class="tw-w-7 tw-h-7 tw-rounded-lg tw-bg-indigo-50 tw-flex tw-items-center tw-justify-center">
                        <i class="fas fa-history tw-text-indigo-500 tw-text-xs"></i>
                    </div>
                    <h4 class="tw-text-sm tw-font-semibold tw-text-gray-800 tw-mb-0">{{ __('payment.payment_history') }}</h4>
                </div>
                @if(isset($paymentHistory) && $paymentHistory->count() > 0)
                <div class="tw-overflow-x-auto">
                    <table class="tw-w-full tw-text-xs">
                        <thead>
                            <tr class="tw-bg-gray-50">
                                <th class="tw-px-4 tw-py-2.5 tw-text-left tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.date') }}</th>
                                <th class="tw-px-4 tw-py-2.5 tw-text-right tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.amount') }}</th>
                                <th class="tw-px-4 tw-py-2.5 tw-text-center tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.status') }}</th>
                                <th class="tw-px-4 tw-py-2.5 tw-text-left tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.receipt') }}</th>
                            </tr>
                        </thead>
                        <tbody class="tw-divide-y tw-divide-gray-50">
                            @foreach($paymentHistory as $payment)
                            <tr class="hover:tw-bg-gray-50/60 tw-transition-colors" data-checkout="{{ $payment->checkout_request_id ?? '' }}" data-payment-id="{{ $payment->id }}">
                                <td class="tw-px-4 tw-py-2.5 tw-text-gray-600">{{ $payment->created_at->format('d M Y H:i') }}</td>
                                <td class="tw-px-4 tw-py-2.5 tw-text-right tw-font-semibold tw-text-gray-800">{{ __('payment.ksh') }} {{ number_format($payment->amount, 2) }}</td>
                                <td class="tw-px-4 tw-py-2.5 tw-text-center">
                                    <span class="tw-inline-flex tw-items-center tw-gap-1 tw-rounded-full tw-px-2 tw-py-0.5 tw-text-[11px] tw-font-semibold
                                        @if($payment->transaction_status === 'paid') tw-bg-emerald-50 tw-text-emerald-700
                                        @elseif($payment->transaction_status === 'pending') tw-bg-amber-50 tw-text-amber-700
                                        @else tw-bg-red-50 tw-text-red-700 @endif">
                                        <span class="tw-w-1 tw-h-1 tw-rounded-full
                                            @if($payment->transaction_status === 'paid') tw-bg-emerald-500
                                            @elseif($payment->transaction_status === 'pending') tw-bg-amber-500
                                            @else tw-bg-red-500 @endif"></span>
                                        {{ ucfirst($payment->transaction_status) }}
                                    </span>
                                </td>
                                <td class="tw-px-4 tw-py-2.5 tw-font-mono tw-text-gray-700">{{ $payment->mpesa_receipt_number ?? __('payment.not_available') }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @else
                <div class="subscription-history-empty tw-px-5 tw-py-10 tw-text-center">
                    <i class="fas fa-receipt tw-text-3xl tw-text-gray-200 tw-mb-2"></i>
                    <p class="tw-text-sm tw-text-gray-400 tw-mb-0">{{ __('payment.no_payment_history') }}</p>
                </div>
                @endif
            </div>

            {{-- Invoices --}}
            @php
                $userInvoices = collect();
                $isAdmin = auth()->user()->role === 'admin';
                try {
                    if ($isAdmin) {
                        $userInvoices = \App\Transaction::where('type','sell')->where('sub_type','subscription_invoice')->orderBy('transaction_date','desc')->limit(50)->get();
                    } else {
                        $userSubscriptionIds = auth()->user()->subscriptions()->pluck('id')->toArray();
                        if (!empty($userSubscriptionIds)) {
                            $patterns = array_map(fn($id) => 'sub_invoice_'.$id.'_%', $userSubscriptionIds);
                            $userInvoices = \App\Transaction::where('type','sell')->where('sub_type','subscription_invoice')
                                ->where(function($q) use ($patterns){ foreach($patterns as $p){ $q->orWhere('subscription_no','like',$p); } })
                                ->orderBy('transaction_date','desc')->limit(20)->get();
                        }
                    }
                } catch(\Exception $e){ $userInvoices = collect(); }
            @endphp

            @if($userInvoices->count() > 0)
            <div class="subscription-card subscription-history tw-bg-white tw-rounded-xl tw-shadow-sm tw-ring-1 tw-ring-gray-200 tw-overflow-hidden">
                <div class="subscription-card-header tw-px-5 tw-py-3.5 tw-border-b tw-border-gray-100 tw-flex tw-items-center tw-gap-2">
                    <div class="tw-w-7 tw-h-7 tw-rounded-lg tw-bg-purple-50 tw-flex tw-items-center tw-justify-center">
                        <i class="fas fa-file-invoice tw-text-purple-500 tw-text-xs"></i>
                    </div>
                    <h4 class="tw-text-sm tw-font-semibold tw-text-gray-800 tw-mb-0">{{ __('payment.your_invoices') }}</h4>
                </div>
                <div class="tw-overflow-x-auto">
                    <table class="tw-w-full tw-text-xs">
                        <thead>
                            <tr class="tw-bg-gray-50">
                                <th class="tw-px-4 tw-py-2.5 tw-text-left tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.date') }}</th>
                                <th class="tw-px-4 tw-py-2.5 tw-text-left tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.invoice_number') }}</th>
                                @if($isAdmin)<th class="tw-px-4 tw-py-2.5 tw-text-left tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.user_name') }}</th>@endif
                                <th class="tw-px-4 tw-py-2.5 tw-text-right tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.total') }}</th>
                                <th class="tw-px-4 tw-py-2.5 tw-text-center tw-font-semibold tw-text-gray-500 tw-uppercase tw-tracking-wide">{{ __('payment.action') }}</th>
                            </tr>
                        </thead>
                        <tbody class="tw-divide-y tw-divide-gray-50">
                            @foreach($userInvoices as $inv)
                            @php
                                $invoiceOwner = null;
                                if ($isAdmin && !empty($inv->subscription_no) && (strpos($inv->subscription_no,'sub_invoice_')===0 || strpos($inv->subscription_no,'sub_expense_')===0)) {
                                    try {
                                        $parts = explode('_', $inv->subscription_no);
                                        if (isset($parts[2]) && is_numeric($parts[2])) {
                                            $sub = \App\Subscription::with('user')->find((int)$parts[2]);
                                            if ($sub && $sub->user) {
                                                $invoiceOwner = $sub->user->first_name.' '.$sub->user->last_name;
                                                if ($sub->user->business) $invoiceOwner .= ' ('.$sub->user->business->name.')';
                                            }
                                        }
                                    } catch(\Exception $e){}
                                }
                            @endphp
                            <tr class="hover:tw-bg-gray-50/60 tw-transition-colors">
                                <td class="tw-px-4 tw-py-2.5 tw-text-gray-600">{{ optional($inv->transaction_date)->format('d M Y') ?? optional($inv->created_at)->format('d M Y') }}</td>
                                <td class="tw-px-4 tw-py-2.5 tw-font-mono tw-text-gray-700">{{ $inv->invoice_no ?? $inv->id }}</td>
                                @if($isAdmin)<td class="tw-px-4 tw-py-2.5 tw-text-gray-600">{{ $invoiceOwner ?? __('payment.not_available') }}</td>@endif
                                <td class="tw-px-4 tw-py-2.5 tw-text-right tw-font-semibold tw-text-gray-800">{{ __('payment.ksh') }} {{ number_format($inv->final_total ?? 0, 2) }}</td>
                                <td class="tw-px-4 tw-py-2.5 tw-text-center">
                                    <a href="{{ route('transaction.invoice.download', $inv->id) }}"
                                       class="tw-inline-flex tw-items-center tw-gap-1 tw-text-[11px] tw-font-medium tw-text-blue-700 tw-bg-blue-50 hover:tw-bg-blue-100 tw-rounded-lg tw-px-2.5 tw-py-1 tw-transition-colors tw-ring-1 tw-ring-blue-100"
                                       target="_blank">
                                        <i class="fas fa-download" style="font-size:9px"></i> {{ __('payment.download') }}
                                    </a>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            @endif

        </div>
        {{-- /RIGHT COLUMN --}}

    </div>
    {{-- /Main grid --}}

    {{-- ── HOW TO ACTIVATE (full-width steps) ── --}}
    <div class="subscription-card subscription-guide tw-mt-5 tw-bg-white tw-rounded-xl tw-shadow-sm tw-ring-1 tw-ring-gray-200 tw-overflow-hidden">
        <div class="subscription-card-header tw-px-5 tw-py-3.5 tw-border-b tw-border-gray-100 tw-flex tw-items-center tw-gap-2">
            <div class="tw-w-7 tw-h-7 tw-rounded-lg tw-bg-teal-50 tw-flex tw-items-center tw-justify-center">
                <i class="fas fa-lightbulb tw-text-teal-500 tw-text-xs"></i>
            </div>
            <h4 class="tw-text-sm tw-font-semibold tw-text-gray-800 tw-mb-0">{{ __('payment.activate_subscription_guide') }}</h4>
        </div>
        <div class="subscription-card-body tw-p-5">
            <div class="subscription-steps tw-grid tw-grid-cols-5 tw-gap-4">
                @php
                $steps = [
                    ['icon'=>'fa-tags',       'color'=>'blue',  'title'=>__('payment.select_a_plan'),       'desc'=>__('payment.choose_plan_text')],
                    ['icon'=>'fa-phone',      'color'=>'green', 'title'=>__('payment.enter_phone_number'),   'desc'=>__('payment.phone_number_example')],
                    ['icon'=>'fa-mobile-alt', 'color'=>'indigo','title'=>__('payment.initiate_payment'),     'desc'=>__('payment.click_pay_via_mpesa')],
                    ['icon'=>'fa-lock',       'color'=>'amber', 'title'=>__('payment.complete_payment_step'),'desc'=>__('payment.enter_pin')],
                    ['icon'=>'fa-check-circle','color'=>'teal', 'title'=>__('payment.automatic_activation'), 'desc'=>__('payment.auto_activate_text')],
                ];
                @endphp
                @foreach($steps as $i => $step)
                <div class="tw-flex tw-flex-col tw-items-center tw-text-center tw-relative how-to-step">
                    {{-- connector line --}}
                    @if($i < count($steps)-1)
                    <div class="tw-hidden lg:tw-block tw-absolute tw-top-5 tw-left-[calc(50%+1.25rem)] tw-right-[-calc(50%-1.25rem)] tw-h-px tw-bg-gray-200 tw-z-0"></div>
                    @endif
                    <div class="tw-w-10 tw-h-10 tw-rounded-full tw-bg-{{ $step['color'] }}-50 tw-ring-2 tw-ring-{{ $step['color'] }}-100 tw-flex tw-items-center tw-justify-center tw-mb-2 tw-z-10 tw-relative">
                        <i class="fas {{ $step['icon'] }} tw-text-{{ $step['color'] }}-500 tw-text-sm"></i>
                    </div>
                    <span class="tw-w-5 tw-h-5 tw-rounded-full tw-bg-gray-100 tw-text-gray-500 tw-text-[10px] tw-font-bold tw-flex tw-items-center tw-justify-center tw-mb-1.5">{{ $i+1 }}</span>
                    <p class="tw-text-xs tw-font-semibold tw-text-gray-800 tw-mb-0.5">{{ $step['title'] }}</p>
                    <p class="tw-text-[11px] tw-text-gray-400 tw-leading-relaxed tw-mb-0">{{ $step['desc'] }}</p>
                </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Plan card selector JS --}}
    <script>
    function selectPlan(key) {
        const sel = document.getElementById('subscription_plan');
        if (sel) {
            for (let i = 0; i < sel.options.length; i++) {
                if (sel.options[i].value === key) { sel.selectedIndex = i; break; }
            }
        }
        document.querySelectorAll('.plan-btn').forEach(btn => {
            const isThis = btn.dataset.planKey === key;
            btn.setAttribute('aria-pressed', isThis ? 'true' : 'false');
            btn.classList.toggle('tw-border-blue-500', isThis);
            btn.classList.toggle('tw-bg-blue-50', isThis);
            btn.classList.toggle('tw-shadow-md', isThis);
            btn.classList.toggle('tw-border-gray-200', !isThis);
            btn.classList.toggle('tw-bg-white', !isThis);
            // update icon + price color
            const icon  = btn.querySelector('i.fas');
            const price = btn.querySelector('.plan-price');
            if (icon)  { icon.classList.toggle('tw-text-blue-600', isThis); icon.classList.toggle('tw-text-gray-400', !isThis); }
            if (price) { price.classList.toggle('tw-text-blue-700', isThis); price.classList.toggle('tw-text-gray-800', !isThis); }
            // show/hide check badge
            let check = btn.querySelector('.plan-check');
            if (isThis && !check) {
                check = document.createElement('span');
                check.className = 'plan-check tw-absolute tw-top-1.5 tw-right-1.5 tw-w-4 tw-h-4 tw-rounded-full tw-bg-blue-600 tw-flex tw-items-center tw-justify-center';
                check.setAttribute('aria-hidden', 'true');
                check.innerHTML = '<i class="fas fa-check tw-text-white" style="font-size:8px"></i>';
                btn.appendChild(check);
            } else if (!isThis && check) { check.remove(); }
        });
    }
    </script>

    @endif

</div>
</div>

@if(!$user->is_admin)
<script>
document.addEventListener('DOMContentLoaded', function() {
    console.log("Dashboard JS Loaded ✅");

    const phoneInput = document.getElementById('phone');
    const planSelect = document.getElementById('subscription_plan');
    const createBtn = document.getElementById('createSubscriptionBtn');
    const stkBtn = document.getElementById('stkPushBtn');
    const renewBtn = document.getElementById('renewSubscriptionBtn');
    const manualCheckBtn = document.getElementById('manualCheckStatus');
    const checkPaymentBtn = document.getElementById('checkPaymentStatus');
    const responseDiv = document.getElementById('stkResponse');
    const paymentPendingSection = document.getElementById('paymentPendingSection');
    const paymentProgress = document.getElementById('paymentProgress');
    const subscriptionActionPanel = document.getElementById('subscriptionActionPanel');
    
    let pollingInterval, pollCount = 0, maxPolls = 12;
    let checkoutRequestId = null;
    let paymentCheckInterval = null;
    let progressValue = 0;

    // Check if user has active subscription
    const hasActiveSubscription = '{{ $hasActiveSubscription }}' === '1';

    function getSelectedPlan() {
        const option = planSelect.selectedOptions[0];
        return {
            key: option.value,
            name: option.text.split('-')[0].trim(),
            price: parseFloat(option.dataset.price)
        };
    }

    function showPaymentPendingUI() {
        paymentPendingSection.style.display = 'block';
        progressValue = 0;
        updateProgressBar();
        
        // Animate progress bar
        const progressInterval = setInterval(() => {
            if (progressValue < 90) { // Don't go to 100% automatically
                progressValue += 5;
                updateProgressBar();
            }
        }, 2000);
    }
    
    function updateProgressBar() {
        paymentProgress.style.width = `${progressValue}%`;
    }
    
    function completeProgressBar() {
        progressValue = 100;
        updateProgressBar();
        setTimeout(() => {
            paymentPendingSection.innerHTML = `
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <strong>{{ __('payment.payment_confirmed_reload') }}</strong>
                </div>
            `;
        }, 1000);
    }

    // Apply activation UI changes without a full page reload
    function applyActivationUI(receipt, startDate, endDate) {
        // Ensure any global loading overlay is hidden
        if (typeof window.hideLoadingOverlay === 'function') {
            try { window.hideLoadingOverlay(); } catch(e) { console.debug('hideLoadingOverlay failed', e); }
        }

        // Update subscription status badge
        const badge = document.querySelector('.subscription-details .badge');
        if (badge) {
            badge.className = 'badge bg-success me-2';
            badge.textContent = 'Active';
        }

        // Remove any spinner
        const spinner = document.querySelector('.subscription-details .spinner-border');
        if (spinner) spinner.remove();

        // Update subscription dates and plan info if present
        const subDetails = document.querySelector('.subscription-details');
        if (subDetails) {
            // Update expires line if exists
            const expiresLine = Array.from(subDetails.querySelectorAll('p')).find(p => p.textContent.includes('{{ __('payment.expires') }}') || p.textContent.includes('{{ __('payment.waiting_payment_confirmation') }}'));
            if (expiresLine && endDate) {
                expiresLine.innerHTML = `<i class="fas fa-calendar me-2"></i> {{ __('payment.expires') }}: <strong>${new Date(endDate).toLocaleDateString()}</strong>`;
            }

            // Add/Update mpesa receipt line
            let receiptEl = Array.from(subDetails.querySelectorAll('p')).find(p => p.textContent.includes('{{ __('payment.mpesa_receipt') }}'));
            if (receiptEl) {
                receiptEl.innerHTML = `<i class="fas fa-receipt me-2"></i>{{ __('payment.mpesa_receipt') }}: <strong>${receipt}</strong>`;
            } else if (receipt) {
                const el = document.createElement('p');
                el.innerHTML = `<i class="fas fa-receipt me-2"></i>{{ __('payment.mpesa_receipt') }}: <strong>${receipt}</strong>`;
                subDetails.appendChild(el);
            }
        }

        // Hide action panel and disable buttons
        if (subscriptionActionPanel) subscriptionActionPanel.classList.add('d-none');
        if (stkBtn) stkBtn.disabled = true;
        if (renewBtn) renewBtn.disabled = true;
        if (createBtn) createBtn.disabled = true;

        // Show success toast and finalize progress
        completeProgressBar();
        responseDiv.innerHTML = '<div class="alert alert-success">{{ __("payment.payment_confirmed_reload") }}</div>';
        // Mark in sessionStorage that subscription is active
        sessionStorage.removeItem('checkout_request_id');

        // --- Update payment history row in-place ---
        try {
            const checkoutId = sessionStorage.getItem('checkout_request_id') || '';
            let tr = null;
            if (checkoutId) {
                tr = document.querySelector(`tr[data-checkout="${checkoutId}"]`);
            }
            if (!tr) {
                tr = document.querySelector('.table.table-sm tbody tr');
            }

            if (tr) {
                const tds = tr.querySelectorAll('td');
                if (tds.length >= 4) {
                    // status
                    tds[2].innerHTML = `<span class="badge bg-success">{{ __('payment.paid') }}</span>`;
                    // receipt
                    tds[3].textContent = receipt || @json(__('payment.not_available'));
                }
            }
        } catch (e) {
            console.error('Error updating payment history row:', e);
        }

        // --- Update dashboard counters ---
        try {
            const activeEl = document.getElementById('card-active-count');
            const pendingEl = document.getElementById('card-pending-count');
            const revenueEl = document.getElementById('card-monthly-revenue');

            // increment active, decrement pending
            if (activeEl) {
                const v = parseInt(activeEl.textContent || '0', 10) || 0;
                activeEl.textContent = v + 1;
            }
            if (pendingEl) {
                const p = parseInt(pendingEl.textContent || '0', 10) || 0;
                pendingEl.textContent = Math.max(0, p - 1);
            }

            // increase monthly revenue by amount if we can determine it
            if (revenueEl) {
                // Try to parse amount from subscription-details or fallback to selected plan price
                let add = 0;
                try {
                    const amountP = Array.from(document.querySelectorAll('.subscription-details p')).find(p => p.textContent.includes('{{ __('payment.amount') }}'));
                    if (amountP) {
                        const m = amountP.textContent.match(/Ksh\s*([0-9,\.]+)/);
                        if (m && m[1]) {
                            add = parseFloat(m[1].replace(/,/g, '')) || 0;
                        }
                    }
                } catch (e) { /* ignore */ }

                if (!add) {
                    try { add = parseFloat(getSelectedPlan().price) || 0; } catch(e) { add = 0; }
                }

                const current = parseFloat(revenueEl.textContent.replace(/[,\sKsh]/g, '')) || 0;
                revenueEl.textContent = (current + add).toLocaleString(undefined, {maximumFractionDigits:0});
            }
        } catch (e) {
            console.error('Error updating dashboard counters:', e);
        }

        // --- Show toast with receipt and link to success page ---
        try {
            const subId = sessionStorage.getItem('subscription_id');
            const baseUrl = '{{ url('/subscription/success') }}';
            const link = subId ? `<br><a href="${baseUrl}/${subId}" class="text-white">{{ __('payment.view_subscription') }}</a>` : '';
            if (receipt) {
                showToast('success', `{{ __('payment.payment_confirmed_toast') }}: <strong>${receipt}</strong>${link}`, '{{ __('payment.subscription_activated') }}');
            } else {
                showToast('success', '{{ __('payment.subscription_activated') }}' + (link ? link : ''));
            }
        } catch (e) {
            console.error('Error showing activation toast:', e);
        }
    }

    async function createSubscription(plan, phone, checkoutRequestId = null) {
        // Prevent if user has active subscription
        if (hasActiveSubscription) {
            responseDiv.innerHTML = '<div class="alert alert-warning">{{ __("payment.cannot_create_active_subscription") }}</div>';
            return;
        }

        try {
            const res = await fetch("{{ route('subscription.processPayment') }}", {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({ 
                    billing_cycle: plan.key, 
                    phone,
                    checkout_request_id: checkoutRequestId 
                })
            });
            const data = await res.json();
            
            if (data.success) {
                responseDiv.innerHTML = '<div class="alert alert-success">{{ __("payment.subscription_activated") }}</div>';
                setTimeout(() => location.reload(), 2000);
            } else {
                responseDiv.innerHTML = `<div class="alert alert-danger">${data.message || '{{ __("payment.payment_failed_try_again") }}'}</div>`;
            }
        } catch(err) {
            console.error(err);
            responseDiv.innerHTML = '<div class="alert alert-danger">{{ __("payment.payment_initiation_failed") }}</div>';
        }
    }

    async function initiateStkPush(plan, phone) {
        // Prevent if user has active subscription
        if (hasActiveSubscription) {
            responseDiv.innerHTML = '<div class="alert alert-warning">{{ __("payment.cannot_pay_active_subscription") }}</div>';
            return;
        }

        responseDiv.innerHTML = '<div class="alert alert-info">{{ __("payment.initiating_payment") }}</div>';
        if(stkBtn) stkBtn.disabled = true;
        if(renewBtn) renewBtn.disabled = true;
        if(createBtn) createBtn.disabled = true;

        try {
            const res = await fetch("{{ route('subscription.stkPush') }}", {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    phone,
                    plan_key: plan.key,
                    first_name: "{{ $user->first_name ?? $userName }}",
                    last_name: "{{ $user->last_name ?? '' }}"
                })
            });
            const data = await res.json();
            
            if (data.success) {
                checkoutRequestId = data.checkout_request_id;
                responseDiv.innerHTML = '<div class="alert alert-success">{{ __("payment.stk_sent") }}</div>';
                
                // Store in session for later retrieval
                sessionStorage.setItem('checkout_request_id', checkoutRequestId);
                sessionStorage.setItem('subscription_id', data.subscription_id);
                
                // Show payment pending UI
                showPaymentPendingUI();
                
                // Start 5-second payment check interval
                startPaymentCheckInterval(checkoutRequestId);
            } else {
                responseDiv.innerHTML = `<div class="alert alert-danger">${data.message || '{{ __("payment.payment_initiation_failed") }}'}</div>`;
                if(stkBtn) stkBtn.disabled = false;
                if(renewBtn) renewBtn.disabled = false;
                if(createBtn) createBtn.disabled = false;
            }
        } catch(err) {
            console.error(err);
            responseDiv.innerHTML = '<div class="alert alert-danger">{{ __("payment.error_confirming_payment") }}</div>';
            if(stkBtn) stkBtn.disabled = false;
            if(renewBtn) renewBtn.disabled = false;
            if(createBtn) createBtn.disabled = false;
        }
    }

    async function renewSubscription(plan, phone) {
        responseDiv.innerHTML = '<div class="alert alert-info">{{ __("payment.initiating_renewal") }}</div>';
        if(stkBtn) stkBtn.disabled = true;
        if(renewBtn) renewBtn.disabled = true;
        if(createBtn) createBtn.disabled = true;

        try {
            const res = await fetch("{{ route('subscription.renew') }}", {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    billing_cycle: plan.key,
                    phone: phone
                })
            });
            const data = await res.json();
            
            if (data.success) {
                checkoutRequestId = data.checkout_request_id;
                responseDiv.innerHTML = '<div class="alert alert-success">{{ __("payment.renewal_initiated") }}</div>';
                
                // Store in session for later retrieval
                sessionStorage.setItem('checkout_request_id', checkoutRequestId);
                sessionStorage.setItem('subscription_id', data.subscription_id);
                
                // Show payment pending UI
                showPaymentPendingUI();
                
                // Start 5-second payment check interval
                startPaymentCheckInterval(checkoutRequestId);
            } else {
                responseDiv.innerHTML = `<div class="alert alert-danger">${data.message || '{{ __("payment.renewal_failed") }}'}</div>`;
                if(stkBtn) stkBtn.disabled = false;
                if(renewBtn) renewBtn.disabled = false;
                if(createBtn) createBtn.disabled = false;
            }
        } catch(err) {
            console.error(err);
            responseDiv.innerHTML = '<div class="alert alert-danger">{{ __("payment.error_initiating_renewal") }}</div>';
            if(stkBtn) stkBtn.disabled = false;
            if(renewBtn) renewBtn.disabled = false;
            if(createBtn) createBtn.disabled = false;
        }
    }

    // Function to start 5-second payment check interval
    function startPaymentCheckInterval(checkoutRequestId) {
        // Clear any existing interval
        if (paymentCheckInterval) {
            clearInterval(paymentCheckInterval);
        }
        
        // Start checking every 5 seconds
        paymentCheckInterval = setInterval(async () => {
            try {
                // include subscription_id and phone to improve matching when checkout id is missing
                const payload = {
                    checkout_request_id: checkoutRequestId || null,
                    check_only: true,
                    subscription_id: sessionStorage.getItem('subscription_id') || '{{ $userSubscription?->id ?? '' }}',
                    phone: (document.getElementById('phone') ? document.getElementById('phone').value.trim() : '')
                };

                const res = await fetch("{{ route('subscription.manualStatusCheck') }}", {
                    method: 'POST',
                    headers: { 
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                
                if (data.success && (data.transaction_status === 'success' || data.transaction_status === 'paid')) {
                    // Payment successful - clear interval and update UI without reload
                    clearInterval(paymentCheckInterval);
                    completeProgressBar();

                    // Try to extract receipt and dates from response (fallback to session)
                    const receipt = data.receipt_number || data.mpesa_receipt_number || null;
                    const startDate = data.start_date || null;
                    const endDate = data.end_date || null;

                    applyActivationUI(receipt, startDate, endDate);
                    // Give the UI a brief moment to update then reload to show full updated page
                    setTimeout(() => { location.reload(); }, 1500);
                    // No full reload required; UI reflects active subscription
                } else if (data.success && data.transaction_status === 'failed') {
                    // Payment failed - clear interval and show Safaricom reason
                    clearInterval(paymentCheckInterval);
                    const failReason = data.result_desc ? ` (${data.result_desc})` : '';
                    responseDiv.innerHTML = `<div class="alert alert-danger">{{ __("payment.payment_failed_try_again") }}${failReason}</div>`;
                    paymentPendingSection.style.display = 'none';
                    if(stkBtn) stkBtn.disabled = false;
                    if(renewBtn) renewBtn.disabled = false;
                    if(createBtn) createBtn.disabled = false;
                }
                // If still pending, the interval will continue checking
            } catch(err) {
                console.error('Error in payment check interval:', err);
            }
        }, 5000);
    }

    async function checkPaymentStatusManually() {
        // Allow manual checks even when checkout ID isn't set. The backend will
        // fall back to the user's latest payment if no checkout_request_id is provided.
        const checkoutId = sessionStorage.getItem('checkout_request_id') || '{{ $latestPayment->checkout_request_id ?? '' }}';

        const payload = {
            checkout_request_id: checkoutId || null,
            check_only: true,
            subscription_id: sessionStorage.getItem('subscription_id') || '{{ $userSubscription?->id ?? '' }}',
            phone: (document.getElementById('phone') ? document.getElementById('phone').value.trim() : '')
        };

        responseDiv.innerHTML = '<div class="alert alert-info">{{ __("payment.checking_payment") }}</div>';
        
        try {
            const res = await fetch("{{ route('subscription.manualStatusCheck') }}", {
                method: 'POST',
                headers: { 
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            
            if (data.success) {
                // If successful and paid, update UI in-place
                if (data.transaction_status === 'success' || data.transaction_status === 'paid') {
                    const receipt = data.receipt_number || data.mpesa_receipt_number || null;
                    const startDate = data.start_date || null;
                    const endDate = data.end_date || null;
                    applyActivationUI(receipt, startDate, endDate);
                    return;
                }

                // Otherwise show a status message
                let statusMessage = '';
                let alertClass = '';

                switch(data.transaction_status) {
                    case 'failed':
                        statusMessage = '{{ __("payment.payment_failed") }}';
                        alertClass = 'danger';
                        break;
                    case 'pending':
                    default:
                        statusMessage = '{{ __("payment.payment_pending") }}';
                        alertClass = 'warning';
                        break;
                }

                responseDiv.innerHTML = `<div class="alert alert-${alertClass}">${statusMessage}</div>`;
            } else {
                responseDiv.innerHTML = `<div class="alert alert-warning">${data.message || '{{ __("payment.status_check_failed") }}'}</div>`;
            }
        } catch(err) {
            console.error(err);
            responseDiv.innerHTML = '<div class="alert alert-danger">{{ __("payment.payment_status_unknown") }}</div>';
        }
    }

    // Button bindings
    if(createBtn){
        createBtn.addEventListener('click', function() {
            const phone = normalizeKenyanPhone(phoneInput.value);
            if (!phone) {
                responseDiv.innerHTML = '<div class="alert alert-danger">{{ __("payment.invalid_phone_format") }}</div>';
                return;
            }
            phoneInput.value = phone;
            
            // Check if this is a renewal or new subscription
            @if($userSubscription && ($userSubscription->status === 'pending' || $userSubscription->status === 'expired'))
                renewSubscription(getSelectedPlan(), phone);
            @else
                createSubscription(getSelectedPlan(), phone);
            @endif
        });
    }

    if(stkBtn){
        stkBtn.addEventListener('click', function() {
            const phone = normalizeKenyanPhone(phoneInput.value);
            if (!phone) {
                responseDiv.innerHTML = '<div class="alert alert-danger">{{ __("payment.invalid_phone_format") }}</div>';
                return;
            }
            phoneInput.value = phone;
                function normalizeKenyanPhone(rawPhone) {
                    const digits = String(rawPhone || '').trim().replace(/[^\d+]/g, '');

                    if (/^(07|01)\d{8}$/.test(digits)) {
                        return `254${digits.slice(1)}`;
                    }

                    if (/^\+?254[17]\d{8}$/.test(digits)) {
                        return digits.replace(/^\+/, '');
                    }

                    return null;
                }

            
            // Check if this is a renewal or new subscription
            @if($userSubscription && ($userSubscription->status === 'pending' || $userSubscription->status === 'expired'))
                renewSubscription(getSelectedPlan(), phone);
            @else
                initiateStkPush(getSelectedPlan(), phone);
            @endif
        });
    }

    if(renewBtn){
        renewBtn.addEventListener('click', function() {
            // Show the subscription action panel when renew button is clicked
            subscriptionActionPanel.classList.remove('d-none');
        });
    }

    if(manualCheckBtn) {
        manualCheckBtn.addEventListener('click', checkPaymentStatusManually);
    }
    
    if(checkPaymentBtn) {
        checkPaymentBtn.addEventListener('click', checkPaymentStatusManually);
    }

    // Check for existing pending payment on page load
    const pendingPayment = '{{ $latestPayment && $latestPayment->transaction_status === "pending" ? "true" : "false" }}';
    if (pendingPayment === 'true') {
        responseDiv.innerHTML = '<div class="alert alert-info">{{ __("payment.payment_pending") }}</div>';
        const checkoutId = sessionStorage.getItem('checkout_request_id') || '{{ $latestPayment->checkout_request_id ?? '' }}';
        
        // Show payment pending UI
        showPaymentPendingUI();
        
        // Start the 5-second check interval for existing pending payments
        if (checkoutId) {
            startPaymentCheckInterval(checkoutId);
        }
    }

    // If subscription is active, hide the action panel and disable buttons
    if (hasActiveSubscription) {
        subscriptionActionPanel.classList.add('d-none');
        if(createBtn) createBtn.disabled = true;
        if(stkBtn) stkBtn.disabled = true;
        if(manualCheckBtn) manualCheckBtn.style.display = 'none';
    }

});
</script>
@endif

<style>
.subscription-page {
    --billing-ink: #172b4d;
    --billing-muted: #60718a;
    --billing-blue: #1d4ed8;
    background: #f3f6fb;
    color: var(--billing-ink);
    min-height: 100vh;
}
.subscription-hero {
    background: linear-gradient(115deg, #102d5c 0%, #17458b 58%, #1b61a2 100%) !important;
    padding: 30px 32px 38px;
}
.subscription-hero > div { max-width: 1500px; margin: 0 auto; padding: 0; }
.subscription-hero h1 { color: #fff; font-size: clamp(26px, 2.4vw, 36px); line-height: 1.15; letter-spacing: -.025em; }
.subscription-hero h1 i { margin-right: 12px; color: #b7dafa; font-size: .75em; }
.subscription-hero p { color: #e0ecfc; font-size: 15px; }
.subscription-active-until { background: rgba(255,255,255,.12); border-radius: 12px; color: #fff; display: inline-flex; flex-direction: column; padding: 12px 16px; }
.subscription-hero .subscription-eyebrow {
    color: #bed6f4;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .13em;
    margin: 0 0 10px;
    text-transform: uppercase;
}
.subscription-content { max-width: 1564px; margin: 0 auto; padding: 24px 32px 40px; }
.subscription-stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 24px;
}
.subscription-stats > div {
    background: #fff;
    border: 1px solid #e1e9f2;
    border-radius: 14px;
    box-shadow: 0 4px 16px rgba(31, 57, 91, .05);
    min-width: 0;
}
.subscription-stats > div > div { padding: 19px; }
.subscription-stats > div > div > div { display: flex; align-items: center; gap: 14px; }
.subscription-stats > div > div > div > div:first-child {
    align-items: center;
    background: #eaf3ff;
    border-radius: 12px;
    color: #3475de;
    display: inline-flex;
    flex: 0 0 44px;
    height: 44px;
    justify-content: center;
    width: 44px;
}
.subscription-stats p { margin: 0; white-space: normal; }
.subscription-stats p:first-child { color: var(--billing-muted); font-size: 12px; font-weight: 600; }
.subscription-stats p:nth-child(2) { color: var(--billing-ink); font-family: inherit; font-size: 23px; font-weight: 700; line-height: 1.3; margin-top: 3px; }
.subscription-stats p:last-child { color: #7d8ba0; font-size: 12px; margin-top: 3px; }
.subscription-layout { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, .9fr); gap: 20px; align-items: start; }
.subscription-primary, .subscription-secondary { display: flex; flex-direction: column; gap: 20px; min-width: 0; width: auto !important; }
.subscription-card {
    background: #fff;
    border: 1px solid #e1e9f2;
    border-radius: 16px;
    box-shadow: 0 4px 18px rgba(31, 57, 91, .05);
    min-width: 0;
    overflow: hidden;
}
.subscription-card-header {
    align-items: center;
    border-bottom: 1px solid #eaf0f6;
    display: flex;
    gap: 12px;
    min-height: 62px;
    padding: 15px 20px;
}
.subscription-card-header h3, .subscription-card-header h4 { color: var(--billing-ink); font-size: 15px; font-weight: 700; line-height: 1.35; margin: 0; }
.subscription-summary .subscription-card-header { justify-content: space-between; }
.subscription-card-header > div, .subscription-card-header > div > div:first-child { align-items: center; display: flex; gap: 10px; }
.subscription-status-badge { align-items: center; background: #f0f3f7; border-radius: 999px; color: #53647b; display: inline-flex; flex-shrink: 0; font-size: 12px; font-weight: 700; gap: 6px; padding: 5px 10px; }
.subscription-status-badge[data-status="active"] { background: #e8f7ef; color: #17724c; }
.subscription-status-badge[data-status="pending"] { background: #fff4dc; color: #855b08; }
.subscription-status-badge[data-status="expired"] { background: #fef0ef; color: #ac3d39; }
.subscription-card-body { padding: 20px; }
.subscription-summary-empty { color: var(--billing-muted); padding: 28px 20px; text-align: center; }
.subscription-summary-empty > div { color: #3475de; font-size: 22px; margin-bottom: 8px; }
.subscription-summary-empty p { font-size: 13px; margin: 4px 0; }
.subscription-active-notice { align-items: flex-start; background: #eaf8f1; border: 1px solid #c8ecda; border-radius: 12px; color: #17724c; display: flex; gap: 12px; padding: 16px; }
.subscription-active-notice p { margin: 0; }
.subscription-details-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 16px; margin-bottom: 20px; }
.subscription-details-grid p { margin: 0; overflow-wrap: anywhere; }
.subscription-details-grid p:first-child { color: #6b7b90; font-size: 11px; font-weight: 700; letter-spacing: .06em; margin-bottom: 5px; text-transform: uppercase; }
.subscription-details-grid p:last-child { color: var(--billing-ink); font-size: 14px; font-weight: 600; }
.subscription-downloads { align-items: center; border-top: 1px solid #eaf0f6; display: flex; flex-wrap: wrap; gap: 10px; padding-top: 16px; }
.subscription-downloads form { align-items: center; display: inline-flex; flex-wrap: wrap; gap: 8px; }
.subscription-downloads input[type="date"] {
    background: #fff;
    border: 1px solid #cbd6e4;
    border-radius: 8px;
    color: #344861;
    min-height: 38px;
    padding: 7px 9px;
}
.subscription-downloads a, .subscription-downloads button, .subscription-actions button, #renewSubscriptionBtn {
    align-items: center;
    border: 1px solid #cbd8e8;
    border-radius: 9px;
    display: inline-flex;
    font-size: 13px;
    font-weight: 600;
    gap: 8px;
    justify-content: center;
    min-height: 40px;
    padding: 9px 13px;
    text-decoration: none;
}
.subscription-downloads a, .subscription-downloads button { background: #f8faff; color: #234b80; }
#renewSubscriptionBtn { background: #fff7e6; border-color: #f2d89b; color: #825400; margin-top: 5px; }
#subscriptionActionPanel:not(.d-none) { display: flex; flex-direction: column; gap: 20px; }
#subscription_plan { display: none; }
#planCardsGrid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.subscription-page .plan-btn {
    align-items: flex-start;
    background: #fff;
    border: 1px solid #d5dfeb;
    border-radius: 12px;
    color: #425675;
    display: flex;
    flex-direction: column;
    gap: 7px;
    min-height: 112px;
    min-width: 0;
    padding: 16px 14px;
    position: relative;
    text-align: left;
}
.subscription-page .plan-btn:hover { background: #f8fbff; border-color: #78a5ef; }
.subscription-page .plan-btn[aria-pressed="true"] { background: #eff6ff; border: 2px solid #3475de; padding: 15px 13px; }
.subscription-page .plan-btn > i { color: #6d8fb9; font-size: 17px; }
.subscription-page .plan-btn > span:not(.plan-check) { color: #536882; font-size: 13px; font-weight: 600; }
.subscription-page .plan-btn .plan-price { color: var(--billing-ink) !important; font-size: 17px !important; overflow-wrap: anywhere; }
.subscription-page .plan-check { align-items: center; background: #2563d2; border-radius: 50%; color: #fff; display: flex; height: 18px; justify-content: center; position: absolute; right: 10px; top: 10px; width: 18px; }
.subscription-phone-field { position: relative; }
.subscription-phone-icon { color: #72859c; left: 13px; pointer-events: none; position: absolute; top: 13px; }
.subscription-page #phone {
    background: #fff;
    border: 1px solid #cbd6e4;
    border-radius: 9px;
    color: var(--billing-ink);
    min-height: 44px;
    padding: 10px 12px 10px 38px;
    width: 100%;
}
#subscription-phone-help { color: var(--billing-muted); font-size: 12px; margin: 8px 0 16px; }
.subscription-actions { display: flex; flex-wrap: wrap; gap: 10px; }
.subscription-actions #stkPushBtn { background: #087c57; border-color: #087c57; color: #fff; }
.subscription-actions #createSubscriptionBtn { background: #245cc4; border-color: #245cc4; color: #fff; }
.subscription-actions #manualCheckStatus, .subscription-actions #checkPaymentStatus { background: #f6f9fd; color: #344d6c; }
.subscription-actions #stkPushBtn img { height: 16px; width: auto; }
.subscription-history > .tw-overflow-x-auto { overflow-x: auto; }
.subscription-history table { border-collapse: collapse; min-width: 460px; width: 100%; }
.subscription-history th, .subscription-history td { border-bottom: 1px solid #edf1f7; font-size: 12px; line-height: 1.4; padding: 12px 15px; vertical-align: middle; }
.subscription-history th { background: #f8fafd; color: #697b91; font-size: 10px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; }
.subscription-history tbody tr:last-child td { border-bottom: 0; }
.subscription-history-empty { color: var(--billing-muted); padding: 28px 20px; text-align: center; }
.subscription-history-empty i { color: #a4b4c7; font-size: 24px; margin-bottom: 8px; }
.subscription-history-empty p { font-size: 13px; margin: 0; }
.subscription-guide { margin-top: 20px; }
.subscription-steps { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 16px; }
.subscription-steps .how-to-step { align-items: flex-start; text-align: left; }
.subscription-steps .how-to-step > div:first-child.tw-absolute { display: none; }
.subscription-steps .how-to-step > div:not(.tw-absolute) { align-items: center; background: #eaf3ff; border-radius: 10px; color: #3475de; display: flex; height: 36px; justify-content: center; margin-bottom: 8px; width: 36px; }
.subscription-steps .how-to-step > span { color: #6b7b90; display: block; font-size: 11px; font-weight: 700; margin-bottom: 5px; }
.subscription-steps .how-to-step p { line-height: 1.5; margin: 0; }
.subscription-steps .how-to-step p:first-of-type { color: #263d5a; font-size: 13px; font-weight: 700; margin-bottom: 5px; }
.subscription-steps .how-to-step p:last-child { color: #64758c; font-size: 12px; }
.subscription-page button:focus-visible, .subscription-page a:focus-visible, .subscription-page input:focus-visible {
    outline: 3px solid #76a9fa;
    outline-offset: 2px;
}
@media (max-width: 1280px) {
    .subscription-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .subscription-layout { grid-template-columns: 1fr; }
    .subscription-secondary { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 767px) {
    .subscription-hero { padding: 24px 18px 30px; }
    .subscription-content { padding: 18px 16px 30px; }
    .subscription-stats { gap: 10px; }
    .subscription-stats > div > div { padding: 14px; }
    .subscription-stats > div > div > div { gap: 10px; }
    .subscription-stats > div > div > div > div:first-child { flex-basis: 36px; height: 36px; width: 36px; }
    .subscription-stats p:nth-child(2) { font-size: 19px; }
    .subscription-secondary { display: flex; }
    .subscription-steps { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 420px) {
    #planCardsGrid { grid-template-columns: 1fr; }
    .subscription-page .plan-btn { min-height: 0; }
    .subscription-actions button { width: 100%; }
}
/* ── Missing Tailwind utilities (not in compiled CSS) ── */
.tw-grid-cols-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.tw-grid-cols-5 { grid-template-columns: repeat(5, minmax(0, 1fr)); }
.tw-leading-none { line-height: 1; }
.tw-leading-tight { line-height: 1.25; }
.tw-select-none { user-select: none; }
.tw-transition-colors { transition-property: color, background-color, border-color; transition-timing-function: cubic-bezier(0.4,0,0.2,1); transition-duration: 150ms; }
.tw-divide-y > * + * { border-top-width: 1px; border-top-style: solid; }
.tw-divide-gray-100 > * + * { border-color: rgb(243 244 246); }
.tw-font-semibold { font-weight: 600; }
.how-to-step { min-width: 0; }
@media (min-width: 1024px) {
    .lg\:tw-w-\[60\%\] { width: 60%; }
    .lg\:tw-w-\[40\%\] { width: 40%; }
}

.subscription-details p {
    margin-bottom: 0.5rem;
    display: flex;
    align-items: center;
}

.progress {
    background-color: #e9ecef;
}

.list-group-item {
    border-left: none;
    border-right: none;
}
.list-group-item:first-child {
    border-top: none;
}
</style>
@endsection

@push('styles')
<style>
    .bg-gradient-primary {
        background: linear-gradient(135deg, #667eea, #764ba2) !important;
    }
    
    .bg-opacity-20 {
        background-color: rgba(255, 255, 255, 0.2) !important;
    }
    
    .card {
        transition: all 0.3s ease;
        border: none !important;
    }
    
    .card:hover {
        transform: translateY(-2px);
        box-shadow: 0 .5rem 1rem rgba(0, 0, 0, .15) !important;
    }
    
    .card-footer {
        border-top: none !important;
    }
    
    .btn {
        transition: all 0.2s ease;
        border-radius: 0.5rem;
        font-weight: 500;
    }
    
    .btn:hover {
        transform: translateY(-1px);
        box-shadow: 0 0.25rem 0.5rem rgba(0, 0, 0, 0.1);
    }
    
    .alert {
        border-radius: 0.75rem;
        border: none;
    }
    
    .badge {
        font-size: 0.75rem;
        padding: 0.5em 0.75em;
        border-radius: 0.5rem;
    }
    
    .form-control, .form-select {
        border-radius: 0.5rem;
        border: 1px solid #e3e6f0;
        transition: all 0.2s ease;
    }
    
    .form-control:focus, .form-select:focus {
        border-color: #4e73df;
        box-shadow: 0 0 0 0.2rem rgba(78, 115, 223, 0.1);
    }
    
    .input-group-text {
        border-radius: 0.5rem 0 0 0.5rem;
        border: 1px solid #e3e6f0;
        background-color: #f8f9fc;
    }
    
    .table th {
        font-weight: 600;
        font-size: 0.875rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #6c757d;
        border-top: none;
    }
    
    .table td {
        vertical-align: middle;
        border-top: 1px solid #f3f4f6;
    }
    
    .subscription-status.active {
        background-color: #10b981 !important;
        color: white !important;
    }
    
    .subscription-status.pending {
        background-color: #f59e0b !important;
        color: white !important;
    }
    
    .subscription-status.expired {
        background-color: #6b7280 !important;
        color: white !important;
    }
    
    .subscription-status.cancelled {
        background-color: #ef4444 !important;
        color: white !important;
    }
    
    .progress {
        height: 0.5rem;
        background-color: rgba(78, 115, 223, 0.1);
    }
    
    .progress-bar {
        background: linear-gradient(90deg, #4e73df, #667eea);
    }
    
    .toast-container {
        z-index: 9999;
    }
    
    .loading-overlay {
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background-color: rgba(0, 0, 0, 0.5);
        display: none;
        justify-content: center;
        align-items: center;
        z-index: 9999;
    }
    
    .loading-spinner {
        background-color: white;
        padding: 2rem;
        border-radius: 1rem;
        box-shadow: 0 10px 25px rgba(0, 0, 0, 0.2);
    }
    
    .plan-card {
        position: relative;
        overflow: hidden;
    }
    
    .plan-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 4px;
        background: linear-gradient(90deg, #4e73df, #667eea);
    }
    
    .plan-card.featured {
        border: 2px solid #4e73df !important;
        box-shadow: 0 0.75rem 1.5rem rgba(78, 115, 223, 0.2) !important;
    }
    
    .plan-card.featured::before {
        height: 6px;
        background: linear-gradient(90deg, #667eea, #764ba2);
    }
    
    .payment-history-card {
        max-height: 500px;
        overflow-y: auto;
    }
    
    .empty-state {
        padding: 3rem 1rem;
        text-align: center;
        color: #6c757d;
    }
    
    .empty-state i {
        font-size: 3rem;
        margin-bottom: 1rem;
        opacity: 0.5;
    }
    
    .status-indicator {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        display: inline-block;
        margin-right: 0.5rem;
    }
    
    .status-indicator.active {
        background-color: #10b981;
        box-shadow: 0 0 10px rgba(16, 185, 129, 0.5);
    }
    
    .status-indicator.pending {
        background-color: #f59e0b;
        box-shadow: 0 0 10px rgba(245, 158, 11, 0.5);
    }
    
    .status-indicator.expired {
        background-color: #6b7280;
    }
    
    .status-indicator.cancelled {
        background-color: #ef4444;
    }
    
    @media (max-width: 768px) {
        .card-body {
            padding: 1.5rem !important;
        }
        
        .container-fluid {
            padding-left: 1rem !important;
            padding-right: 1rem !important;
        }
        
        .col-lg-3, .col-md-6 {
            margin-bottom: 1rem;
        }
    }
    
    .animate-fade-in {
        animation: fadeIn 0.5s ease-in;
    }
    
    @keyframes fadeIn {
        from { opacity: 0; transform: translateY(20px); }
        to { opacity: 1; transform: translateY(0); }
    }
    
    .animate-pulse {
        animation: pulse 2s infinite;
    }
    
    @keyframes pulse {
        0%, 100% { opacity: 1; }
        50% { opacity: 0.7; }
    }
</style>
@endpush

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Add fade-in animation to cards
        const cards = document.querySelectorAll('.card');
        cards.forEach((card, index) => {
            setTimeout(() => {
                card.classList.add('animate-fade-in');
            }, index * 100);
        });
        
        // Auto-dismiss alerts after 5 seconds
        const alerts = document.querySelectorAll('.alert:not(.alert-permanent)');
        alerts.forEach(alert => {
            setTimeout(() => {
                $(alert).fadeOut(300, function() { $(this).remove(); });
            }, 5000);
        });
        
        // Add loading overlay
        const loadingOverlay = document.createElement('div');
        loadingOverlay.className = 'loading-overlay';
        loadingOverlay.innerHTML = `
            <div class="loading-spinner text-center">
                <div class="spinner-border text-primary mb-3" role="status">
                    <span class="visually-hidden">{{ __('payment.processing') }}</span>
                </div>
                <p class="mb-0 fw-medium">{{ __('payment.payment_processing') }}</p>
            </div>
        `;
        document.body.appendChild(loadingOverlay);

        // Ensure overlay is hidden by default (explicit style) to avoid flashes
        // or cases where CSS isn't applied yet causing the overlay to be visible.
        loadingOverlay.style.display = 'none';

        // Show loading overlay when payments are being processed
        window.showLoadingOverlay = function() {
            loadingOverlay.style.display = 'flex';
        };

        window.hideLoadingOverlay = function() {
            loadingOverlay.style.display = 'none';
        };
        
        // Enhanced toast notifications
        window.showToast = function(type, message, title = '') {
            const toast = document.createElement('div');
            toast.className = `toast align-items-center text-white bg-${type} border-0`;
            toast.setAttribute('role', 'alert');
            toast.innerHTML = `
                <div class="d-flex">
                    <div class="toast-body">
                        <i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-triangle'} me-2"></i>
                        ${title ? `<strong>${title}</strong><br>` : ''}${message}
                    </div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                </div>
            `;
            
            // Add to toast container or create one
            let toastContainer = document.querySelector('.toast-container');
            if (!toastContainer) {
                toastContainer = document.createElement('div');
                toastContainer.className = 'toast-container position-fixed top-0 end-0 p-3';
                document.body.appendChild(toastContainer);
            }
            
            toastContainer.appendChild(toast);
            $(toast).fadeIn(300);
            setTimeout(() => {
                $(toast).fadeOut(300, function() { $(this).remove(); });
            }, 4000);
        };
    });
</script>
@endpush