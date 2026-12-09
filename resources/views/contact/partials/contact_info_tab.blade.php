<span id="view_contact_page"></span>
<div class="row">
    <div class="col-md-12">
        @if(in_array($contact->type, ['customer', 'both']) && auth()->user()->can('customer.update'))
            <div class="col-sm-12">
                <form method="POST" action="{{ route('contacts.pos-default', $contact->id) }}">
                    @csrf
                    @php $is_pos_default = (int) $pos_default_customer_id === (int) $contact->id; @endphp
                    <input type="hidden" name="enabled" value="{{ $is_pos_default ? 0 : 1 }}">
                    <button type="submit" class="btn {{ $is_pos_default ? 'btn-primary' : 'btn-default' }}"
                        role="switch" aria-checked="{{ $is_pos_default ? 'true' : 'false' }}"
                        @if(!$is_pos_default && $contact->contact_status !== 'active') disabled @endif>
                        @lang('contact.pos_default_customer'): {{ $is_pos_default ? __('messages.yes') : __('messages.no') }}
                    </button>
                    <x-help-tooltip :label="__('contact.pos_default_customer')" :message="__('contact.pos_default_customer_help')" />
                </form>
                @if(!empty($pos_default_locations) && count($pos_default_locations))
                    <form method="POST" action="{{ route('contacts.pos-default-locations', $contact->id) }}" class="form-group" style="max-width: 320px;">
                        @csrf
                        {!! Form::label('pos_default_locations', __('contact.pos_default_locations')) !!}
                        <x-help-tooltip :label="__('contact.pos_default_locations')" :message="__('contact.pos_default_locations_help')" />
                        {!! Form::select('locations[]', $pos_default_locations, $pos_default_location_ids ?? [], [
                            'id' => 'pos_default_locations', 'class' => 'form-control select2', 'multiple' => true, 'style' => 'width: 100%;',
                        ]) !!}
                        @if($errors->has('locations') || $errors->has('locations.*'))
                            <span class="text-danger" role="alert">{{ $errors->first('locations') ?: $errors->first('locations.*') }}</span>
                        @endif
                        <button type="submit" class="btn btn-default">@lang('messages.save')</button>
                    </form>
                @endif
            </div>
        @endif
        <div class="col-sm-3">
            @include('contact.contact_basic_info')
        </div>
        <div class="col-sm-3 mt-56">
            @include('contact.contact_more_info')
        </div>
        @if( $contact->type != 'customer')
            <div class="col-sm-3 mt-56">
                @include('contact.contact_tax_info')
            </div>
        @endif
        {{--
        <div class="col-sm-3 mt-56">
            @include('contact.contact_payment_info') 
        </div>
        @if( $contact->type == 'customer' || $contact->type == 'both')
            <div class="col-sm-3 @if($contact->type != 'both') mt-56 @endif">
                <strong>@lang('lang_v1.total_sell_return')</strong>
                <p class="text-muted">
                    <span class="display_currency" data-currency_symbol="true">
                    {{ $contact->total_sell_return }}</span>
                </p>
                <strong>@lang('lang_v1.total_sell_return_due')</strong>
                <p class="text-muted">
                    <span class="display_currency" data-currency_symbol="true">
                    {{ $contact->total_sell_return -  $contact->total_sell_return_paid }}</span>
                </p>
            </div>
        @endif
        --}}

        @if( $contact->type == 'supplier' || $contact->type == 'both')
            <div class="clearfix"></div>
            <div class="col-sm-12">
                @if(($contact->total_purchase - $contact->purchase_paid) > 0)
                    <a href="{{action([\App\Http\Controllers\TransactionPaymentController::class, 'getPayContactDue'], [$contact->id])}}?type=purchase" class="pay_purchase_due tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm pull-right"><i class="fas fa-money-bill-alt" aria-hidden="true"></i> @lang("contact.pay_due_amount")</a>
                @endif
            </div>
        @endif
        <div class="col-sm-12">
            <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm pull-right tw-m-2" data-toggle="modal" data-target="#add_discount_modal">@lang('lang_v1.add_discount')</button>
        </div>
    </div>
</div>