<div class="row check_group">
    <div class="col-md-3"><h4>@lang('payment.mpesa_transactions')</h4></div>
    <div class="col-md-9">
        <div class="checkbox">
            <label>
                {!! Form::checkbox('permissions[]', 'mpesa_transactions.view', in_array('mpesa_transactions.view', $role_permissions ?? [], true), ['class' => 'input-icheck']) !!}
                @lang('payment.mpesa_transactions_permission')
            </label>
        </div>
        <p class="help-block">@lang('payment.mpesa_transactions_permission_help')</p>
        <div class="checkbox">
            <label>
                {!! Form::checkbox('permissions[]', 'mpesa_transactions.delete_failed', in_array('mpesa_transactions.delete_failed', $role_permissions ?? [], true), ['class' => 'input-icheck']) !!}
                @lang('payment.mpesa_transactions_delete_permission')
            </label>
        </div>
        <p class="help-block">@lang('payment.mpesa_transactions_delete_permission_help')</p>
    </div>
</div>
<hr>
