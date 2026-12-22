{{-- Recycle Bin: deleted sales, purchases, returns, expenses, products and contacts (admin only) --}}
@extends('layouts.app')
@section('title', __('lang_v1.recycle_bin'))

@section('content')
<section class="content-header no-print">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('lang_v1.recycle_bin')
        <small class="tw-text-sm md:tw-text-base tw-text-gray-700 tw-font-semibold">@lang('lang_v1.rb_subtitle')</small>
    </h1>
</section>

<section class="content no-print">
    @component('components.filters', ['title' => __('report.filters')])
        <div class="col-md-4">
            <div class="form-group">
                <label for="rb_kind">@lang('lang_v1.type'):</label>
                <select id="rb_kind" class="form-control">
                    <option value="">@lang('lang_v1.all') ({{ array_sum($counts) }})</option>
                    @foreach($kinds as $k)
                        <option value="{{ $k }}">{{ $labels[$k] }} ({{ $counts[$k] ?? 0 }})</option>
                    @endforeach
                </select>
            </div>
        </div>
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => __('lang_v1.recycle_bin')])
        <div class="table-responsive">
            <table class="table table-bordered table-striped" id="recycle_bin_table" style="width:100%">
                <thead>
                    <tr>
                        <th>@lang('lang_v1.rb_deleted_on')</th>
                        <th>@lang('lang_v1.type')</th>
                        <th>@lang('purchase.ref_no')</th>
                        <th>@lang('lang_v1.rb_name_party')</th>
                        <th>@lang('sale.amount')</th>
                        <th>@lang('lang_v1.rb_deleted_by')</th>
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
    var rb_table = $('#recycle_bin_table').DataTable({
        processing: true,
        serverSide: true,
        fixedHeader: false,
        aaSorting: [[0, 'desc']],
        ajax: {
            url: @json(url('recycle-bin')),
            data: function (d) { d.kind = $('#rb_kind').val(); }
        },
        columns: [
            { data: 'created_at', name: 'rb.created_at', searchable: false },
            { data: 'kind', name: 'rb.kind' },
            { data: 'ref_no', name: 'rb.ref_no' },
            { data: 'contact_name', name: 'rb.contact_name' },
            { data: 'amount', name: 'rb.amount', searchable: false },
            { data: 'deleted_by_name', name: 'deleted_by_name' },
            { data: 'action', name: 'action', orderable: false, searchable: false }
        ],
        fnDrawCallback: function () { __currency_convert_recursively($('#recycle_bin_table')); }
    });
    $('#rb_kind').on('change', function () { rb_table.ajax.reload(); });

    function act($btn, method, title, text, danger) {
        swal({ title: title, text: text, icon: 'warning', buttons: true, dangerMode: danger }).then(function (ok) {
            if (!ok) { return; }
            $btn.prop('disabled', true);
            $.ajax({
                method: method, url: $btn.data('href'), dataType: 'json',
                data: { _token: $('meta[name="csrf-token"]').attr('content') },
                success: function (r) {
                    if (r.success) { toastr.success(r.msg); rb_table.ajax.reload(null, false); }
                    else { toastr.error(r.msg); $btn.prop('disabled', false); }
                },
                error: function () { toastr.error(LANG.something_went_wrong); $btn.prop('disabled', false); }
            });
        });
    }
    $(document).on('click', '.rb-restore', function () {
        act($(this), 'POST', @json(__('lang_v1.rb_restore_q')), $(this).data('name') + ' — ' + @json(__('lang_v1.rb_restore_help')), false);
    });
    $(document).on('click', '.rb-purge', function () {
        act($(this), 'DELETE', @json(__('lang_v1.rb_delete_forever_q')), $(this).data('name') + ' — ' + @json(__('lang_v1.rb_delete_forever_help')), true);
    });
});
</script>
@endsection
