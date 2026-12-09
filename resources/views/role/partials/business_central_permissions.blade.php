@php
    $bcSyncEnabled = app(\App\Services\BusinessCentralSyncService::class)->enabledFor((int) session('user.business_id'));
    $bcSyncGranted = in_array('business_central.sync', $role_permissions ?? [], true);
@endphp
<div class="row check_group">
    <div class="col-md-3"><h4>Business Central</h4></div>
    <div class="col-md-9">
        <div class="checkbox">
            <label>
                {!! Form::checkbox('permissions[]', 'business_central.sync', $bcSyncGranted, [
                    'class' => 'input-icheck', 'disabled' => !$bcSyncEnabled,
                ]) !!}
                @lang('payment.bc_sync_permission')
            </label>
        </div>
        @if (!$bcSyncEnabled && $bcSyncGranted)
            {!! Form::hidden('permissions[]', 'business_central.sync') !!}
        @endif
        <p class="help-block">{{ $bcSyncEnabled ? __('payment.bc_sync_permission_help') : __('payment.bc_sync_permission_disabled') }}</p>
    </div>
</div>
<hr>
