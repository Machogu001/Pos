<div class="row">
    @php
        $quantity_length = (int) ($weighing_scale_setting['qty_length'] ?? 3);
        if (empty($weighing_scale_setting['quantity_length_includes_decimals'])) {
            $quantity_length += (int) ($weighing_scale_setting['qty_length_decimal'] ?? 2) + 1;
        }
    @endphp
    {!! Form::hidden('weighing_scale_setting[quantity_length_includes_decimals]', 1) !!}
    <div class="col-sm-12">
        <h4>
            @lang('lang_v1.weighing_scale_setting'):
            <button type="button" class="btn btn-link btn-sm p-0 text-info help-tooltip-trigger no-print"
                data-toggle="tooltip" data-placement="auto top" data-container="body" data-trigger="hover focus"
                title="{{ __('lang_v1.weighing_scale_setting_help') }}"
                aria-label="{{ __('lang_v1.weighing_scale_help_label') }}"><i class="fas fa-info-circle" aria-hidden="true"></i></button>
        </h4>
        <br/>
    </div>

    <div class="col-sm-3">
        <div class="form-group">
            {!! Form::label('label_prefix', __('lang_v1.weighing_barcode_prefix') . ':') !!}
             {!! Form::text('weighing_scale_setting[label_prefix]', isset($weighing_scale_setting['label_prefix']) ? $weighing_scale_setting['label_prefix'] : null, ['class' => 'form-control', 'id' => 'label_prefix']); !!}
        </div>
    </div>

    <div class="col-sm-3">
        <div class="form-group">
            {!! Form::label('product_sku_length', __('lang_v1.weighing_product_sku_length') . ':') !!}
            
            {!! Form::select('weighing_scale_setting[product_sku_length]', [1,2,3,4,5,6,7,8,9], isset($weighing_scale_setting['product_sku_length']) ? $weighing_scale_setting['product_sku_length'] : 4, ['class' => 'form-control select2', 'style' => 'width: 100%;', 'id' => 'product_sku_length']); !!}
        </div>
    </div>

    <div class="col-sm-3">
        <div class="form-group">
            {!! Form::label('qty_length', __('lang_v1.weighing_qty_digit_length') . ':') !!}
            
            {!! Form::select('weighing_scale_setting[qty_length]', [1,2,3,4,5,6,7,8,9], $quantity_length, ['class' => 'form-control select2', 'style' => 'width: 100%;', 'id' => 'qty_length']); !!}
        </div>
    </div>

    <div class="col-sm-3">
        <div class="form-group">
            {!! Form::label('qty_length_decimal', __('lang_v1.weighing_qty_decimal_places') . ':') !!}
            {!! Form::select('weighing_scale_setting[qty_length_decimal]', [-1 => 0, 0 => 1, 1 => 2, 2 => 3, 3 => 4], isset($weighing_scale_setting['qty_length_decimal']) ? $weighing_scale_setting['qty_length_decimal'] : 2, ['class' => 'form-control select2', 'style' => 'width: 100%;', 'id' => 'qty_length_decimal']); !!}
        </div>
    </div>
    <div class="col-sm-3">
        <div class="form-group">
            {!! Form::label('product_sku_prefix', __('lang_v1.weighing_product_sku_prefix') . ':') !!}
            <button type="button" class="btn btn-link btn-sm p-0 text-info help-tooltip-trigger no-print"
                data-toggle="tooltip" data-placement="auto top" data-container="body" data-trigger="hover focus"
                title="{{ __('lang_v1.weighing_product_sku_prefix_help') }}"
                aria-label="{{ __('lang_v1.weighing_product_sku_prefix_help_label') }}"><i class="fas fa-info-circle" aria-hidden="true"></i></button>
            {!! Form::text('weighing_scale_setting[product_sku_prefix]', $weighing_scale_setting['product_sku_prefix'] ?? '', ['class' => 'form-control', 'id' => 'product_sku_prefix']) !!}
        </div>
    </div>
</div>