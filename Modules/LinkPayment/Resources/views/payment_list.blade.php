{{-- List of saved Payment In / Payment Out records (Modules/LinkPayment). $dir = in|out --}}
@extends('layouts.app')
@section('title', __($dir == 'in' ? 'linkpayment::lang.pl_title_in' : 'linkpayment::lang.pl_title_out'))

@section('content')
<section class="content-header no-print">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">
        @lang($dir == 'in' ? 'linkpayment::lang.pl_title_in' : 'linkpayment::lang.pl_title_out')
    </h1>
</section>

<section class="content no-print">
    @component('components.filters', ['title' => __('report.filters')])
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('pl_date_range', __('report.date_range') . ':') !!}
                {!! Form::text('pl_date_range', null, ['placeholder' => __('lang_v1.select_a_date_range'), 'class' => 'form-control', 'readonly']); !!}
            </div>
        </div>
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => __($dir == 'in' ? 'linkpayment::lang.pl_title_in' : 'linkpayment::lang.pl_title_out')])
        @slot('tool')
            <div class="box-tools">
                <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm btn-modal"
                        data-href="{{ $add_url }}" data-container=".view_modal">
                    <i class="fa fa-plus"></i> @lang($dir == 'in' ? 'linkpayment::lang.pl_add_in' : 'linkpayment::lang.pl_add_out')
                </button>
            </div>
        @endslot
        <div class="table-responsive">
            <table class="table table-bordered table-striped" id="payment_party_table" style="width:100%">
                <thead>
                    <tr>
                        <th>@lang('linkpayment::lang.pl_col_date')</th>
                        <th>@lang('linkpayment::lang.pl_col_ref')</th>
                        <th>@lang('linkpayment::lang.pl_col_party')</th>
                        <th>@lang('linkpayment::lang.pl_col_method')</th>
                        <th>@lang('linkpayment::lang.pl_col_amount')</th>
                        <th>@lang('linkpayment::lang.pl_col_allocated')</th>
                        <th>@lang('linkpayment::lang.pl_col_unused')</th>
                        <th>@lang('linkpayment::lang.pl_col_status')</th>
                        <th>@lang('linkpayment::lang.pl_col_linked_to')</th>
                        <th>@lang('lang_v1.link_count')</th>
                        <th>@lang('lang_v1.edit_count')</th>
                        <th>@lang('linkpayment::lang.pl_col_note')</th>
                        <th>@lang('linkpayment::lang.pl_col_added_by')</th>
                        <th>@lang('linkpayment::lang.pl_col_edited_by')</th>
                        <th>@lang('linkpayment::lang.pl_col_action')</th>
                    </tr>
                </thead>
            </table>
        </div>
    @endcomponent
</section>
@stop

@section('javascript')
<script>
    $(document).ready(function () {
        $('#pl_date_range').daterangepicker(dateRangeSettings, function (start, end) {
            $('#pl_date_range').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
            payment_party_table.ajax.reload();
        });
        $('#pl_date_range').on('cancel.daterangepicker', function () {
            $('#pl_date_range').val('');
            payment_party_table.ajax.reload();
        });

        payment_party_table = $('#payment_party_table').DataTable({
            processing: true,
            serverSide: true,
            fixedHeader: false,
            aaSorting: [[0, 'desc']],
            ajax: {
                url: @json($list_url),
                data: function (d) {
                    var dr = $('#pl_date_range').data('daterangepicker');
                    if ($('#pl_date_range').val() && dr) {
                        d.start_date = dr.startDate.format('YYYY-MM-DD');
                        d.end_date = dr.endDate.format('YYYY-MM-DD');
                    }
                }
            },
            columns: [
                { data: 'paid_on', name: 'transaction_payments.paid_on' },
                { data: 'payment_ref_no', name: 'transaction_payments.payment_ref_no' },
                { data: 'contact_name', name: 'contact_name' },
                { data: 'method', name: 'transaction_payments.method' },
                { data: 'amount', name: 'transaction_payments.amount', searchable: false },
                { data: 'allocated', name: 'allocated', searchable: false },
                { data: 'unused', name: 'unused', searchable: false },
                { data: 'status', name: 'status', orderable: false, searchable: false },
                { data: 'linked_refs', name: 'linked_refs', searchable: false },
                { data: 'link_count', name: 'link_count', orderable: false, searchable: false },
                { data: 'edit_count', name: 'edit_count', orderable: false, searchable: false },
                { data: 'note', name: 'transaction_payments.note' },
                { data: 'added_by', name: 'added_by', searchable: false },
                { data: 'edited_by', name: 'edited_by', searchable: false },
                { data: 'action', name: 'action', orderable: false, searchable: false }
            ],
            fnDrawCallback: function () {
                __currency_convert_recursively($('#payment_party_table'));
            }
        });
    });
</script>
@endsection
