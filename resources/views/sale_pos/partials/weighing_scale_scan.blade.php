@if (!empty($pos_settings['enable_weighing_scale']))
    <input type="hidden" id="weighing_scale_scan_enabled"
        data-prefix="{{ session('business.weighing_scale_setting.label_prefix', '') }}"
        data-custom-length="{{ !empty(session('business.weighing_scale_setting.quantity_length_includes_decimals')) ? 1 : 0 }}">
@endif
