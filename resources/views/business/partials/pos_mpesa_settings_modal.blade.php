<div class="modal fade" id="pos_mpesa_settings_modal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            {!! Form::open(['route' => 'business.pos-mpesa.update', 'method' => 'post']) !!}
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title">@lang('payment.pos_mpesa_settings')</h4>
            </div>
            <div class="modal-body">
                <p class="help-block">@lang('payment.pos_mpesa_credentials_help')</p>
                <div class="form-group">
                    {!! Form::hidden('enabled', 0) !!}
                    <label for="pos_mpesa_enabled">
                        {!! Form::checkbox('enabled', 1, (bool) old('enabled', $pos_mpesa_settings->enabled ?? false), ['id' => 'pos_mpesa_enabled', 'class' => 'tw-dw-toggle tw-dw-toggle-secondary']) !!}
                        @lang('payment.pos_mpesa_enable')
                    </label>
                    <p class="help-block">@lang('payment.pos_mpesa_enable_help')</p>
                </div>
                @if($errors->posMpesa->any())
                    <div class="alert alert-danger">
                        <ul>
                            @foreach($errors->posMpesa->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                        @lang('payment.pos_mpesa_reenter_secrets')
                    </div>
                @endif
                <div class="row">
                    <div class="col-sm-6 form-group">
                        {!! Form::label('pos_mpesa_consumer_key', __('payment.consumer_key')) !!}
                        {!! Form::password('consumer_key', ['id' => 'pos_mpesa_consumer_key', 'class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                    </div>
                    <div class="col-sm-6 form-group">
                        {!! Form::label('pos_mpesa_consumer_secret', __('payment.consumer_secret')) !!}
                        {!! Form::password('consumer_secret', ['id' => 'pos_mpesa_consumer_secret', 'class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                    </div>
                    <div class="col-sm-6 form-group">
                        {!! Form::label('pos_mpesa_shortcode', __('payment.shortcode')) !!}
                        {!! Form::text('shortcode', $pos_mpesa_settings->shortcode ?? null, ['id' => 'pos_mpesa_shortcode', 'class' => 'form-control']) !!}
                    </div>
                    <div class="col-sm-6 form-group">
                        {!! Form::label('pos_mpesa_shortcode_type', __('payment.shortcode_type')) !!}
                        {!! Form::select('shortcode_type', ['paybill' => __('payment.pos_mpesa_paybill'), 'till' => __('payment.pos_mpesa_till')], $pos_mpesa_settings->shortcode_type ?? 'paybill', ['id' => 'pos_mpesa_shortcode_type', 'class' => 'form-control']) !!}
                    </div>
                    <div class="col-sm-6 form-group">
                        {!! Form::label('pos_mpesa_passkey', __('payment.passkey')) !!}
                        {!! Form::password('passkey', ['id' => 'pos_mpesa_passkey', 'class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                    </div>
                    <div class="col-sm-6 form-group">
                        {!! Form::label('pos_mpesa_callback', __('payment.callback_url')) !!}
                        {!! Form::url('callback_url', $pos_mpesa_settings->callback_url ?? null, ['id' => 'pos_mpesa_callback', 'class' => 'form-control', 'placeholder' => route('mpesa.callback')]) !!}
                    </div>
                </div>
                <h4>@lang('payment.pos_mpesa_branch_stores')</h4>
                <p class="help-block">@lang('payment.pos_mpesa_branch_help')</p>
                @foreach($pos_mpesa_locations as $location)
                    <div class="form-group">
                        <label for="pos_mpesa_store_{{ $location->id }}">{{ $location->name }} @if($location->location_id) ({{ $location->location_id }}) @endif</label>
                        {!! Form::text('store_numbers['.$location->id.']', $location->pos_mpesa_store_number, ['id' => 'pos_mpesa_store_'.$location->id, 'class' => 'form-control', 'inputmode' => 'numeric']) !!}
                    </div>
                @endforeach
                @if($pos_mpesa_settings)
                    <label>{!! Form::checkbox('clear_credentials', 1) !!} @lang('payment.pos_mpesa_clear')</label>
                @endif
                <h4>@lang('payment.c2b_setup')</h4>
                <p class="help-block">@lang('payment.c2b_setup_help')</p>
                @foreach($pos_mpesa_locations as $location)
                    <div class="form-group">
                        <strong>{{ $location->name }}</strong>
                        <span>{{ $location->pos_mpesa_c2b_shortcode }}</span>
                        <button type="button" class="btn btn-default register-c2b-callbacks"
                                data-url="{{ route('business.pos-mpesa.c2b', $location->id) }}"
                                data-confirm="@lang('payment.c2b_register_confirm')">@lang('payment.c2b_register')</button>
                        <span class="c2b-register-status" role="status" aria-live="polite"></span>
                    </div>
                @endforeach
            </div>
            @push('scripts')
            <script>
            $(document).on('click', '.register-c2b-callbacks', function () {
                var button = $(this);
                if (!window.confirm(button.data('confirm'))) return;
                button.prop('disabled', true);
                $.ajax({
                    method: 'POST',
                    url: button.data('url'),
                    data: { _token: @json(csrf_token()) },
                    dataType: 'json',
                }).done(function (data) {
                    button.siblings('.c2b-register-status').text(data.message);
                    toastr.success(data.message);
                }).fail(function (xhr) {
                    var message = xhr.responseJSON?.message || @json(__('payment.request_failed'));
                    button.siblings('.c2b-register-status').text(message);
                    toastr.error(message);
                }).always(function () {
                    button.prop('disabled', false);
                });
            });
            </script>
            @endpush
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
                <button type="submit" class="btn btn-primary">@lang('messages.save')</button>
            </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>
