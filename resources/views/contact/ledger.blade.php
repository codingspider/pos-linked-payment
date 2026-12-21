<!-- app css -->
@if(!empty($for_pdf))
	<link rel="stylesheet" href="{{ asset('css/app.css?v='.$asset_v) }}">
@endif
<div class="col-md-12 col-sm-12 @if(!empty($for_pdf)) width-100 align-right @endif">
        <p class="text-right align-right"><strong>{{$contact->business->name}}</strong>
        	<br>
        	@if(!empty($location))
        		{!! $location->location_address !!}
        	@else
        		{!! $contact->business->business_address !!}
        	@endif
        </p>
</div>
<div class="col-md-6 col-sm-6 col-xs-6 @if(!empty($for_pdf)) width-50 f-left @endif">
	<p class="blue-heading p-4 width-50">@lang('lang_v1.to'):</p>
	<p><strong>{{$contact->name}}</strong><br> {!! $contact->contact_address !!} @if(!empty($contact->email)) <br>@lang('business.email'): {{$contact->email}} @endif
	<br>@lang('contact.mobile'): {{$contact->mobile}}
	@if(!empty($contact->tax_number)) <br>@lang('contact.tax_no'): {{$contact->tax_number}} @endif
</p>
</div>

<div class="col-md-6 col-sm-6 col-xs-6 text-right align-right @if(!empty($for_pdf)) width-50 f-left @endif">
		<h3 class="mb-0 blue-heading p-4">@lang('lang_v1.account_summary')</h3>
	<div style="border: 1px solid #000; padding: 10px;">
		<i id="show_info_btn" class="fa fa-info-circle text-info" style="margin-right: 10px; margin-top:4px;"></i>
		<b>{{$ledger_details['start_date']}} @lang('lang_v1.to') {{$ledger_details['end_date']}}</b>
		<table class="table table-condensed text-left align-left no-border @if(!empty($for_pdf)) table-pdf @endif">
        
        {{-- All summary_hidden class is commented --}}
        {{-- <tr class="summary_hidden">
				<td>@lang('lang_v1.opening_balance')</td>
				<td class="align-right">@format_currency($ledger_details['beginning_balance'])</td>
			</tr> --}}
		@if(!empty($ledger_details['period_opening_balance']))
			<tr>
				<td>@lang('lang_v1.opening_balance')</td>
				<td class="align-right">@format_currency(abs($ledger_details['period_opening_balance']))</td>
			</tr>
		@endif
		@if( $contact->type == 'supplier' || $contact->type == 'both')
			<tr>
				<td>@lang('report.total_purchase')</td>
				<td class="align-right">@format_currency($ledger_details['total_purchase'])</td>
			</tr>
		@endif
		@if( $contact->type == 'customer' || $contact->type == 'both')
			<tr>
				<td>@lang('lang_v1.total_invoice')</td>
				<td class="align-right">@format_currency($ledger_details['total_invoice'])</td>
			</tr>
		@endif
		<tr>
			<td>@lang('sale.total_paid')</td>
			<td class="align-right">@format_currency($ledger_details['total_paid'])</td>
		</tr>
		{{-- <tr class="summary_hidden">
			<td>@lang('lang_v1.advance_balance')</td>
			<td class="align-right">@format_currency($contact->balance - $ledger_details['total_reverse_payment'])</td>
		</tr> --}}
		@if($ledger_details['ledger_discount'] > 0)
			<tr>
				<td>@lang('lang_v1.ledger_discount')</td>
				<td class="align-right">@format_currency($ledger_details['ledger_discount'])</td>
			</tr>
		@endif
		{{-- <tr class="summary_hidden">
			<td><strong>@lang('lang_v1.balance_due')</strong></td>
			<td class="align-right">@format_currency($ledger_details['balance_due'] - $ledger_details['ledger_discount'])</td>
		</tr> --}}
		</table>
	</div>

	<div style="border: 1px solid #000; padding: 10px;">
		<b> @lang('lang_v1.overall_summary') </b>
		<table class="table table-condensed text-left align-left no-border @if(!empty($for_pdf)) table-pdf @endif">

			@if(!empty($ledger_details['all_opening_balance_receivable']))
				<tr>
					<td>@lang('lang_v1.opening_balance') (@lang('lang_v1.receivable'))</td>
					<td class="align-right">@format_currency($ledger_details['all_opening_balance_receivable'])</td>
				</tr>
			@endif
			@if(!empty($ledger_details['all_opening_balance_payable']))
				<tr>
					<td>@lang('lang_v1.opening_balance') (@lang('lang_v1.payable'))</td>
					<td class="align-right">@format_currency($ledger_details['all_opening_balance_payable'])</td>
				</tr>
			@endif

			@if( $contact->type == 'supplier' || $contact->type == 'both')
				<tr>
					<td>@lang('report.total_purchase')</td>
					<td class="align-right">@format_currency($ledger_details['all_total_purchase'])</td>
				</tr>
			@endif

			@if( $contact->type == 'customer' || $contact->type == 'both')
				<tr>
					<td>@lang('lang_v1.total_invoice')</td>
					<td class="align-right">@format_currency($ledger_details['all_total_invoice'])</td>
				</tr>
			@endif

            @if( $contact->type == 'customer' || $contact->type == 'both')
                <tr>
                    <td>@lang('sale.total_paid')</td>
                    <td class="align-right">@format_currency($ledger_details['all_invoice_paid'])</td>
                </tr>
            @endif

            @if( $contact->type == 'supplier' || $contact->type == 'both')
                <tr>
                    <td>@lang('sale.total_paid')</td>
                    <td class="align-right">@format_currency($ledger_details['all_purchase_paid'])</td>
                </tr>
            @endif

			<tr >
				<td><strong>@lang('lang_v1.balance_due')</strong></td>
				<td class="align-right">@include('contact.partials.ledger_balance', ['amount' => $ledger_details['all_balance_due']])</td>
			</tr>
		</table>
	</div>
</div>


<div class="col-md-12 col-sm-12 @if(!empty($for_pdf)) width-100 @endif">
	<p class="text-center" style="text-align: center;"><strong>@lang('lang_v1.ledger_table_heading', ['start_date' => $ledger_details['start_date'], 'end_date' => $ledger_details['end_date']])</strong></p>
	<p class="text-center no-print" style="text-align: center; margin-bottom: 8px;">
		<span style="display:inline-block; width:12px; height:12px; background-color:#dcfce7; border:1px solid #16a34a; vertical-align:middle;"></span> @lang('lang_v1.receivable') (@lang('account.debit'))
		&nbsp;&nbsp;
		<span style="display:inline-block; width:12px; height:12px; background-color:#fee2e2; border:1px solid #dc2626; vertical-align:middle;"></span> @lang('lang_v1.payable') (@lang('account.credit'))
	</p>
	<div class="table-responsive">
	<table class="table table-striped @if(!empty($for_pdf)) table-pdf td-border @endif" id="ledger_table">
		<thead>
			<tr class="row-border blue-heading">
				<th width="18%" class="text-center">@lang('lang_v1.date')</th>
				<th width="9%" class="text-center">@lang('purchase.ref_no')</th>
				<th width="8%" class="text-center">@lang('lang_v1.type')</th>
				<th width="10%" class="text-center">@lang('sale.location')</th>
				<th width="5%" class="text-center">@lang('sale.payment_status')</th>
				{{--<th width="10%" class="text-center">@lang('sale.total')</th>--}}
				<th width="10%" class="text-center">@lang('account.debit')</th>
				<th width="10%" class="text-center">@lang('account.credit')</th>
				{{-- <th width="10%" class="text-center summary_hidden">@lang('lang_v1.balance')</th> --}}
				<th width="5%" class="text-center">@lang('lang_v1.payment_method')</th>
				<th width="15%" class="text-center">@lang('report.others')</th>
			</tr>
		</thead>
		<tbody>
			@php
				// Link Payment module: which payment rows are linked, and how to edit the link (one query for the table)
				$lp_meta = [];
				if (class_exists(\Modules\LinkPayment\Utils\LinkPaymentUtil::class) && \Modules\LinkPayment\Utils\LinkPaymentUtil::isInstalled()) {
					try {
						$lp_meta = (new \Modules\LinkPayment\Utils\LinkPaymentUtil())->ledgerPaymentLinks(collect($ledger_details['ledger'])->pluck('payment_id')->filter()->all(), $contact);
					} catch (\Throwable $e) {
						$lp_meta = [];
					}
				}
			@endphp
			@foreach($ledger_details['ledger'] as $data)

                {{-- Hide the "balance brought forward" row only when there is nothing to carry forward --}}
                @if(!empty($data['is_brought_forward']) && empty($data['debit']) && empty($data['credit']))
                    @continue
                @endif

				@php
					// Debit = the party owes us (receivable, green); Credit = we owe the party (payable, red)
					$lrow_bg = (isset($data['debit']) && $data['debit'] != '') ? '#dcfce7' : ((isset($data['credit']) && $data['credit'] != '') ? '#fee2e2' : '');
				@endphp
				@php
					// rows that can open their related transactions (Link Payment module)
					$lp_pid = $data['payment_id'] ?? null;
					$lp_tid = (! empty($data['transaction_id']) && in_array($data['transaction_type'] ?? '', ['sell', 'purchase', 'sell_return', 'purchase_return', 'opening_balance'])) ? $data['transaction_id'] : null;
					$lp_click = empty($for_pdf) && ($lp_pid || $lp_tid) && class_exists(\Modules\LinkPayment\Utils\LinkPaymentUtil::class) && \Modules\LinkPayment\Utils\LinkPaymentUtil::isInstalled();
				@endphp
				<tr @if(!empty($for_pdf) && $loop->iteration % 2 == 0) class="odd" @endif @if($lrow_bg || $lp_click) style="@if($lrow_bg)background-color: {{ $lrow_bg }};@endif @if($lp_click)cursor:pointer;@endif" @endif @if($lp_click) class="lp-ledger-row" @if($lp_pid) data-lp-payment="{{ $lp_pid }}" @else data-lp-transaction="{{ $lp_tid }}" @endif title="{{ __('linkpayment::lang.lr_click_hint') }}" @endif>
					<td class="row-border">{{@format_datetime($data['date'])}}</td>
					<td>{{$data['ref_no']}}</td>
					@php
						// a payment row says which way the money went: credit = received (Payment In), debit = paid (Payment Out)
						$lp_type = $data['type'];
						$lp_row = ! empty($data['payment_id']) ? ($lp_meta[$data['payment_id']] ?? null) : null;
						if (! empty($data['payment_id']) && class_exists(\Modules\LinkPayment\Utils\LinkPaymentUtil::class) && \Modules\LinkPayment\Utils\LinkPaymentUtil::isInstalled()) {
							$lp_has_credit = isset($data['credit']) && $data['credit'] != '';
							$lp_has_debit = isset($data['debit']) && $data['debit'] != '';
							if ($lp_has_credit && ! $lp_has_debit) {
								$lp_type = __('linkpayment::lang.ledger_payment_in');
							} elseif ($lp_has_debit && ! $lp_has_credit) {
								$lp_type = __('linkpayment::lang.ledger_payment_out');
							}
						}
					@endphp
					<td>{{$lp_type}}@if(!empty($lp_row['linked']))<br><span class="label label-success" style="font-weight:normal;"><i class="fa fa-link"></i> {{ __('linkpayment::lang.ledger_linked') }}</span>@endif</td>
					<td>{{$data['location']}}</td>
					<td>{{$data['payment_status']}}</td>
					{{--<td class="ws-nowrap align-right">@if($data['total'] !== '') @format_currency($data['total']) @endif</td>--}}
					<td class="ws-nowrap align-right">@if($data['debit'] != '') @format_currency($data['debit']) @endif</td>
					<td class="ws-nowrap align-right">@if($data['credit'] != '') @format_currency($data['credit']) @endif</td>
					{{--<td class="ws-nowrap align-right summary_hidden">{{$data['balance']}}</td>--}}
					<td>{{$data['payment_method']}}</td>
					<td>
						{!! $data['others'] !!}

						@if(empty($for_pdf) && !empty($lp_row['edit']))
							<br>
							<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary lp-edit-link" data-kind="{{ $lp_row['edit']['kind'] }}" data-href="{{ $lp_row['edit']['url'] }}" title="{{ __('linkpayment::lang.ledger_edit_link_tip') }}"><i class="fa fa-link"></i> {{ __('linkpayment::lang.ledger_edit_link') }}</button>
						@endif

						@if(!empty($is_admin) && !empty($data['transaction_id']) && $data['transaction_type'] == 'ledger_discount')
							<br>
							<button type="button" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error delete_ledger_discount" data-href="{{action([\App\Http\Controllers\LedgerDiscountController::class, 'destroy'], ['ledger_discount' => $data['transaction_id']])}}"><i class="fas fa-trash"></i></button>
							<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary btn-modal" data-href="{{action([\App\Http\Controllers\LedgerDiscountController::class, 'edit'], ['ledger_discount' => $data['transaction_id']])}}" data-container="#edit_ledger_discount_modal"><i class="fas fa-edit"></i></button>
						@endif
					</td>
				</tr>
			@endforeach
		</tbody>
	</table>
	</div>
</div>

<script>
	$(document).ready(function() {

		// click a row: show its related transactions (Link Payment module)
		$(document).off('click.lpledger').on('click.lpledger', 'tr.lp-ledger-row', function (e) {
			if ($(e.target).closest('a, button, input, select, textarea, .btn').length) { return; }
			var $tr = $(this), q = $tr.data('lp-payment') ? { payment_id: $tr.data('lp-payment') } : { transaction_id: $tr.data('lp-transaction') };
			$.get('{{ url('link-payment/ledger-row') }}', q, function (html) {
				$('div.view_modal').html(html).modal('show');
			}).fail(function () { toastr.error(LANG.something_went_wrong); });
		});

		// "Edit link" on a payment row: a Payment In / Out opens its edit window on the link view,
		// a link left on a sale / purchase opens that page (new tab) with the Link Payment dialog open
		$(document).off('click.lpeditlink').on('click.lpeditlink', 'button.lp-edit-link', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var href = $(this).data('href');
			if ($(this).data('kind') === 'bill') {
				window.open(href, '_blank');
				return;
			}
			$.get(href, function (html) {
				$('div.view_modal').html(html).modal('show');
			}).fail(function () { toastr.error(LANG.something_went_wrong); });
		});

		// Toggle visibility on button click
		$('.summary_hidden').hide();

		$('#show_info_btn').click(function() {
			$('.summary_hidden').toggle('slow');
		});
	});
	</script>