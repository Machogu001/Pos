@extends('layouts.app', ['force_standard_layout' => true])

@section('title', __('lang_v1.no_location_access_found'))

@section('content')
<section class="content">
    <div class="alert alert-warning">
        {{ __('lang_v1.no_location_access_found') }}. {{ __('lang_v1.close_cash_register') }}.
    </div>
    @can('close_cash_register')
        <button type="button" class="btn btn-primary btn-modal"
            data-href="{{ action([\App\Http\Controllers\CashRegisterController::class, 'getCloseRegister']) }}"
            data-container=".close_register_modal">
            @lang('cash_register.close_register')
        </button>
        <div class="modal fade close_register_modal" tabindex="-1" role="dialog"></div>
    @endcan
</section>
@endsection
