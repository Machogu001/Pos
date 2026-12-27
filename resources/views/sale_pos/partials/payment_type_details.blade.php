<div class="payment_details_div @if( $payment_line['method'] !== 'card' ) {{ 'hide' }} @endif" data-type="card" >
	<div class="col-md-4">
		<div class="form-group">
			{!! Form::label("card_number_$row_index", __('lang_v1.card_no')) !!}
			{!! Form::text("payment[$row_index][card_number]", $payment_line['card_number'], ['class' => 'form-control', 'placeholder' => __('lang_v1.card_no'), 'id' => "card_number_$row_index"]); !!}
		</div>
	</div>
	<div class="col-md-4">
		<div class="form-group">
			{!! Form::label("card_holder_name_$row_index", __('lang_v1.card_holder_name')) !!}
			{!! Form::text("payment[$row_index][card_holder_name]", $payment_line['card_holder_name'], ['class' => 'form-control', 'placeholder' => __('lang_v1.card_holder_name'), 'id' => "card_holder_name_$row_index"]); !!}
		</div>
	</div>
	<div class="col-md-4">
		<div class="form-group">
			{!! Form::label("card_transaction_number_$row_index",__('lang_v1.card_transaction_no')) !!}
			{!! Form::text("payment[$row_index][card_transaction_number]", $payment_line['card_transaction_number'], ['class' => 'form-control', 'placeholder' => __('lang_v1.card_transaction_no'), 'id' => "card_transaction_number_$row_index"]); !!}
		</div>
	</div>
	<div class="clearfix"></div>
	<div class="col-md-3">
		<div class="form-group">
			{!! Form::label("card_type_$row_index", __('lang_v1.card_type')) !!}
			{!! Form::select("payment[$row_index][card_type]", ['credit' => 'Credit Card', 'debit' => 'Debit Card','visa' => 'Visa', 'master' => 'MasterCard'], $payment_line['card_type'],['class' => 'form-control', 'id' => "card_type_$row_index" ]); !!}
		</div>
	</div>
	<div class="col-md-3">
		<div class="form-group">
			{!! Form::label("card_month_$row_index", __('lang_v1.month')) !!}
			{!! Form::text("payment[$row_index][card_month]", $payment_line['card_month'], ['class' => 'form-control', 'placeholder' => __('lang_v1.month'),
			'id' => "card_month_$row_index" ]); !!}
		</div>
	</div>
	<div class="col-md-3">
		<div class="form-group">
			{!! Form::label("card_year_$row_index", __('lang_v1.year')) !!}
			{!! Form::text("payment[$row_index][card_year]", $payment_line['card_year'], ['class' => 'form-control', 'placeholder' => __('lang_v1.year'), 'id' => "card_year_$row_index" ]); !!}
		</div>
	</div>
	<div class="col-md-3">
		<div class="form-group">
			{!! Form::label("card_security_$row_index",__('lang_v1.security_code')) !!}
			{!! Form::text("payment[$row_index][card_security]", $payment_line['card_security'], ['class' => 'form-control', 'placeholder' => __('lang_v1.security_code'), 'id' => "card_security_$row_index"]); !!}
		</div>
	</div>
	<div class="clearfix"></div>
</div>
<div class="payment_details_div @if( $payment_line['method'] !== 'cheque' ) {{ 'hide' }} @endif" data-type="cheque" >
	<div class="col-md-12">
		<div class="form-group">
			{!! Form::label("cheque_number_$row_index",__('lang_v1.cheque_no')) !!}
			{!! Form::text("payment[$row_index][cheque_number]", $payment_line['cheque_number'], ['class' => 'form-control', 'placeholder' => __('lang_v1.cheque_no'), 'id' => "cheque_number_$row_index"]); !!}
		</div>
	</div>
</div>
<div class="payment_details_div @if( $payment_line['method'] !== 'bank_transfer' ) {{ 'hide' }} @endif" data-type="bank_transfer" >
	<div class="col-md-12">
		<div class="form-group">
			{!! Form::label("bank_account_number_$row_index",__('lang_v1.bank_account_number')) !!}
			{!! Form::text( "payment[$row_index][bank_account_number]", $payment_line['bank_account_number'], ['class' => 'form-control', 'placeholder' => __('lang_v1.bank_account_number'), 'id' => "bank_account_number_$row_index"]); !!}
		</div>
	</div>
</div>

@for ($i = 1; $i < 8; $i++)
<div class="payment_details_div @if( $payment_line['method'] !== 'custom_pay_' . $i ) {{ 'hide' }} @endif" data-type="custom_pay_{{$i}}" >
	<div class="col-md-12">
		<div class="form-group">
			{!! Form::label("transaction_no_{$i}_{$row_index}", __('lang_v1.transaction_no')) !!}
			{!! Form::text("payment[$row_index][transaction_no_{$i}]", $payment_line['transaction_no'], ['class' => 'form-control', 'placeholder' => __('lang_v1.transaction_no'), 'id' => "transaction_no_{$i}_{$row_index}"]); !!}
		</div>
	</div>
</div>
@endfor

<!-- M-Pesa payment details -->
<div class="payment_details_div @if( $payment_line['method'] !== 'mpesa' ) {{ 'hide' }} @endif" data-type="mpesa">
	<div class="col-md-12">
		<div class="form-group">
			{!! Form::label("mpesa_phone_{$row_index}", __('payment.mpesa_phone') . ':*') !!}
			<div class="input-group">
				<span class="input-group-addon"><i class="fas fa-mobile-alt"></i></span>
				{!! Form::text("payment[$row_index][mpesa_phone]", $payment_line['mpesa_phone'] ?? '', ['class' => 'form-control mpesa-phone', 'placeholder' => __('payment.mpesa_phone'), 'id' => "mpesa_phone_$row_index"]) !!}
			</div>
		</div>
	</div>
	{!! Form::hidden("payment[$row_index][checkout_request_id]", $payment_line['checkout_request_id'] ?? '', ['class' => 'checkout_request_id']) !!}
	{!! Form::hidden("payment[$row_index][mpesa_receipt_number]", $payment_line['mpesa_receipt_number'] ?? '', ['class' => 'mpesa_receipt_number']) !!}
	{!! Form::hidden("payment[$row_index][mpesa_status]", $payment_line['mpesa_status'] ?? '', ['class' => 'mpesa_status']) !!}
	{!! Form::hidden("payment[$row_index][mpesa_payment_id]", '', ['class' => 'mpesa_payment_id']) !!}
	<div class="col-md-12">
		<div class="form-group">
			<button type="button" class="btn btn-primary send-mpesa-stk">
				<img src="{{ asset('img/mpesa-logo.svg') }}" alt="@lang('payment.mpesa')" style="height: 14px; width: auto; margin-right: 6px;" loading="lazy">
				@lang('payment.send_stk')
			</button>
					<button type="button" class="btn btn-default check-mpesa-status">@lang('payment.check_status')</button>
					<button type="button" class="btn btn-default find-mpesa-receipt">@lang('payment.c2b_find_receipt')</button>
					<div class="mpesa-receipt-picker hide" data-url="{{ route('pos.mpesa.receipts') }}">
						<div class="input-group" style="margin-top:10px;">
							<input type="text" maxlength="20" class="form-control mpesa-receipt-search" placeholder="@lang('payment.c2b_search_placeholder')" aria-label="@lang('payment.c2b_search_placeholder')" autocomplete="off">
							<span class="input-group-btn"><button type="button" class="btn btn-default search-mpesa-receipts">@lang('lang_v1.search')</button></span>
						</div>
						<div class="mpesa-receipt-results" role="status" aria-live="polite"></div>
					</div>
					<button type="button" class="btn btn-info btn-sm mpesa-view-log ml-2">@lang('payment.view_log')</button>
					<span class="mpesa-status-badge text-muted ml-2"></span>
					<div class="mpesa-payer-details" role="status" aria-live="polite"></div>
					<button type="button" class="btn btn-link clear-mpesa-receipt hide">@lang('payment.c2b_clear_receipt')</button>
		</div>
	</div>
	<div class="clearfix"></div>
</div>