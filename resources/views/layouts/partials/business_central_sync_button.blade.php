@if (auth()->user()->canSyncBusinessCentral((int) session('user.business_id')))
    <button type="button" id="bc-sync-launch"
        class="btn btn-primary btn-sm tw-whitespace-nowrap"
        data-url="{{ route('business-central.sync') }}"
        data-status-url="{{ route('business-central.sync-status') }}">
        <i class="fas fa-sync" aria-hidden="true"></i> @lang('payment.bc_sync_button')
    </button>
@endif
