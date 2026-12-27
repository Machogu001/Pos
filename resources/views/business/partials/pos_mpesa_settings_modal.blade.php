@php
    $defaultC2bType = strtolower(trim((string) config('mpesa.shortcode_type', 'paybill')));
    $defaultC2bType = in_array($defaultC2bType, ['paybill', 'till'], true) ? $defaultC2bType : 'paybill';
    $selectedPosMpesaType = old('shortcode_type', $pos_mpesa_settings->shortcode_type ?? $defaultC2bType);
    $posMpesaEnabled = (bool) old('enabled', $pos_mpesa_settings->enabled ?? false);
@endphp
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
                        {!! Form::select('shortcode_type', ['paybill' => __('payment.pos_mpesa_paybill'), 'till' => __('payment.pos_mpesa_till')], $selectedPosMpesaType, ['id' => 'pos_mpesa_shortcode_type', 'class' => 'form-control']) !!}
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
                <div id="pos_mpesa_paybill_children" @if($selectedPosMpesaType !== 'paybill') style="display: none" @endif>
                    {!! Form::hidden('use_child_paybills', 0) !!}
                    <label for="pos_mpesa_use_child_paybills">
                        {!! Form::checkbox('use_child_paybills', 1, (bool) old('use_child_paybills', $pos_mpesa_settings->use_child_paybills ?? false), ['id' => 'pos_mpesa_use_child_paybills', 'class' => 'tw-dw-toggle tw-dw-toggle-secondary']) !!}
                        @lang('payment.pos_mpesa_child_paybills')
                    </label>
                    <p class="help-block">@lang('payment.pos_mpesa_child_paybills_help')</p>
                    @foreach($pos_mpesa_locations as $location)
                        <div class="form-group">
                            <label for="pos_mpesa_child_paybill_{{ $location->id }}">{{ $location->name }} @if($location->location_id) ({{ $location->location_id }}) @endif</label>
                            {!! Form::text('child_paybills['.$location->id.']', $location->pos_mpesa_child_paybill, ['id' => 'pos_mpesa_child_paybill_'.$location->id, 'class' => 'form-control', 'inputmode' => 'numeric']) !!}
                        </div>
                    @endforeach
                </div>
                <div id="pos_mpesa_till_stores" @if($selectedPosMpesaType !== 'till') style="display: none" @endif>
                    <h4>@lang('payment.pos_mpesa_branch_stores')</h4>
                    <p class="help-block">@lang('payment.pos_mpesa_branch_help')</p>
                    @foreach($pos_mpesa_locations as $location)
                        <div class="form-group">
                            <label for="pos_mpesa_store_{{ $location->id }}">{{ $location->name }} @if($location->location_id) ({{ $location->location_id }}) @endif</label>
                            {!! Form::text('store_numbers['.$location->id.']', $location->pos_mpesa_store_number, ['id' => 'pos_mpesa_store_'.$location->id, 'class' => 'form-control', 'inputmode' => 'numeric']) !!}
                        </div>
                    @endforeach
                </div>
                @if($pos_mpesa_settings)
                    <label>{!! Form::checkbox('clear_credentials', 1) !!} @lang('payment.pos_mpesa_clear')</label>
                @endif
                <h4>@lang('payment.c2b_setup')</h4>
                <p class="help-block">@lang('payment.c2b_setup_help')</p>
                <p id="pos_mpesa_c2b_default_notice" class="help-block" @if($posMpesaEnabled) style="display: none" @endif>
                    {{ __('payment.c2b_default_type_notice', ['type' => $defaultC2bType === 'till' ? __('payment.pos_mpesa_till') : __('payment.pos_mpesa_paybill')]) }}
                </p>
                @php
                    $c2bSetupAvailable = \Illuminate\Support\Facades\Schema::hasColumn('business_locations', 'pos_c2b_paybill_number');
                    $savedC2bType = !empty($pos_mpesa_settings->enabled)
                        ? $pos_mpesa_settings->shortcode_type
                        : $defaultC2bType;
                @endphp
                @if(!$c2bSetupAvailable)
                    <div class="alert alert-warning">@lang('payment.c2b_setup_migration_required')</div>
                @endif
                @foreach($pos_mpesa_locations as $location)
                    <div class="form-group">
                        <strong>{{ $location->name }}</strong>
                        @if($c2bSetupAvailable)
                            <div class="c2b-paybill-setup" @if($selectedPosMpesaType !== 'paybill') style="display: none" @endif>
                                {!! Form::label('c2b_paybill_'.$location->id, __('payment.c2b_paybill_number')) !!}
                                {!! Form::text('c2b_paybill_numbers['.$location->id.']', $location->pos_c2b_paybill_number, ['id' => 'c2b_paybill_'.$location->id, 'class' => 'form-control', 'inputmode' => 'numeric']) !!}
                                <label>
                                    {!! Form::hidden('c2b_shared['.$location->id.']', 0) !!}
                                    {!! Form::checkbox('c2b_shared['.$location->id.']', 1, (bool) $location->pos_c2b_paybill_shared) !!}
                                    @lang('payment.c2b_shared_paybill')
                                </label>
                            </div>
                            <div class="c2b-till-setup" @if($selectedPosMpesaType !== 'till') style="display: none" @endif>
                                {!! Form::label('c2b_till_'.$location->id, __('payment.c2b_till_number')) !!}
                                {!! Form::text('c2b_till_numbers['.$location->id.']', $location->pos_c2b_till_number, ['id' => 'c2b_till_'.$location->id, 'class' => 'form-control', 'inputmode' => 'numeric']) !!}
                            </div>
                        @endif
                        <div>@lang('payment.c2b_registered_number'): {{ $location->pos_mpesa_c2b_shortcode ?: '—' }}</div>
                        <button type="button" class="btn btn-default register-c2b-callbacks"
                                data-url="{{ route('business.pos-mpesa.c2b', $location->id) }}"
                                data-saved-type="{{ $savedC2bType }}"
                                data-saved-number="{{ $savedC2bType === 'till' ? $location->pos_c2b_till_number : $location->pos_c2b_paybill_number }}"
                                data-saved-shared="{{ $savedC2bType === 'paybill' && $location->pos_c2b_paybill_shared ? '1' : '0' }}"
                                data-setup-available="{{ $c2bSetupAvailable ? '1' : '0' }}"
                                @if(!$c2bSetupAvailable || (!$posMpesaEnabled && $selectedPosMpesaType !== $defaultC2bType)) disabled @endif
                                data-confirm="@lang('payment.c2b_register_confirm')">@lang('payment.c2b_register')</button>
                        <span class="c2b-register-status" role="status" aria-live="polite"></span>
                    </div>
                @endforeach
            </div>
            @push('scripts')
            <script>
            var savedPosMpesaForm = $('#pos_mpesa_settings_modal form').serialize();
            function updateC2bSetupType() {
                var enabled = $('#pos_mpesa_enabled').is(':checked');
                var selectedType = $('#pos_mpesa_shortcode_type').val();
                $('#pos_mpesa_till_stores').toggle(selectedType === 'till');
                $('#pos_mpesa_paybill_children').toggle(selectedType === 'paybill');
                $('#pos_mpesa_c2b_default_notice').toggle(!enabled);
                $('.c2b-paybill-setup').toggle(selectedType === 'paybill');
                $('.c2b-till-setup').toggle(selectedType === 'till');
                $('.register-c2b-callbacks').each(function () {
                    var button = $(this);
                    button.prop('disabled', button.attr('data-setup-available') !== '1'
                        || button.data('registering') === true
                        || (!enabled && selectedType !== @json($defaultC2bType)));
                });
            }
            $(document).on('change', '#pos_mpesa_shortcode_type, #pos_mpesa_enabled', updateC2bSetupType);
            updateC2bSetupType();
            $(document).on('click', '.register-c2b-callbacks', function () {
                var button = $(this);
                if (button.prop('disabled')) return;
                var group = button.closest('.form-group');
                var type = $('#pos_mpesa_enabled').is(':checked')
                    ? $('#pos_mpesa_shortcode_type').val() : @json($defaultC2bType);
                var number = group.find(type === 'till' ? '[name^="c2b_till_numbers"]' : '[name^="c2b_paybill_numbers"]').val().trim();
                var shared = type === 'paybill' && group.find('input[type="checkbox"][name^="c2b_shared"]').is(':checked') ? '1' : '0';
                if ($('#pos_mpesa_settings_modal form').serialize() !== savedPosMpesaForm
                    || type !== button.attr('data-saved-type') || number !== button.attr('data-saved-number')
                    || shared !== button.attr('data-saved-shared')) {
                    toastr.error(@json(__('payment.c2b_save_first')));
                    return;
                }
                button.data('registering', true);
                updateC2bSetupType();
                if (typeof Swal === 'undefined' || typeof Swal.fire !== 'function') {
                    toastr.error(@json(__('payment.request_failed')));
                    button.data('registering', false);
                    updateC2bSetupType();
                    return;
                }
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'warning',
                    title: button.data('confirm'),
                    text: (type === 'till' ? @json(__('payment.c2b_till_number')) : @json(__('payment.c2b_paybill_number')))
                        + ': ' + number + (shared === '1' ? ' — ' + @json(__('payment.c2b_shared_paybill')) : ''),
                    showCancelButton: true,
                    confirmButtonText: @json(__('messages.yes')),
                    cancelButtonText: @json(__('messages.cancel')),
                    timer: 15000,
                    timerProgressBar: true,
                    topLayer: typeof HTMLElement.prototype.showPopover === 'function'
                }).then(function (result) {
                    if (!result.isConfirmed) {
                        button.data('registering', false);
                        updateC2bSetupType();
                        return;
                    }
                    $.ajax({
                        method: 'POST',
                        url: button.data('url'),
                        data: { _token: @json(csrf_token()), type: type, number: number, shared: shared },
                        dataType: 'json',
                    }).done(function (data) {
                        button.siblings('.c2b-register-status').text(data.message);
                        toastr.success(data.message);
                    }).fail(function (xhr) {
                        var message = xhr.responseJSON?.message || @json(__('payment.request_failed'));
                        button.siblings('.c2b-register-status').text(message);
                        toastr.error(message);
                    }).always(function () {
                        button.data('registering', false);
                        updateC2bSetupType();
                    });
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
