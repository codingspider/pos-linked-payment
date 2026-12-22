{{-- Expense rows: category / sub category, description, quantity × rate. $expense_categories, $el_rows (edit), $el_subs (edit) --}}
@php
    $el_rows = $el_rows ?? [];
    $el_subs = $el_subs ?? [];
    if (empty($el_rows)) {
        $el_rows = [['expense_category_id' => null, 'expense_sub_category_id' => null, 'description' => null, 'quantity' => 1, 'unit_price' => null, 'line_total' => 0]];
    }
@endphp
<style>
    #expense_lines_table td { vertical-align: middle; }
    #expense_lines_table .el-amount { font-size: 15px; font-weight: 700; }
    #expense_lines_table tfoot th { font-size: 15px; }
</style>
@component('components.widget', ['class' => 'box-solid', 'title' => __('lang_v1.el_title')])
    <div class="table-responsive">
        <table class="table table-condensed table-bordered table-th-green text-center table-striped" id="expense_lines_table">
            <thead>
                <tr>
                    <th style="width:40px">#</th>
                    <th style="min-width:180px">@lang('expense.expense_category'):*</th>
                    <th style="min-width:160px">@lang('product.sub_category')</th>
                    <th style="min-width:200px">@lang('lang_v1.description')</th>
                    <th style="width:110px">@lang('lang_v1.quantity')</th>
                    <th style="width:140px">@lang('lang_v1.el_rate')</th>
                    <th style="width:150px">@lang('lang_v1.amount_total')</th>
                    <th style="width:40px"><i class="fa fa-trash"></i></th>
                </tr>
            </thead>
            <tbody>
                @foreach($el_rows as $i => $r)
                    <tr class="el-row">
                        <td class="el-sn">{{ $i + 1 }}</td>
                        <td>
                            <select class="form-control input-sm el-cat" name="expense_lines[{{ $i }}][expense_category_id]">
                                <option value="">@lang('messages.please_select')</option>
                                @foreach($expense_categories as $cid => $cname)
                                    <option value="{{ $cid }}" @if($r['expense_category_id'] == $cid) selected @endif>{{ $cname }}</option>
                                @endforeach
                            </select>
                        </td>
                        <td>
                            <select class="form-control input-sm el-sub" name="expense_lines[{{ $i }}][expense_sub_category_id]">
                                <option value="">@lang('lang_v1.none')</option>
                                @foreach(($el_subs[$r['expense_category_id']] ?? []) as $sid => $sname)
                                    <option value="{{ $sid }}" @if($r['expense_sub_category_id'] == $sid) selected @endif>{{ $sname }}</option>
                                @endforeach
                            </select>
                        </td>
                        <td><input type="text" class="form-control input-sm el-desc" name="expense_lines[{{ $i }}][description]" value="{{ $r['description'] }}" autocomplete="off"></td>
                        <td><input type="text" class="form-control input-sm input_number el-qty" name="expense_lines[{{ $i }}][quantity]" value="{{ @num_format($r['quantity']) }}" autocomplete="off"></td>
                        <td><input type="text" class="form-control input-sm input_number el-rate" name="expense_lines[{{ $i }}][unit_price]" value="{{ is_null($r['unit_price']) ? '' : @num_format($r['unit_price']) }}" autocomplete="off"></td>
                        <td class="text-right"><span class="el-amount">{{ @num_format($r['line_total']) }}</span></td>
                        <td><i class="fa fa-times text-danger el-remove" style="cursor:pointer;font-size:16px" title="@lang('messages.delete')"></i></td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2" class="text-left">
                        <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm" id="el_add_row"><i class="fa fa-plus"></i> @lang('lang_v1.el_add_row')</button>
                    </td>
                    <th colspan="4" class="text-right">@lang('lang_v1.el_total_items'): <span id="el_count">0</span> &nbsp; | &nbsp; @lang('sale.total_amount'):</th>
                    <th class="text-right"><span id="el_total">0.00</span></th>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
@endcomponent
<input type="hidden" name="expense_category_id" id="expense_category_id" value="{{ $el_rows[0]['expense_category_id'] ?? '' }}">
<input type="hidden" name="expense_sub_category_id" id="expense_sub_category_id" value="{{ $el_rows[0]['expense_sub_category_id'] ?? '' }}">

<script>
(function () {
    function ready(fn) { if (window.jQuery) { jQuery(fn); } else { document.addEventListener('DOMContentLoaded', fn); } }
    ready(function () {
        var $ = window.jQuery, $tb = $('#expense_lines_table tbody');
        var NONE = @json(__('lang_v1.none'));
        var rowHtml = $tb.find('tr.el-row').first().prop('outerHTML');
        function rd($el) { return typeof __read_number === 'function' ? (__read_number($el) || 0) : (parseFloat($el.val()) || 0); }
        function fmt(v) { return typeof __number_f === 'function' ? __number_f(v) : v.toFixed(2); }

        function renumber() {
            $tb.find('tr.el-row').each(function (i) {
                $(this).find('.el-sn').text(i + 1);
                $(this).find('[name^="expense_lines["]').each(function () {
                    this.name = this.name.replace(/^expense_lines\[\d+\]/, 'expense_lines[' + i + ']');
                });
            });
        }
        function recalc() {
            var total = 0, n = 0;
            $tb.find('tr.el-row').each(function () {
                var $r = $(this), amt = rd($r.find('.el-qty')) * rd($r.find('.el-rate'));
                $r.find('.el-amount').text(fmt(amt));
                total += amt;
                if (amt > 0 || $r.find('.el-cat').val()) { n++; }
            });
            $('#el_total').text(fmt(total));
            $('#el_count').text(n);
            // the expense's Total amount follows the rows (the payment box and Link Payment read it)
            var $ft = $('input#final_total');
            if (typeof __write_number === 'function') { __write_number($ft, total); } else { $ft.val(total.toFixed(2)); }
            $ft.trigger('change');
            // the first row's category is kept as the expense's own category
            var $f = $tb.find('tr.el-row').first();
            $('#expense_category_id').val($f.find('.el-cat').val() || '');
            $('#expense_sub_category_id').val($f.find('.el-sub').val() || '');
        }
        function loadSubs($row, keep) {
            var cat = $row.find('.el-cat').val(), $sub = $row.find('.el-sub');
            if (!cat) { $sub.html('<option value="">' + NONE + '</option>'); return; }
            $.ajax({ method: 'POST', url: '/get-expense-sub-categories', dataType: 'html', data: { cat_id: cat },
                success: function (html) { $sub.html(html || '<option value="">' + NONE + '</option>'); if (keep) { $sub.val(keep); } recalc(); } });
        }

        $('#el_add_row').on('click', function () {
            var $r = $(rowHtml);
            $r.find('select.el-cat').val('');
            $r.find('select.el-sub').html('<option value="">' + NONE + '</option>');
            $r.find('.el-desc, .el-rate').val('');
            $r.find('.el-qty').val(fmt(1));
            $r.find('.el-amount').text(fmt(0));
            $tb.append($r);
            renumber();
            recalc();
            $r.find('.el-cat').focus();
        });
        $tb.on('click', '.el-remove', function () {
            if ($tb.find('tr.el-row').length <= 1) {
                var $r = $(this).closest('tr');
                $r.find('select.el-cat').val(''); $r.find('select.el-sub').html('<option value="">' + NONE + '</option>');
                $r.find('.el-desc, .el-rate').val(''); $r.find('.el-qty').val(fmt(1));
            } else {
                $(this).closest('tr').remove();
            }
            renumber();
            recalc();
        });
        $tb.on('change', '.el-cat', function () { loadSubs($(this).closest('tr')); recalc(); });
        $tb.on('change', '.el-sub', recalc);
        $tb.on('input change keyup', '.el-qty, .el-rate', recalc);
        // Enter on the last rate adds a new row
        $tb.on('keydown', '.el-rate', function (e) {
            if (e.which === 13) { e.preventDefault(); if ($(this).closest('tr').is(':last-child')) { $('#el_add_row').click(); } }
        });
        // the total is worked out from the rows
        $('input#final_total').prop('readonly', true).attr('title', @json(__('lang_v1.el_total_from_rows')));
        recalc();
    });
})();
</script>
