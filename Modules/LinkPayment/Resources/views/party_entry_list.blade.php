{{-- Journal Entry / Party to Party list (Modules/LinkPayment). $kind = journal|transfer --}}
@extends('layouts.app')
@php
    $pe_title = $kind == 'journal' ? __('lang_v1.journal_entry') : __('lang_v1.party_transfer');
    $pe_base = $kind == 'journal' ? 'journal-entry' : 'party-to-party';
@endphp
@section('title', $pe_title)

@section('content')
<section class="content-header no-print">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $pe_title }}</h1>
</section>

<section class="content no-print">
    @component('components.filters', ['title' => __('report.filters')])
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('pe_date_range', __('report.date_range') . ':') !!}
                {!! Form::text('pe_date_range', null, ['placeholder' => __('lang_v1.select_a_date_range'), 'class' => 'form-control', 'readonly']); !!}
            </div>
        </div>
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => $pe_title])
        @slot('tool')
            <div class="box-tools">
                <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm btn-modal"
                        data-href="{{ url('link-payment/' . $pe_base . '/create') }}" data-container=".view_modal">
                    <i class="fa fa-plus"></i> @lang('messages.add')
                </button>
            </div>
        @endslot
        <div class="table-responsive">
            <table class="table table-bordered table-striped" id="party_entry_table" style="width:100%">
                <thead>
                    <tr>
                        <th>@lang('messages.date')</th>
                        <th>@lang('purchase.ref_no')</th>
                        <th>@lang('contact.contact')</th>
                        <th>@lang('lang_v1.pe_side')</th>
                        <th>@lang('sale.amount')</th>
                        <th>@lang('lang_v1.pe_linked')</th>
                        <th>@lang('lang_v1.balance')</th>
                        <th>@lang('sale.payment_status')</th>
                        <th>@lang('lang_v1.link_count')</th>
                        <th>@lang('lang_v1.edit_count')</th>
                        <th>@lang('brand.note')</th>
                        <th>@lang('lang_v1.added_by')</th>
                        <th>@lang('messages.action')</th>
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
        $('#pe_date_range').daterangepicker(dateRangeSettings, function (start, end) {
            $('#pe_date_range').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
            pe_table.ajax.reload();
        });
        $('#pe_date_range').on('cancel.daterangepicker', function () {
            $(this).val('');
            pe_table.ajax.reload();
        });

        var pe_table = $('#party_entry_table').DataTable({
            processing: true,
            serverSide: true,
            aaSorting: [[0, 'desc']],
            ajax: {
                url: '{{ url('link-payment/' . $pe_base) }}',
                data: function (d) {
                    if ($('#pe_date_range').val()) {
                        d.start_date = $('#pe_date_range').data('daterangepicker').startDate.format('YYYY-MM-DD');
                        d.end_date = $('#pe_date_range').data('daterangepicker').endDate.format('YYYY-MM-DD');
                    }
                }
            },
            columns: [
                { data: 'transaction_date', name: 'transactions.transaction_date' },
                { data: 'ref_no', name: 'transactions.ref_no' },
                { data: 'party', name: 'c.name' },
                { data: 'sub_type', name: 'transactions.sub_type' },
                { data: 'final_total', name: 'transactions.final_total' },
                { data: 'linked', name: 'linked', orderable: false, searchable: false },
                { data: 'balance', name: 'balance', orderable: false, searchable: false },
                { data: 'payment_status', name: 'transactions.payment_status' },
                { data: 'link_count', name: 'link_count', orderable: false, searchable: false },
                { data: 'edit_count', name: 'edit_count', orderable: false, searchable: false },
                { data: 'additional_notes', name: 'transactions.additional_notes' },
                { data: 'added_by', name: 'u.first_name' },
                { data: 'action', name: 'action', orderable: false, searchable: false }
            ],
            fnDrawCallback: function () {
                __currency_convert_recursively($('#party_entry_table'));
            }
        });

        // saved from the Add form (modal)
        $(document).on('party_entry_saved', function () { pe_table.ajax.reload(); });

        $(document).on('click', 'button.delete_party_entry', function () {
            var url = $(this).data('href');
            swal({ title: LANG.sure, icon: 'warning', buttons: true, dangerMode: true }).then(function (ok) {
                if (!ok) { return; }
                $.ajax({
                    method: 'DELETE', url: url, dataType: 'json',
                    data: { _token: $('meta[name="csrf-token"]').attr('content') },
                    success: function (r) {
                        if (r.success) { toastr.success(r.msg); pe_table.ajax.reload(); } else { toastr.error(r.msg); }
                    }
                });
            });
        });
    });
</script>
@endsection
