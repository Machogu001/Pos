@if(!empty($pos_settings['require_pos_supervisor']))
<link rel="stylesheet" href="{{ asset('css/sweetalert2.min.css?v=' . $asset_v) }}">
<div id="pos_supervisor_approval"
     data-url="{{ route('pos.supervisor-approval') }}"
     data-transaction-id="{{ $transaction->id ?? '' }}"
     data-title="{{ __('lang_v1.pos_supervisor_title') }}"
     data-password="{{ __('lang_v1.pos_supervisor_password') }}"
     data-invalid="{{ __('lang_v1.pos_supervisor_invalid') }}"
     data-unavailable="{{ __('lang_v1.pos_supervisor_unavailable') }}"></div>
@endif
