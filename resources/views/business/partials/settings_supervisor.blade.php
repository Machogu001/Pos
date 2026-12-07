<div class="pos-tab-content">
    <h4>@lang('lang_v1.pos_supervisor_settings')</h4>
    <div class="checkbox">
        <label>
            {!! Form::checkbox('pos_settings[require_pos_supervisor]', 1, !empty($pos_settings['require_pos_supervisor']), ['class' => 'input-icheck']) !!}
            @lang('lang_v1.pos_supervisor_enable')
        </label>
        @show_tooltip(__('lang_v1.pos_supervisor_settings_help'))
    </div>
</div>
