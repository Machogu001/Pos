@extends('layouts.app')

@section('title', __('payment.users_management'))

@section('content')
@php
    $isSuperadminAdminPanel = request()->routeIs('superadmin.admin.*');
    $dashboardRoute = $isSuperadminAdminPanel ? 'superadmin.admin.dashboard' : 'admin.dashboard';
    $usersIndexRoute = $isSuperadminAdminPanel ? 'superadmin.admin.users' : 'admin.users';
    $userStatusRoute = $isSuperadminAdminPanel ? 'superadmin.admin.users.update-status' : 'admin.users.update-status';
    $userShowRoute = $isSuperadminAdminPanel ? 'superadmin.admin.users.show' : 'admin.users.show';
    $userDestroyRoute = $isSuperadminAdminPanel ? 'superadmin.admin.users.destroy' : 'admin.users.destroy';
@endphp

@if($isSuperadminAdminPanel)
    @include('superadmin::layouts.nav')

    <section class="content-header">
        <div class="tw-flex tw-items-center tw-gap-3 tw-text-sm tw-text-gray-600">
            <span class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-full tw-bg-white tw-px-3 tw-py-1 tw-shadow-sm tw-ring-1 tw-ring-gray-200">
                <i class="fas fa-user-shield tw-text-primary-600"></i>
                <span>{{ __('superadmin::lang.superadmin') }}</span>
            </span>
            <span class="tw-text-gray-400">/</span>
            <span class="tw-font-medium tw-text-gray-700">{{ __('payment.users_management') }}</span>
        </div>
    </section>

    <section class="content">
@endif

<div class="dashboard-wrapper users-page" style="max-width: 100%; overflow-x: hidden; padding: 1.5rem; margin: 0 auto;">

    <div class="users-hero tw-mb-5 tw-overflow-hidden tw-rounded-2xl tw-border tw-border-slate-200 tw-bg-white">
        <div class="tw-grid tw-grid-cols-1 lg:tw-grid-cols-[minmax(0,1fr)_220px]">
            <div class="users-hero-intro tw-p-5 md:tw-p-6">
                <div class="users-hero-layout sm:tw-flex sm:tw-items-start sm:tw-justify-between sm:tw-gap-6">
                    <div class="tw-max-w-2xl">
                        <span class="tw-inline-flex tw-items-center tw-gap-2 tw-rounded-full tw-px-3 tw-py-1 tw-text-xs tw-font-semibold tw-uppercase tw-tracking-[0.18em] tw-text-white" style="background: rgba(255,255,255,0.16); border: 1px solid rgba(255,255,255,0.20);">
                            <i class="fas fa-users"></i>
                            User oversight
                        </span>
                        <h1 class="tw-mt-3 tw-text-2xl tw-font-semibold tw-tracking-tight tw-text-white md:tw-text-3xl">
                            {{ __('payment.users_management') }}
                        </h1>
                        <p class="tw-mt-2 tw-max-w-2xl tw-text-sm tw-leading-6 tw-text-white" style="opacity: 0.94;">
                            {{ __('payment.total_users', ['count' => $users->total()]) }}. Review account status, business assignments, and latest subscription activity.
                        </p>
                    </div>
                    <div class="users-hero-actions tw-mt-4 sm:tw-mt-0 tw-flex tw-flex-wrap tw-gap-2 sm:tw-justify-end">
                        <button type="button" id="openUsersFiltersModal" class="tw-inline-flex tw-items-center tw-justify-center tw-gap-2 tw-rounded-xl tw-bg-white tw-px-4 tw-py-2.5 tw-text-sm tw-font-semibold tw-text-slate-900 tw-shadow-sm hover:tw-bg-slate-100">
                            <i class="fas fa-filter"></i> {{ __('payment.filters') }}
                        </button>
                        <a href="{{ route($dashboardRoute) }}"
                           class="tw-inline-flex tw-items-center tw-justify-center tw-gap-2 tw-rounded-xl tw-bg-white/12 tw-px-4 tw-py-2.5 tw-text-sm tw-font-semibold tw-text-white tw-ring-1 tw-ring-white/20 hover:tw-bg-white/18">
                            <i class="fas fa-arrow-left"></i> {{ __('payment.dashboard') }}
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Success/Error Messages -->
    @if(session('success'))
        <div class="tw-mb-5 tw-overflow-hidden tw-rounded-2xl tw-border tw-border-emerald-200 tw-bg-gradient-to-r tw-from-emerald-50 tw-via-white tw-to-teal-50 tw-shadow-sm" role="alert">
            <div class="tw-flex tw-flex-col tw-gap-4 tw-p-4 sm:tw-flex-row sm:tw-items-center sm:tw-justify-between sm:tw-p-5">
                <div class="tw-flex tw-items-start tw-gap-3">
                    <span class="tw-inline-flex tw-h-11 tw-w-11 tw-shrink-0 tw-items-center tw-justify-center tw-rounded-2xl tw-bg-emerald-500 tw-text-white tw-shadow-sm">
                        <i class="fas fa-check"></i>
                    </span>
                    <div>
                        <p class="tw-mb-1 tw-text-sm tw-font-semibold tw-uppercase tw-tracking-[0.18em] tw-text-emerald-700">Update applied</p>
                        <p class="tw-mb-0 tw-text-sm tw-leading-6 tw-text-slate-700">{{ session('success') }}</p>
                    </div>
                </div>
                <button type="button" class="btn-close tw-self-start sm:tw-self-center" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        </div>
    @endif

    @if(session('error'))
        <div class="tw-mb-5 tw-overflow-hidden tw-rounded-2xl tw-border tw-border-rose-200 tw-bg-gradient-to-r tw-from-rose-50 tw-via-white tw-to-orange-50 tw-shadow-sm" role="alert">
            <div class="tw-flex tw-flex-col tw-gap-4 tw-p-4 sm:tw-flex-row sm:tw-items-center sm:tw-justify-between sm:tw-p-5">
                <div class="tw-flex tw-items-start tw-gap-3">
                    <span class="tw-inline-flex tw-h-11 tw-w-11 tw-shrink-0 tw-items-center tw-justify-center tw-rounded-2xl tw-bg-rose-500 tw-text-white tw-shadow-sm">
                        <i class="fas fa-exclamation"></i>
                    </span>
                    <div>
                        <p class="tw-mb-1 tw-text-sm tw-font-semibold tw-uppercase tw-tracking-[0.18em] tw-text-rose-700">Action needs attention</p>
                        <p class="tw-mb-0 tw-text-sm tw-leading-6 tw-text-slate-700">{{ session('error') }}</p>
                    </div>
                </div>
                <button type="button" class="btn-close tw-self-start sm:tw-self-center" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        </div>
    @endif

    <!-- Quick Stats -->
    <div class="users-stats tw-grid tw-grid-cols-1 tw-gap-4 sm:tw-grid-cols-2 xl:tw-grid-cols-4 sm:tw-gap-5 tw-mb-5">
        <div class="tw-transition-all tw-duration-200 tw-bg-white tw-shadow-sm hover:tw-shadow-md tw-rounded-xl hover:tw--translate-y-0.5 tw-ring-1 tw-ring-gray-200">
            <div class="tw-p-4 sm:tw-p-5">
                <div class="tw-flex tw-items-center tw-gap-4">
                    <div class="tw-inline-flex tw-items-center tw-justify-center tw-w-12 tw-h-12 tw-rounded-full tw-shrink-0 tw-bg-blue-100 tw-text-blue-600">
                        <i class="fas fa-users fa-lg"></i>
                    </div>
                    <div class="tw-flex-1 tw-min-w-0">
                        <p class="tw-text-sm tw-font-medium tw-text-gray-500 tw-truncate">{{ __('payment.total') }}</p>
                        <p class="tw-mt-0.5 tw-text-gray-900 tw-text-2xl tw-truncate tw-font-semibold tw-tracking-tight tw-font-mono">
                            {{ $stats['total'] ?? 0 }}
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <div class="tw-transition-all tw-duration-200 tw-bg-white tw-shadow-sm hover:tw-shadow-md tw-rounded-xl hover:tw--translate-y-0.5 tw-ring-1 tw-ring-gray-200">
            <div class="tw-p-4 sm:tw-p-5">
                <div class="tw-flex tw-items-center tw-gap-4">
                    <div class="tw-inline-flex tw-items-center tw-justify-center tw-w-12 tw-h-12 tw-rounded-full tw-shrink-0 tw-bg-green-100 tw-text-green-600">
                        <i class="fas fa-check-circle fa-lg"></i>
                    </div>
                    <div class="tw-flex-1 tw-min-w-0">
                        <p class="tw-text-sm tw-font-medium tw-text-gray-500 tw-truncate">{{ __('payment.active') }}</p>
                        <p class="tw-mt-0.5 tw-text-gray-900 tw-text-2xl tw-truncate tw-font-semibold tw-tracking-tight tw-font-mono">
                            {{ $stats['active'] ?? 0 }}
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <div class="tw-transition-all tw-duration-200 tw-bg-white tw-shadow-sm hover:tw-shadow-md tw-rounded-xl hover:tw--translate-y-0.5 tw-ring-1 tw-ring-gray-200">
            <div class="tw-p-4 sm:tw-p-5">
                <div class="tw-flex tw-items-center tw-gap-4">
                    <div class="tw-inline-flex tw-items-center tw-justify-center tw-w-12 tw-h-12 tw-rounded-full tw-shrink-0 tw-bg-yellow-100 tw-text-yellow-600">
                        <i class="fas fa-pause-circle fa-lg"></i>
                    </div>
                    <div class="tw-flex-1 tw-min-w-0">
                        <p class="tw-text-sm tw-font-medium tw-text-gray-500 tw-truncate">{{ __('payment.inactive') }}</p>
                        <p class="tw-mt-0.5 tw-text-gray-900 tw-text-2xl tw-truncate tw-font-semibold tw-tracking-tight tw-font-mono">
                            {{ $stats['inactive'] ?? 0 }}
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <div class="tw-transition-all tw-duration-200 tw-bg-white tw-shadow-sm hover:tw-shadow-md tw-rounded-xl hover:tw--translate-y-0.5 tw-ring-1 tw-ring-gray-200">
            <div class="tw-p-4 sm:tw-p-5">
                <div class="tw-flex tw-items-center tw-gap-4">
                    <div class="tw-inline-flex tw-items-center tw-justify-center tw-w-12 tw-h-12 tw-rounded-full tw-shrink-0 tw-bg-red-100 tw-text-red-600">
                        <i class="fas fa-times-circle fa-lg"></i>
                    </div>
                    <div class="tw-flex-1 tw-min-w-0">
                        <p class="tw-text-sm tw-font-medium tw-text-gray-500 tw-truncate">{{ __('payment.terminated') }}</p>
                        <p class="tw-mt-0.5 tw-text-gray-900 tw-text-2xl tw-truncate tw-font-semibold tw-tracking-tight tw-font-mono">
                            {{ $stats['terminated'] ?? 0 }}
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card users-table-card shadow-sm rounded-3 border-0">
        <div class="users-table-heading">
            <div>
                <h2>{{ __('payment.users_management') }}</h2>
                <p>{{ __('payment.total_users', ['count' => $users->total()]) }}</p>
            </div>
            <button type="button" class="users-table-filter" onclick="$('#filtersModal').modal('show')">
                <i class="fas fa-filter" aria-hidden="true"></i> {{ __('payment.filters') }}
            </button>
        </div>
        <div class="card-body p-0">
            <!-- Users Table -->
            <p class="users-scroll-hint">{{ __('payment.users_scroll_hint') }}</p>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4" style="width: 50px;">
                                <input type="checkbox" id="selectAll" class="form-check-input" aria-label="{{ __('payment.select_all_users') }}">
                            </th>
                            <th style="min-width: 250px;">{{ __('payment.user') }}</th>
                            <th style="min-width: 150px;">{{ __('payment.business') }}</th>
                            <th style="min-width: 120px;">{{ __('payment.username') }}</th>
                            <th style="width: 150px;">{{ __('payment.subscriptions') }}</th>
                            <th style="width: 150px;">{{ __('payment.status') }}</th>
                            <th style="width: 150px;">{{ __('payment.last_login') }}</th>
                            <th style="width: 120px;">{{ __('payment.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($users ?? [] as $user)
                        <tr class="align-middle">
                            <td class="ps-4">
                                <input type="checkbox" class="form-check-input user-checkbox" value="{{ $user->id }}" aria-label="{{ __('payment.select_user') }}: {{ $user->username }}">
                            </td>
                            <td>
                                <div class="users-identity">
                                    <div class="users-avatar">
                                        {{ substr($user->name ?? 'U', 0, 1) }}
                                    </div>
                                    <div class="users-identity-details">
                                        <div class="tw-font-medium tw-text-gray-900 tw-truncate">{{ $user->name }}</div>
                                        <div class="tw-text-sm tw-text-gray-500 tw-truncate">{{ $user->email }}</div>
                                        <div class="tw-text-xs tw-text-gray-400">{{ __('payment.id') }}: {{ $user->id }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                @if($user->business)
                                    <span class="badge bg-info text-white px-2 py-1">{{ $user->business->name }}</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td>
                                <span class="text-gray-700">{{ $user->username ?? '—' }}</span>
                            </td>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge bg-secondary px-2 py-1">{{ $user->subscriptions_count ?? 0 }}</span>
                                    @if($user->subscriptions_count > 0)
                                        <small class="text-muted">{{ __('payment.last') }}: {{ optional($user->latest_subscription)->created_at->diffForHumans() ?? '—' }}</small>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <form action="{{ route($userStatusRoute, ['user' => $user->id]) }}" method="POST" class="user-status-form">
                                    @csrf
                                    @method('PATCH')
                                    <select name="status" 
                                        class="form-select form-select-sm user-status" 
                                        data-user-id="{{ $user->id }}"
                                        onchange="this.form.submit()"
                                        title="{{ __('payment.change_status') }}" aria-label="{{ __('payment.change_status') }}: {{ $user->username }}">
                                        <option value="active" {{ $user->status == 'active' ? 'selected' : '' }}>{{ __('payment.active') }}</option>
                                        <option value="inactive" {{ $user->status == 'inactive' ? 'selected' : '' }}>{{ __('payment.inactive') }}</option>
                                        <option value="terminated" {{ $user->status == 'terminated' ? 'selected' : '' }}>{{ __('payment.terminated') }}</option>
                                    </select>
                                </form>
                            </td>
                            <td>
                                @if($user->last_login_at)
                                    <span class="text-muted" title="{{ $user->last_login_at->format('M d, Y H:i') }}">
                                        {{ $user->last_login_at->diffForHumans() }}
                                    </span>
                                @else
                                    <span class="text-muted">{{ __('payment.never') }}</span>
                                @endif
                            </td>
                            <td>
                                <div class="btn-group btn-group-sm">
                                    <a href="{{ route($userShowRoute, ['user' => $user->id]) }}" 
                                       class="btn btn-info" 
                                       title="{{ __('payment.view_details') }}" aria-label="{{ __('payment.view_details') }}: {{ $user->username }}">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                    <button class="btn btn-outline-secondary dropdown-toggle" 
                                            type="button" 
                                            data-bs-toggle="dropdown" aria-label="{{ __('payment.actions') }}: {{ $user->username }}">
                                        <i class="fas fa-ellipsis-v"></i>
                                    </button>
                                    <ul class="dropdown-menu">
                                        <li>
                                            <a class="dropdown-item" href="#">
                                                <i class="fas fa-envelope me-2"></i>{{ __('payment.send_email') }}
                                            </a>
                                        </li>
                                        <li>
                                            <a class="dropdown-item" href="#">
                                                <i class="fas fa-file-invoice me-2"></i>{{ __('payment.view_invoices') }}
                                            </a>
                                        </li>
                                        <li><hr class="dropdown-divider"></li>
                                        <li>
                                            <form action="{{ route($userDestroyRoute, ['user' => $user->id]) }}" 
                                                  method="POST" 
                                                  class="d-inline delete-form">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="dropdown-item text-danger">
                                                    <i class="fas fa-trash me-2"></i>{{ __('payment.delete_user') }}
                                                </button>
                                            </form>
                                        </li>
                                    </ul>
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="8" class="text-center py-4">
                                <i class="fas fa-users fa-3x text-muted mb-3"></i>
                                <p class="text-muted">{{ __('payment.no_users_found') }}</p>
                                <a href="#" class="btn btn-primary btn-sm">
                                    <i class="fas fa-plus me-1"></i> {{ __('payment.add_new_user') }}
                                </a>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- Bulk Actions -->
            <div class="users-table-footer d-flex justify-content-between align-items-center p-3 bg-light">
                <div>
                    <select class="form-select form-select-sm me-2" style="width: auto;" id="bulkAction" aria-label="{{ __('payment.bulk_actions') }}">
                        <option value="">{{ __('payment.bulk_actions') }}</option>
                        <option value="activate">{{ __('payment.activate_selected') }}</option>
                        <option value="deactivate">{{ __('payment.deactivate_selected') }}</option>
                        <option value="terminate">{{ __('payment.terminate_selected') }}</option>
                        <option value="delete">{{ __('payment.delete_selected') }}</option>
                    </select>
                    <button class="btn btn-sm btn-outline-primary" id="applyBulkAction">{{ __('payment.apply') }}</button>
                </div>
                
                @if($users?->count() > 0)
                <div class="d-flex align-items-center">
                    <span class="text-muted me-3">{{ __('payment.showing_entries', ['from' => $users->firstItem(), 'to' => $users->lastItem(), 'total' => $users->total()]) }}</span>
                    {{ $users->links() }}
                </div>
                @endif
            </div>
        </div>
    </div>
</div>

<!-- Filters Modal -->
<div class="modal fade users-filters-modal" id="filtersModal" tabindex="-1" aria-labelledby="usersFiltersModalTitle">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="usersFiltersModalTitle"><i class="fas fa-filter" aria-hidden="true"></i> {{ __('payment.filter_users') }}</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <form method="GET" action="{{ route($usersIndexRoute) }}">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="users-filter-status">{{ __('payment.status') }}</label>
                            <select class="form-select" id="users-filter-status" name="status">
                                <option value="">{{ __('payment.all_statuses') }}</option>
                                <option value="active" {{ request('status') == 'active' ? 'selected' : '' }}>{{ __('payment.active') }}</option>
                                <option value="inactive" {{ request('status') == 'inactive' ? 'selected' : '' }}>{{ __('payment.inactive') }}</option>
                                <option value="terminated" {{ request('status') == 'terminated' ? 'selected' : '' }}>{{ __('payment.terminated') }}</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="users-filter-business">{{ __('payment.business') }}</label>
                            <select class="form-select" id="users-filter-business" name="business_id">
                                <option value="">{{ __('payment.all_businesses') }}</option>
                                @foreach($businesses ?? [] as $business)
                                    <option value="{{ $business->id }}" {{ request('business_id') == $business->id ? 'selected' : '' }}>
                                        {{ $business->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="users-filter-sort">{{ __('payment.sort_by') }}</label>
                            <select class="form-select" id="users-filter-sort" name="sort">
                                <option value="newest" {{ request('sort') == 'newest' ? 'selected' : '' }}>{{ __('payment.newest_first') }}</option>
                                <option value="oldest" {{ request('sort') == 'oldest' ? 'selected' : '' }}>{{ __('payment.oldest_first') }}</option>
                                <option value="name" {{ request('sort') == 'name' ? 'selected' : '' }}>{{ __('payment.name_az') }}</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="users-filter-per-page">{{ __('payment.results_per_page') }}</label>
                            <select class="form-select" id="users-filter-per-page" name="per_page">
                                <option value="10" {{ request('per_page') == 10 ? 'selected' : '' }}>10</option>
                                <option value="25" {{ request('per_page') == 25 ? 'selected' : '' }}>25</option>
                                <option value="50" {{ request('per_page') == 50 ? 'selected' : '' }}>50</option>
                                <option value="100" {{ request('per_page') == 100 ? 'selected' : '' }}>100</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <a href="{{ route($usersIndexRoute) }}" class="btn btn-secondary">{{ __('payment.clear_filters') }}</a>
                        <button type="submit" class="btn btn-primary">{{ __('payment.apply_filters') }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@if($isSuperadminAdminPanel)
    </section>
@endif
@endsection

@section('styles')
<style>
.users-page { --users-ink: #163047; --users-muted: #617589; }
.users-hero { border: 0; border-radius: 18px; box-shadow: 0 12px 30px rgba(15, 72, 81, .16); margin-bottom: 22px; overflow: hidden; }
.users-hero-intro { background: linear-gradient(115deg, #103b50, #126e70 65%, #158a76); padding: 32px; }
.users-hero-layout { align-items: flex-start; display: flex; gap: 20px; justify-content: space-between; }
.users-hero-intro h1 { color: #fff; font-size: clamp(26px, 2.3vw, 34px); line-height: 1.2; margin: 15px 0 8px; }
.users-hero-intro p { color: #e0ecfc; line-height: 1.6; margin-bottom: 0; max-width: 650px; }
.users-hero-intro .tw-max-w-2xl > span { align-items: center; border-radius: 999px; color: #fff; display: inline-flex; font-size: 11px; font-weight: 700; gap: 8px; letter-spacing: .08em; padding: 5px 10px; text-transform: uppercase; }
.users-hero-actions { display: flex; flex-wrap: wrap; gap: 10px; margin: 0; }
.users-hero-actions a, .users-hero-actions button { align-items: center; border: 1px solid rgba(255,255,255,.3); border-radius: 9px; display: inline-flex; font-size: 13px; font-weight: 700; gap: 8px; justify-content: center; min-height: 40px; padding: 9px 14px; text-decoration: none; }
.users-hero-actions button { background: #fff; color: #145c60; }
.users-hero-actions a { background: rgba(255,255,255,.12); color: #fff; }
.users-stats { display: grid; gap: 16px; grid-template-columns: repeat(4, minmax(0, 1fr)); margin-bottom: 24px; }
.users-stats > div { background: #fff; border: 1px solid #dce8e8; border-radius: 16px; box-shadow: 0 5px 18px rgba(21,65,75,.06); min-width: 0; }
.users-stats > div > div { padding: 20px; }
.users-stats > div > div > div { align-items: center; display: flex; gap: 14px; }
.users-stats > div > div > div > div:first-child { align-items: center; border-radius: 13px; display: inline-flex; flex: 0 0 46px; height: 46px; justify-content: center; width: 46px; }
.users-stats > div:nth-child(1) > div > div > div:first-child { background: #e3f2ff; color: #2672bd; }
.users-stats > div:nth-child(2) > div > div > div:first-child { background: #ddf7e9; color: #188452; }
.users-stats > div:nth-child(3) > div > div > div:first-child { background: #fff2d6; color: #a56a0a; }
.users-stats > div:nth-child(4) > div > div > div:first-child { background: #ffe8e5; color: #c44a42; }
.users-stats p { margin: 0; white-space: normal; }
.users-stats p:first-child { color: var(--users-muted); font-size: 12px; font-weight: 600; }
.users-stats p:last-child { color: var(--users-ink); font-family: inherit; font-size: 24px; font-weight: 700; line-height: 1.3; margin-top: 4px; }
.users-table-card { background: #fff; border: 1px solid #dce8e8 !important; border-radius: 16px !important; box-shadow: 0 8px 26px rgba(21,65,75,.06); overflow: hidden; }
.users-table-heading { align-items: center; border-bottom: 1px solid #e4eeee; display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; padding: 20px 24px; }
.users-table-heading h2 { color: var(--users-ink); font-size: 18px; font-weight: 700; margin: 0; }
.users-table-heading p { color: var(--users-muted); font-size: 12px; margin: 5px 0 0; }
.users-table-filter { align-items: center; background: #eff8f6; border: 1px solid #cbe8e0; border-radius: 9px; color: #126c5a; display: inline-flex; gap: 8px; font-size: 13px; font-weight: 700; padding: 8px 12px; }
.users-table-filter:hover { background: #ddf2eb; }
.users-scroll-hint { display: none; }
.users-table-card .table-responsive { overflow-x: auto; }
.users-table-card table { min-width: 1100px; }
.users-table-card th { background: #f3f8f8; color: #60768a; font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
.users-table-card th, .users-table-card td { padding-bottom: 16px; padding-top: 16px; vertical-align: middle; }
.users-table-card td { border-top: 1px solid #edf2f2; }
.users-identity { align-items: center; display: flex; gap: 12px; }
.users-avatar { align-items: center; background: #e2f2ef; border-radius: 12px; color: #147461; display: flex; flex: 0 0 40px; font-size: 15px; font-weight: 700; height: 40px; justify-content: center; width: 40px; }
.users-identity-details { min-width: 0; }
.users-identity-details > div:first-child { color: #18384b; font-size: 14px; font-weight: 700; }
.users-identity-details > div:not(:first-child) { color: #718496; font-size: 12px; }
.users-table-footer { align-items: center; display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; padding: 16px 24px; }
.users-table-footer > div { align-items: center; display: flex; flex-wrap: wrap; gap: 8px; }
.users-page #applyBulkAction { background: #147e69; border: 1px solid #147e69; border-radius: 8px; color: #fff; padding: 7px 14px; }
.users-page select, .users-filters-modal select { border: 1px solid #cddbdc; border-radius: 8px; padding: 7px 10px; }
.users-page select option, .users-filters-modal select option { background: #fff; color: #172b4d; }
.users-page #bulkAction, .users-filters-modal select { background: #fff; color: #172b4d; }
.users-filters-modal .modal-content { border: 0; border-radius: 16px; overflow: hidden; }
.users-filters-modal .modal-header { align-items: center; background: linear-gradient(115deg, #103b50, #126e70); border: 0; display: flex; justify-content: space-between; padding: 20px 24px; }
.users-filters-modal .modal-title, .users-filters-modal .close { color: #fff; opacity: 1; text-shadow: none; }
.users-filters-modal .modal-title { font-size: 18px; font-weight: 700; }
.users-filters-modal .modal-title i { margin-right: 8px; }
.users-filters-modal .modal-body { background: #f5f9f9; padding: 20px 24px; }
.users-filters-modal label { color: #344b5b; display: block; font-size: 13px; margin: 0 0 7px; }
.users-filters-modal .row > div { margin-bottom: 16px; }
.users-filters-modal select { display: block; height: 40px; width: 100%; }
.users-filters-modal .modal-footer { border-top: 1px solid #dce8e8; padding: 16px 0 0; }
.users-page button:focus-visible, .users-page a:focus-visible, .users-page select:focus-visible, .users-page input:focus-visible { outline: 3px solid #76a9fa; outline-offset: 2px; }
@media (max-width: 1100px) { .users-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 767px) {
    .users-page { padding: 1rem !important; }
    .users-hero-intro { padding: 24px 20px; }
    .users-hero-layout { flex-direction: column; }
    .users-stats { gap: 10px; }
    .users-stats > div > div { padding: 14px; }
    .users-table-heading { padding: 16px; }
    .users-scroll-hint { color: #617589; display: block; font-size: 12px; margin: 0; padding: 10px 16px; }
    .users-table-footer { padding: 14px 16px; }
    .users-filters-modal .modal-header, .users-filters-modal .modal-body { padding: 16px; }
}

.avatar-sm {
    width: 40px;
    height: 40px;
    font-weight: 600;
    font-size: 16px;
}

.user-status {
    transition: all 0.3s ease;
    cursor: pointer;
    min-width: 120px;
}

.user-status.active {
    background: #e5f7ed !important;
    color: #17653c !important;
    border-color: #b6e4c9;
}

.user-status.inactive {
    background: #fff3dc !important;
    color: #79500d !important;
    border-color: #f1d59d;
}

.user-status.terminated {
    background: #ffebe8 !important;
    color: #9c2c28 !important;
    border-color: #f2beb8;
}

.table-hover tbody tr:hover {
    background-color: rgba(13, 110, 253, 0.04) !important;
}

.badge {
    font-weight: 500;
}

.card-header {
    border-bottom: 1px solid rgba(0,0,0,0.08);
}

/* Bulk action button styling */
#applyBulkAction:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

/* Checkbox styling */
.form-check-input:indeterminate {
    background-color: #0d6efd;
    border-color: #0d6efd;
}

/* Loading spinner */
.spinner-border-sm {
    width: 1rem;
    height: 1rem;
}

/* Toast notifications */
.toast-container {
    z-index: 1055;
}
</style>
@endsection

@push('scripts')
<script>
// Define language strings for JavaScript
const Lang = {
    get: function(key, params = {}) {
        const translations = {
            // Status update
            'payment.updating': 'Updating...',
            'payment.success': 'Success',
            'payment.error': 'Error',
            'payment.warning': 'Warning',
            'payment.status_updated_successfully': 'User status updated successfully',
            'payment.update_failed': 'Failed to update status',
            'payment.something_wrong': 'Something went wrong. Please try again.',
            
            // Bulk actions
            'payment.select_action_users': 'Please select an action and at least one user',
            'payment.confirm_delete_users': 'Are you sure you want to delete {count} user(s)? This action cannot be undone.',
            'payment.confirm_terminate_users': 'Are you sure you want to terminate {count} user(s)?',
            'payment.processing': 'Processing...',
            'payment.bulk_action_failed': 'Failed to process bulk action',
            
            // Delete confirmation
            'payment.confirm_delete_user': 'Are you sure you want to delete this user? This action cannot be undone.'
        };
        
        let message = translations[key] || key;
        
        // Replace placeholders with actual values
        for (const [param, value] of Object.entries(params)) {
            message = message.replace(`{${param}}`, value);
            message = message.replace(`:${param}`, value);
        }
        
        return message;
    }
};

$(document).ready(function() {
    // Initialize status dropdown colors
    function updateSelectColor(selectEl, status) {
        selectEl.removeClass("active inactive terminated")
                .addClass(status);
    }

    $('.user-status').each(function() {
        updateSelectColor($(this), $(this).val());
        $(this).data('original-value', $(this).val());
    });

    // Select all checkbox
    $('#selectAll').on('change', function() {
        $('.user-checkbox').prop('checked', this.checked);
        toggleBulkActionButton();
    });

    // Individual checkbox change
    $('.user-checkbox').on('change', function() {
        toggleBulkActionButton();
        // Update select all checkbox state
        const allChecked = $('.user-checkbox:checked').length === $('.user-checkbox').length;
        const someChecked = $('.user-checkbox:checked').length > 0;
        $('#selectAll').prop('checked', allChecked);
        $('#selectAll').prop('indeterminate', someChecked && !allChecked);
    });

    // Toggle bulk action button based on selection
    function toggleBulkActionButton() {
        const hasSelection = $('.user-checkbox:checked').length > 0;
        const hasAction = $('#bulkAction').val() !== '';
        $('#applyBulkAction').prop('disabled', !(hasSelection && hasAction));
    }

    // Bulk action selection change
    $('#bulkAction').on('change', toggleBulkActionButton);

    // Bulk actions - FIXED: Now properly handles the click event
    $('#applyBulkAction').on('click', async function() {
        const action = $('#bulkAction').val();
        const selectedUsers = $('.user-checkbox:checked').map(function() {
            return $(this).val();
        }).get();

        if (!action || selectedUsers.length === 0) {
            showToast(Lang.get('payment.warning'), Lang.get('payment.select_action_users'), 'warning');
            return;
        }

        // Confirm destructive actions
        if (['terminate', 'delete'].includes(action)) {
            const confirmMessage = action === 'delete' 
                ? Lang.get('payment.confirm_delete_users', {count: selectedUsers.length})
                : Lang.get('payment.confirm_terminate_users', {count: selectedUsers.length});
            
            if (!await window.confirmAction(confirmMessage)) {
                return;
            }
        }

        // Show loading state
        const button = $(this);
        const originalText = button.html();
        button.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status"></span> ' + Lang.get('payment.processing'));

        $.ajax({
            url: '{{ route("admin.users.bulk-action") }}',
            method: 'POST',
            data: {
                action: action,
                users: selectedUsers,
                _token: $('meta[name="csrf-token"]').attr('content')
            },
            success: function(response) {
                if (response.success) {
                    showToast(Lang.get('payment.success'), response.message, 'success');
                    // Reload page after a short delay to see changes
                    setTimeout(() => {
                        window.location.reload();
                    }, 1500);
                } else {
                    showToast(Lang.get('payment.error'), response.message || Lang.get('payment.bulk_action_failed'), 'error');
                    button.prop('disabled', false).html(originalText);
                }
            },
            error: function(xhr) {
                showToast(Lang.get('payment.error'), xhr.responseJSON?.message || Lang.get('payment.something_wrong'), 'error');
                button.prop('disabled', false).html(originalText);
            }
        });
    });

    // Delete confirmation
    $('.delete-form').on('submit', async function(e) {
        e.preventDefault();
        if (await window.confirmAction(Lang.get('payment.confirm_delete_user'))) {
            HTMLFormElement.prototype.submit.call(this);
        }
    });

    // Toast notification function
    function showToast(title, message, type = 'info') {
        // Create toast element if it doesn't exist
        if ($('#toastContainer').length === 0) {
            $('body').append('<div id="toastContainer" class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 1055"></div>');
        }

        const toastId = 'toast-' + Date.now();
        const toastHtml = `
            <div id="${toastId}" class="toast align-items-center text-white bg-${type}" role="alert">
                <div class="d-flex">
                    <div class="toast-body">
                        <strong>${title}</strong>: ${message}
                    </div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                </div>
            </div>
        `;

        $('#toastContainer').append(toastHtml);
        
        // Initialize Bootstrap toast
        const toastElement = new bootstrap.Toast(document.getElementById(toastId));
        toastElement.show();

        // Remove toast after it's hidden
        document.getElementById(toastId).addEventListener('hidden.bs.toast', function () {
            this.remove();
        });
    }

    // Initialize tooltips
    $('[title]').tooltip();

    $('#openUsersFiltersModal').on('click', function(e) {
        e.preventDefault();
        $('#filtersModal').modal('show');
    });
    
    // Initialize the button state on page load
    toggleBulkActionButton();
});
</script>
@endpush