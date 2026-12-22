{{-- Recycle Bin item details (loaded into .view_modal) --}}
@php
    $t = $data['transactions'][0] ?? null;
    $num = function ($v) use ($util) { return $util->num_f((float) $v, true); };
@endphp
<div class="modal-dialog modal-lg" role="document">
  <div class="modal-content">
    <div class="modal-header">
      <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      <h4 class="modal-title">@lang('lang_v1.recycle_bin') - {{ $item->ref_no }} {{ $item->contact_name ? '(' . $item->contact_name . ')' : '' }}</h4>
    </div>
    <div class="modal-body">
      <p class="text-muted">@lang('lang_v1.rb_deleted_on'): {{ $util->format_date($item->created_at, true) }}</p>

      @if($t)
        <table class="table table-condensed table-bordered">
          <tr><th>@lang('messages.date')</th><td>{{ $util->format_date($t['transaction_date'], true) }}</td>
              <th>@lang('sale.status')</th><td>{{ $t['status'] }}</td></tr>
          <tr><th>@lang('sale.total_amount')</th><td>{{ $num($t['final_total']) }}</td>
              <th>@lang('brand.note')</th><td>{{ $t['additional_notes'] ?? '' }}</td></tr>
        </table>

        @php $lines = array_merge($data['transaction_sell_lines'] ?? [], $data['purchase_lines'] ?? []); @endphp
        @if(count($lines))
          <h5><b>@lang('lang_v1.products')</b></h5>
          <table class="table table-condensed table-bordered">
            <thead><tr><th>@lang('sale.product')</th><th>@lang('sale.qty')</th><th>@lang('sale.unit_price')</th></tr></thead>
            <tbody>
              @foreach($lines as $l)
                <tr>
                  <td>{{ $products[$l['product_id']] ?? ('#' . $l['product_id']) }}</td>
                  <td>{{ $util->num_f((float) (($l['quantity'] ?? 0) ?: ($l['quantity_returned'] ?? 0))) }}</td>
                  <td>{{ $num($l['unit_price_inc_tax'] ?? ($l['purchase_price_inc_tax'] ?? 0)) }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        @endif

        <h5><b>@lang('lang_v1.payments')</b></h5>
        <table class="table table-condensed table-bordered">
          <thead><tr><th>@lang('messages.date')</th><th>@lang('purchase.ref_no')</th><th>@lang('purchase.payment_method')</th><th>@lang('sale.amount')</th></tr></thead>
          <tbody>
            @forelse($data['transaction_payments'] ?? [] as $p)
              <tr><td>{{ $util->format_date($p['paid_on'], true) }}</td><td>{{ $p['payment_ref_no'] }}</td><td>{{ $p['method'] }}</td><td>{{ $num($p['amount']) }}</td></tr>
            @empty
              <tr><td colspan="4" class="text-center text-muted">-</td></tr>
            @endforelse
          </tbody>
        </table>
        @if(!empty($data['linked_payments_left_out']))
          <p class="text-warning"><i class="fa fa-info-circle"></i> @lang('lang_v1.rb_links_note', ['count' => $data['linked_payments_left_out']])</p>
        @endif
      @elseif($item->kind == 'product')
        @php $p = $data['products'][0] ?? []; @endphp
        <table class="table table-condensed table-bordered">
          <tr><th>@lang('sale.product')</th><td>{{ $p['name'] ?? '' }}</td><th>SKU</th><td>{{ $p['sku'] ?? '' }}</td></tr>
          <tr><th>@lang('product.variations')</th><td colspan="3">{{ count($data['variations'] ?? []) }}</td></tr>
        </table>
      @elseif($item->kind == 'contact')
        @php $c = $data['contacts'][0] ?? []; @endphp
        <table class="table table-condensed table-bordered">
          <tr><th>@lang('contact.contact')</th><td>{{ $c['name'] ?? '' }}</td><th>@lang('contact.mobile')</th><td>{{ $c['mobile'] ?? '' }}</td></tr>
          <tr><th>@lang('business.business_name')</th><td>{{ $c['supplier_business_name'] ?? '' }}</td><th>ID</th><td>{{ $c['contact_id'] ?? '' }}</td></tr>
        </table>
      @endif
    </div>
    <div class="modal-footer">
      <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">@lang('messages.close')</button>
    </div>
  </div>
</div>
