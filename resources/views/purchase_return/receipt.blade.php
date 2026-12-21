<br/>
<div class="row invoice-info">
	<div class="col-xs-12">
		<p class="text-right text-muted-imp" style="font-weight: bold; font-size: 18px !important">@lang('lang_v1.purchase_return')</p>
	</div>
</div>

<!-- business information here -->
<div class="row invoice-info color-555">

	<div class="col-md-6 invoice-col width-50">
		<p>
			<strong>{{ $business_details->name }}</strong><br/>
			{{ $location_details->name }}<br/>
			{!! $address !!}
			@if(!empty($location_details->mobile))
				<br/>{{ $location_details->mobile }}
			@endif
		</p>
	</div>

	<div class="col-md-6 invoice-col width-50">
		<p class="text-right font-30">
			{{ $purchase_return->ref_no }}
		</p>

		<p class="text-right">
			<span class="pull-left">@lang('purchase.ref_no'):</span>
			{{ $parent_purchase->ref_no }}
		</p>

		<p class="text-right">
			<span class="pull-left">@lang('messages.date'):</span>
			{{ @format_date($purchase_return->transaction_date) }}
		</p>

		<p class="text-right">
			<span class="pull-left">@lang('purchase.supplier'):</span>
			{{ !empty($purchase_return->contact) ? $purchase_return->contact->name : '' }}
		</p>

		<p class="text-right">
			<span class="pull-left">@lang('purchase.business_location'):</span>
			{{ $location_details->name }}
		</p>
	</div>
</div>

<div class="row color-555">
	<div class="col-xs-12">
		<br/>
		<table class="table table-bordered">
			<thead>
				<tr style="background-color: #357ca5 !important; color: white !important; font-size: 16px !important" class="text-center">
					<td style="background-color: #357ca5 !important; color: white !important; width: 5% !important">#</td>
					<td style="background-color: #357ca5 !important; color: white !important">@lang('product.product_name')</td>
					<td style="background-color: #357ca5 !important; color: white !important; width: 15% !important" class="text-right">@lang('sale.unit_price')</td>
					<td style="background-color: #357ca5 !important; color: white !important; width: 15% !important" class="text-right">@lang('lang_v1.return_quantity')</td>
					<td style="background-color: #357ca5 !important; color: white !important; width: 20% !important" class="text-right">@lang('lang_v1.return_subtotal')</td>
				</tr>
			</thead>
			<tbody>
				@forelse($lines as $line)
					<tr>
						<td class="text-center">{{ $loop->iteration }}</td>
						<td>{{ $line['name'] }}</td>
						<td class="text-right">{{ $line['unit_price'] }}</td>
						<td class="text-right">{{ $line['quantity'] }}</td>
						<td class="text-right">{{ $line['line_total'] }}</td>
					</tr>
				@empty
					<tr>
						<td colspan="5" class="text-center">&nbsp;</td>
					</tr>
				@endforelse
			</tbody>
		</table>
	</div>
</div>

<div class="row invoice-info color-555">
	<div class="col-md-6 invoice-col width-50">
		&nbsp;
	</div>

	<div class="col-md-6 invoice-col width-50">
		<table class="table">
			<tr>
				<th>@lang('purchase.net_total_amount'):</th>
				<td class="text-right">{{ $net_total }}</td>
			</tr>

			@foreach($taxes as $k => $v)
				<tr>
					<th>{{ $k }}</th>
					<td class="text-right">{{ $v }}</td>
				</tr>
			@endforeach

			<tr>
				<th>@lang('lang_v1.return_total'):</th>
				<td class="text-right"><strong>{{ $return_total }}</strong></td>
			</tr>
		</table>
	</div>
</div>
