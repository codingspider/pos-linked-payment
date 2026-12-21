{{--
    A ledger balance shown as Receivable (green) or Payable (red).
    $amount: for customers a positive amount is owed to us, for suppliers a positive
    amount is owed by us, for "both" parties it is netted (positive = owed to us).
--}}
@php
    $lb_amount = (float) $amount;
    $lb_receivable = $contact->type == 'supplier' ? $lb_amount < 0 : $lb_amount > 0;
@endphp
@if(abs($lb_amount) < 0.005)
    @format_currency(0)
@else
    <span style="color: {{ $lb_receivable ? '#16a34a' : '#dc2626' }}; font-weight: 600;">@format_currency(abs($lb_amount)) ({{ $lb_receivable ? __('lang_v1.receivable') : __('lang_v1.payable') }})</span>
@endif
