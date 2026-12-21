{{-- Payment In / Payment Out (Modules/LinkPayment). Loaded into .view_modal from the Sell / Purchases sidebar menu. $dir = in|out --}}
<style>
    #payment_in_form .pi-grid-wrap{max-height:45vh;overflow:auto;border:1px solid #e5e7eb}
    #payment_in_form table{margin:0}
    #payment_in_form thead th{position:sticky;top:0;background:#16a34a;color:#fff;z-index:1;white-space:nowrap}
    #payment_in_form td.num,#payment_in_form th.num{text-align:right;white-space:nowrap}
    #payment_in_form .pi-amount{width:130px;text-align:right;margin-left:auto}
    #payment_in_form tr.pi-on{background:#f0fdf4}
    #payment_in_form .pi-k{font-size:12px;color:#6b7280;display:block}
    #payment_in_form .pi-v{font-size:15px;font-weight:600}
    #payment_in_form tr.pi-hide{display:none}
    #payment_in_form .pi-tools{margin-bottom:8px}
    #payment_in_form .pi-auto{margin:4px 0 0}
    #payment_in_form .pi-auto label{font-weight:normal;cursor:pointer}
    #payment_in_form .pi-sub{font-size:12px;color:#6b7280;font-weight:normal;margin-left:8px}
    #payment_in_form #pi_link_view{display:none}
    #payment_in_form.pi-link-mode #pi_main_body{display:none}
    #payment_in_form.pi-link-mode #pi_link_view{display:block}
    #payment_in_form .pi-foot.pi-foot-link{display:none}
    #payment_in_form.pi-link-mode .pi-foot.pi-foot-main{display:none}
    #payment_in_form.pi-link-mode .pi-foot.pi-foot-link{display:flex}
    #payment_in_form .pi-lhead{margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid #e5e7eb}
    #payment_in_form .pi-lhead .pi-lamt{color:#0891b2;font-size:12px;display:block}
    #payment_in_form .pi-dim{opacity:.5}
    #payment_in_form .pi-neg{color:#dc2626}
    #payment_in_form #pi_history_view{display:none}
    #payment_in_form.pi-history-mode #pi_main_body{display:none}
    #payment_in_form.pi-history-mode #pi_history_view{display:block}
    #payment_in_form.pi-history-mode #pi_submit,#payment_in_form.pi-history-mode #pi_history_btn,#payment_in_form.pi-history-mode .pi-total-wrap{display:none}
    #payment_in_form.pi-history-mode .pi-foot{justify-content:flex-end}
    #payment_in_form .pi-hist-bar{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:10px}
    #payment_in_form .pi-h{margin:12px 0 6px;font-weight:600}
    #payment_in_form table.pi-hist td{vertical-align:top}
    #payment_in_form table.pi-hist tfoot th{background:#f3f4f6;color:#111}
    #payment_in_form .pi-foot{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;width:100%}
</style>
<div class="modal-dialog modal-lg" role="document" style="width:min(1000px,96vw)">
  <div class="modal-content">
    @php
      $edit = ! empty($edit);
    @endphp
    {!! Form::open(['url' => $urls['store'], 'method' => $edit ? 'put' : 'post', 'id' => 'payment_in_form']) !!}
    <div class="modal-header">
      <button type="button" class="close" data-dismiss="modal" aria-label="@lang('linkpayment::lang.close')"><span aria-hidden="true">&times;</span></button>
      <h4 class="modal-title">@lang('linkpayment::lang.' . ($edit ? 'title_edit_' : 'title_new_') . ($dir == 'in' ? 'in' : 'out'))</h4>
    </div>

    <div class="modal-body" id="pi_main_body">
      <div class="row">
        <div class="col-md-6">
          <div class="form-group">
            {!! Form::label('pi_contact_id', __('linkpayment::lang.party') . ':*') !!}
            @if($edit && empty($party_locked))
              {{-- not linked to anything yet: the party can still be changed --}}
              <select name="contact_id" id="pi_contact_id" class="form-control" style="width:100%" required>
                <option value="{{ $edit_contact->id }}" selected>{{ $edit_contact->name }}</option>
              </select>
            @elseif($edit)
              {{-- linked: the party of a saved payment cannot be changed --}}
              <select id="pi_contact_id" class="form-control" style="width:100%" disabled>
                <option value="{{ $edit_contact->id }}" selected>{{ $edit_contact->name }}</option>
              </select>
              <input type="hidden" name="contact_id" value="{{ $edit_contact->id }}">
            @else
              <select name="contact_id" id="pi_contact_id" class="form-control" style="width:100%" required>
                @if(!empty($pre_contact))<option value="{{ $pre_contact->id }}" selected>{{ $pre_contact->name }}</option>@endif
              </select>
              <p class="help-block">@lang('linkpayment::lang.party_both_only')</p>
            @endif
          </div>
        </div>
      </div>

      @php
        // Amount field after "Paid on" (Payment In and Payment Out), so the columns are narrower
        $pi_col = ! empty($accounts) ? 3 : 4;
      @endphp
      <div class="row payment_row" style="margin-top:15px">
        <div class="col-md-{{ $pi_col }}">
          <div class="form-group">
            {!! Form::label('pi_method', __('purchase.payment_method') . ':*') !!}
            {!! Form::select('method', $payment_types, $payment_line->method, ['class' => 'form-control payment_types_dropdown', 'id' => 'pi_method', 'required']); !!}
          </div>
        </div>
        <div class="col-md-{{ $pi_col }}">
          <div class="form-group">
            {!! Form::label('pi_paid_on', __('lang_v1.paid_on') . ':*') !!}
            <div class="input-group">
              <span class="input-group-addon"><i class="fa fa-calendar"></i></span>
              {!! Form::text('paid_on', @format_datetime($payment_line->paid_on), ['class' => 'form-control', 'id' => 'pi_paid_on', 'readonly', 'required']); !!}
            </div>
          </div>
        </div>
        @if(true)
          <div class="col-md-{{ $pi_col }}">
            <div class="form-group" id="pi_amount_group" style="margin-bottom:0">
              {!! Form::label('pi_amount', __($dir == 'in' ? 'linkpayment::lang.received' : 'linkpayment::lang.paid_amount') . ':') !!}
              {!! Form::text('amount', $edit ? @num_format($payment_line->amount) : null, ['class' => 'form-control input_number', 'id' => 'pi_amount', 'autocomplete' => 'off']); !!}
            </div>
          </div>
        @endif
        @if(!empty($accounts))
          <div class="col-md-{{ $pi_col }}">
            <div class="form-group">
              {!! Form::label('pi_account_id', __('lang_v1.payment_account') . ':') !!}
              {!! Form::select('account_id', $accounts, $edit ? $payment_line->account_id : '', ['class' => 'form-control', 'id' => 'pi_account_id']); !!}
            </div>
          </div>
        @endif
        <div class="clearfix"></div>
        @include('transaction_payment.payment_type_details')
        <div class="col-md-12">
          <div class="form-group">
            {!! Form::label('pi_note', __('lang_v1.payment_note') . ':') !!}
            {!! Form::textarea('note', $edit ? $payment_line->note : null, ['class' => 'form-control', 'rows' => 2, 'id' => 'pi_note']); !!}
          </div>
        </div>
      </div>
    </div>

    <div class="modal-body" id="pi_link_view">
      <div class="row pi-lhead">
        <div class="col-sm-4">
          <span class="pi-k">@lang('linkpayment::lang.party')</span>
          <span class="pi-v" id="pi_link_party">-</span>
        </div>
        <div class="col-sm-4">
          <span class="pi-lamt">@lang($dir == 'in' ? 'linkpayment::lang.received' : 'linkpayment::lang.paid_amount')</span>
          <input type="text" class="form-control input-sm input_number" id="pi_link_amount" autocomplete="off">
        </div>
        <div class="col-sm-4 text-right">
          @if(! $edit)
            <button type="button" class="btn btn-info btn-sm" id="pi_auto_btn" title="@lang('linkpayment::lang.auto_link_tooltip')"><i class="fa fa-magic"></i> @lang('linkpayment::lang.auto_link')</button>
          @endif
          <button type="button" class="btn btn-default btn-sm" id="pi_reset_btn" title="@lang('linkpayment::lang.reset_tooltip')"><i class="fa fa-undo"></i> @lang('linkpayment::lang.reset')</button>
        </div>
      </div>
      <div class="row pi-tools">
        <div class="col-sm-4">
          <select id="pi_type_filter" class="form-control input-sm">
            <option value="">@lang('linkpayment::lang.all_transactions')</option>
          </select>
        </div>
        <div class="col-sm-8">
          <input type="text" id="pi_search" class="form-control input-sm" autocomplete="off" placeholder="@lang('linkpayment::lang.pi_search')">
        </div>
      </div>

      <div class="pi-grid-wrap">
        <table class="table table-bordered table-condensed">
          <thead>
            <tr>
              <th style="width:34px"><input type="checkbox" id="pi_check_all"></th>
              <th>@lang('linkpayment::lang.date')</th>
              <th>@lang('linkpayment::lang.type')</th>
              <th>@lang('linkpayment::lang.ref_no')</th>
              <th class="num">@lang('linkpayment::lang.link_total')</th>
              <th class="num">@lang('linkpayment::lang.balance')</th>
              <th class="num">@lang('linkpayment::lang.linked_amount')</th>
            </tr>
          </thead>
          <tbody id="pi_rows">
            <tr><td colspan="7" class="text-center text-muted">@lang('linkpayment::lang.select_party_first')</td></tr>
          </tbody>
        </table>
      </div>

      <div class="text-right" style="margin-top:6px">
        <span class="pi-k">@lang('linkpayment::lang.total_outstanding')</span>
        <span class="pi-v" id="pi_total_outstanding">-</span>
      </div>
    </div>

    @if(true)
    <div class="modal-body" id="pi_history_view">
      <div class="pi-hist-bar">
        <button type="button" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-sm" id="pi_hist_back"><i class="fa fa-arrow-left"></i> @lang('linkpayment::lang.ph_back')</button>
        <strong id="pi_hist_title"></strong>
        <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm" id="pi_hist_print"><i class="fa fa-print"></i> @lang('linkpayment::lang.ph_print')</button>
      </div>
      <div class="pi-grid-wrap" id="pi_hist_body"></div>
    </div>
    @endif

    <div class="modal-footer">
      <div class="pi-foot pi-foot-link">
        <div class="pi-v">@lang('linkpayment::lang.unused_amount') : <span id="pi_link_unused">0.00</span></div>
        <div>
          <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" id="pi_link_cancel">@lang('linkpayment::lang.cancel')</button>
          <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-text-white" id="pi_link_done">@lang('linkpayment::lang.done')</button>
        </div>
      </div>
      <div class="pi-foot pi-foot-main">
        <div class="pi-v pi-total-wrap">@lang('linkpayment::lang.total_payment'): <span id="pi_total_payment">0</span>
          <span class="pi-sub" id="pi_alloc_info" style="display:none"
                title="@lang('linkpayment::lang.pi_unused_hint')">
            @lang('linkpayment::lang.pi_allocated'): <span id="pi_allocated">0</span> &middot; @lang('linkpayment::lang.pi_unused'): <span id="pi_unused">0</span>
          </span>
        </div>
        @if(true)
          <div>
            <button type="button" class="tw-dw-btn tw-dw-btn-success tw-text-white" id="pi_link_btn" title="@lang('linkpayment::lang.link_payment_tooltip')"><i class="fa fa-link"></i> @lang('linkpayment::lang.link_payment')</button>
            <button type="button" class="tw-dw-btn tw-dw-btn-outline" id="pi_history_btn" style="{{ $edit ? '' : 'display:none' }}"><i class="fa fa-history"></i> @lang('linkpayment::lang.payment_history')</button>
          </div>
        @endif
        <div>
          <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">@lang('messages.close')</button>
          <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white" id="pi_submit">@lang('messages.save')</button>
        </div>
      </div>
    </div>
    {!! Form::close() !!}
  </div>
</div>

@include('linkpayment::partials.close_guard')
<script>
(function () {
    var $ = window.jQuery;
    var $form = $('#payment_in_form');
    var $modal = $form.closest('.modal');
    var lpAllowClose = window.lpGuardModal ? window.lpGuardModal($modal) : function () {};
    var L = @json(trans('linkpayment::lang'));
    var EDIT = @json((bool) $edit);
    var PARTY_LOCKED = @json(! empty($party_locked));
    var EDIT_ID = @json($edit ? $payment_line->id : null);
    var rowsLoaded = !EDIT;     // a saved payment must not be saved before its invoices are loaded
    var editApplied = false;
    // opened from the party ledger "Edit link": go straight to the link view once the invoices are loaded
    var openLinkView = @json(request()->query('link') ? true : false);
    var PRE_TXN = @json(! empty($pre_txn) ? (int) $pre_txn : 0);
    var PRE_PARTY = @json(! empty($pre_contact) ? (string) $pre_contact->id : '');
    function afterRows() {
        if (openLinkView && EDIT) { openLinkView = false; $('#pi_link_btn').trigger('click'); }
        // opened from a bill: tick that bill with its full balance (the rows can load more than once while opening)
        if (PRE_TXN && String($('#pi_contact_id').val()) === PRE_PARTY) {
            var $tr = $('#pi_rows input[name="payments[' + PRE_TXN + ']"]').closest('tr');
            if ($tr.length && !$tr.find('.pi-check').prop('checked') && tickRow($tr)) { syncAmount(); recalc(); }
        }
    }
    // once the user ticks / unticks anything or picks another party, stop preselecting
    $(document).on('change', '#payment_in_form .pi-check, #payment_in_form #pi_check_all', function (e) { if (e.originalEvent) { PRE_TXN = 0; } });
    $(document).on('select2:select select2:clear', '#pi_contact_id', function () { PRE_TXN = 0; });

    // money helpers in integer minor units (no float drift), same as the Link Payment dialog
    var P = parseInt(window.__currency_precision, 10);
    if (isNaN(P) || P < 0 || P > 4) { P = 2; }
    var F = Math.pow(10, P);
    function toMinor(n) { n = parseFloat(n); return isNaN(n) ? 0 : Math.round(n * F); }
    function fromMinor(m) { return m / F; }
    function fmt(m) {
        return typeof window.__currency_trans_from_en === 'function'
            ? window.__currency_trans_from_en(fromMinor(m), true)
            : fromMinor(m).toFixed(P);
    }
    function readAmt($el) {
        return toMinor(typeof window.__read_number === 'function' ? (window.__read_number($el) || 0) : (parseFloat($el.val()) || 0));
    }
    function writeAmt($el, m) {
        if (typeof window.__write_number === 'function') { window.__write_number($el, fromMinor(m)); } else { $el.val(fromMinor(m).toFixed(P)); }
    }
    function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }

    $('#pi_paid_on').datetimepicker({
        format: moment_date_format + ' ' + moment_time_format,
        ignoreReadonly: true
    });

    // The global .view_modal "shown" handler (common.js) re-runs a plain select2 on every
    // ".select2" element, which includes the wrapper of an already built select2 and hides it.
    // So the party search is built only after that handler has run.
    function initPartySearch() {
        var $sel = $('#pi_contact_id');
        if ((EDIT && PARTY_LOCKED) || !$sel.length || $sel.data('select2')) { return; }
        $sel.select2({
            width: '100%',
            dropdownParent: $modal,
            placeholder: L.search_party,
            allowClear: true,
            minimumInputLength: 0,
            ajax: {
                url: '{{ $urls['contacts'] }}',
                dataType: 'json',
                delay: 250,
                data: function (p) { return { q: p.term || '' }; },
                processResults: function (d) { return { results: d }; },
                cache: true
            }
        });
    }
    if ($modal.hasClass('in')) {
        initPartySearch();
    } else {
        // bound after common.js's document handler, so it runs after it
        $(document).one('shown.bs.modal', '.view_modal', initPartySearch);
    }

    var HAS_AMOUNT = true;   // Payment In and Payment Out both take an amount (unused part is kept as advance)
    var AMOUNT_LABEL = @json($dir == 'in' ? 'ph_amount_received' : 'ph_amount_paid');
    var $amt = $('#pi_amount'), $auto = $('#pi_auto_link'), $search = $('#pi_search'), $type = $('#pi_type_filter');
    var lastErr = '';

    function plain(h) { return $('<div>').html(h == null ? '' : String(h)).text(); }
    function enteredAmt() { return HAS_AMOUNT ? readAmt($amt) : 0; }
    function autoOn() { return false; }   // Auto Link is a one-time button now, it never locks the rows
    function $dataRows() { return $('#pi_rows tr[data-due]'); }

    // ---- search + transaction type filter (client side, work together) ----
    function applyFilter() {
        var q = $.trim($search.val()).toLowerCase(), t = $type.val(), shown = 0, $all = $dataRows();
        $all.each(function () {
            var $tr = $(this);
            var ok = (!t || $tr.attr('data-type') === t) && (!q || String($tr.attr('data-search')).indexOf(q) !== -1);
            $tr.toggleClass('pi-hide', !ok);
            if (ok) { shown++; }
        });
        $('#pi_nomatch').toggleClass('pi-hide', !($all.length && shown === 0));
    }

    // Fixed, Vyapar-style list of transaction types (always shown, in this order).
    // value = the row's type label (what applyFilter compares), text = short name.
    var IS_IN = @json($dir === 'in');

    // Vyapar-style transaction type lists. value = the row's type label (what the filter compares), text = shown name.
    // Types this POS does not have (Lite Sale, Sale FA, Purchase FA) are listed but match no rows.
    var LP_TYPES_RECEIVABLE = [
        [L.type_sell, 'Sale'], ['__lite_sale', 'Lite Sale'], [L.type_purchase_return, 'Debit Note'],
        [L.payment_out_label, 'Payment-Out'], [L.type_opening_receivable, 'Receivable Opening Bal'],
        [L.type_party_transfer_paid, 'Party to Party [Paid]'], ['__sale_fa', 'Sale FA'], [L.type_journal_entry_paid, 'Journal Entry [Paid]']
    ];
    var LP_TYPES_PAYABLE = [
        [L.type_purchase, 'Purchase'], [L.payment_in_label, 'Payment-In'], [L.type_opening_payable, 'Payable Opening Bal'],
        [L.type_sell_return, 'Credit Note'], [L.type_party_transfer_received, 'Party to Party [Received]'], [L.type_expense, 'Expense'],
        ['__purchase_fa', 'Purchase FA'], [L.type_journal_entry_received, 'Journal Entry [Received]']
    ];
    var TYPE_OPTIONS = IS_IN ? LP_TYPES_RECEIVABLE : LP_TYPES_PAYABLE;
    function buildTypeOptions(rows) {
        var prev = $type.val();
        $type.find('option:gt(0)').remove();
        var seen = {};
        $.each(TYPE_OPTIONS, function (i, o) {
            seen[o[0]] = true;
            $type.append($('<option>').val(o[0]).text(o[1]));
        });
        $type.val(seen[prev] ? prev : '');
    }

    buildTypeOptions([]);

    function renderRows(rows) {
        var $tb = $('#pi_rows');
        rowsLoaded = true;
        $('#pi_check_all').prop('checked', false);
        buildTypeOptions(rows);
        if (!rows.length) {
            $tb.html('<tr><td colspan="7" class="text-center text-muted">' + esc(L.pi_no_rows) + '</td></tr>');
            $('#pi_total_outstanding').text(fmt(0));
            recalc();
            afterRows();
            return;
        }
        var html = '', total = 0;
        $.each(rows, function (i, r) {
            var due = toMinor(r.available);
            total += due;
            html += '<tr data-due="' + due + '" data-idx="' + i + '">' +
                '<td><input type="checkbox" class="pi-check"></td>' +
                '<td>' + esc(r.date_display) + '</td>' +
                '<td>' + esc(r.type_label) + '</td>' +
                '<td>' + esc(r.ref_no) + '</td>' +
                '<td class="num">' + fmt(toMinor(r.total)) + '</td>' +
                '<td class="num pi-bal">' + fmt(due) + '</td>' +
                '<td class="num pi-amt-cell"><input type="text" inputmode="decimal" autocomplete="off" class="form-control input-sm input_number pi-amount" name="' + (r.offset_payment_id ? 'offsets[' + parseInt(r.offset_payment_id, 10) + ']' : 'payments[' + parseInt(r.id, 10) + ']') + '" disabled></td>' +
                '</tr>';
        });
        html += '<tr id="pi_nomatch" class="pi-hide"><td colspan="7" class="text-center text-muted">' + esc(L.pi_no_match) + '</td></tr>';
        $tb.html(html);
        // searchable text per row (attributes are set via .attr() so any character is safe)
        $dataRows().each(function (i) {
            var r = rows[i], tot = toMinor(r.total), due = toMinor(r.available);
            $(this).attr('data-type', r.type_label).attr('data-search', [
                r.date_display, r.type_label, r.ref_no,
                plain(fmt(tot)), plain(fmt(due)),
                fromMinor(tot).toFixed(P), fromMinor(due).toFixed(P), String(fromMinor(tot)), String(fromMinor(due))
            ].join(' ').toLowerCase());
        });
        $('#pi_total_outstanding').text(fmt(total));
        applyFilter();
        lockForAuto();
        if (EDIT && !editApplied) {
            // first load of a saved payment: tick the invoices it is applied to with their saved amounts
            editApplied = true;
            $dataRows().each(function (i) {
                var own = toMinor(rows[i].linked || 0);
                if (own > 0) { setRow($(this), true, own); }
            });
            reorderRows();
        }
        recalc();
        afterRows();
    }

    // unselected rows first (original order), selected rows last - applied on Done, not while ticking
    function reorderRows() {
        var $tb = $('#pi_rows'), trs = $dataRows().get();
        trs.sort(function (a, b) {
            var sa = $(a).find('.pi-check').prop('checked') ? 1 : 0, sb = $(b).find('.pi-check').prop('checked') ? 1 : 0;
            if (sa !== sb) { return sa - sb; }
            return parseInt($(a).attr('data-idx'), 10) - parseInt($(b).attr('data-idx'), 10);
        });
        $.each(trs, function (i, tr) { $tb.append(tr); });
        $tb.append($('#pi_nomatch'));
    }

    function loadRows() {
        var id = $('#pi_contact_id').val();
        if (!id) { renderRows([]); return; }
        $('#pi_rows').html('<tr><td colspan="7" class="text-center text-muted">' + esc(L.loading) + '</td></tr>');
        var q = { contact_id: id };
        if (EDIT) { q.payment_id = EDIT_ID; }
        $.getJSON('{{ $urls['invoices'] }}', q)
            .done(function (d) {
                if (!d.success) { toastr.error(d.msg); renderRows([]); return; }
                renderRows(d.rows || []);
            })
            .fail(function () { renderRows([]); });
    }
    $('#pi_contact_id').on('change', loadRows);

    // Vyapar behaviour: the Link Payment dialog only edits the form's rows; Done keeps them, Cancel restores them.
    // amtAuto: the Amount was filled from the ticked rows (it was not typed), so it follows them.
    var amtAuto = false;
    var snap = null;
    var OVER_MSG = @json($dir == 'in' ? __('linkpayment::lang.received_more_than_total') : __('linkpayment::lang.paid_more_than_total_out'));

    function lockForAuto() {}
    function refresh() { recalc(); }

    function rowDue($tr) { return parseInt($tr.data('due'), 10); }
    function rowAmt($tr) { return $tr.find('.pi-check').prop('checked') ? readAmt($tr.find('.pi-amount')) : 0; }
    function sumAlloc(except) {
        var s = 0;
        $dataRows().each(function () { if (this !== except) { s += rowAmt($(this)); } });
        return s;
    }

    function setRow($tr, on, amount) {
        var $in = $tr.find('.pi-amount');
        $tr.toggleClass('pi-on', on).find('.pi-check').prop('checked', on);
        if (on) {
            $in.prop('disabled', false);
            writeAmt($in, amount == null ? rowDue($tr) : amount);
        } else {
            $in.val('').prop('disabled', true);
        }
    }

    function setAmountBoxes(m) {
        if (m > 0) { writeAmt($amt, m); } else { $amt.val(''); }
        $('#pi_link_amount').val($amt.val());
    }
    // the Amount follows the ticked rows while it was not typed
    function syncAmount() {
        if (amtAuto) { setAmountBoxes(sumAlloc()); }
    }

    // ticking a row: Amount empty -> the row takes its balance and the Amount follows the rows;
    // Amount entered -> the row takes what is still unused, up to its balance
    function tickRow($tr) {
        var due = rowDue($tr), A = enteredAmt(), a = due;
        if (A <= 0) {
            amtAuto = true;
        } else if (!amtAuto) {
            var avail = A - sumAlloc($tr[0]);
            if (avail <= 0) { toastr.info(L.no_balance_to_link); return false; }
            a = Math.min(due, avail);
        }
        setRow($tr, true, a);
        return true;
    }

    function recalc() {
        var A = enteredAmt(), amountMode = HAS_AMOUNT && A > 0, ok = true, alloc = 0;
        lastErr = '';
        $dataRows().each(function () {
            var $tr = $(this), $in = $tr.find('.pi-amount');
            var due = rowDue($tr);
            if (!$tr.find('.pi-check').prop('checked')) {
                $in.closest('td').removeClass('has-error');
                $tr.find('.pi-bal').text(fmt(due));   // nothing linked on this row
                return;
            }
            var m = readAmt($in);
            // balance left on this row after the amount linked to it
            $tr.find('.pi-bal').text(fmt(due - m));
            var bad = m > due || m <= 0;
            $in.closest('td').toggleClass('has-error', bad);
            if (bad) { ok = false; lastErr = m <= 0 ? L.pi_err_row_amount : L.pi_err_no_rows; }
            alloc += m;
        });

        if (!rowsLoaded) { ok = false; lastErr = L.loading; }
        var total = alloc, unused = 0;
        var noAmount = A <= 0, over = A > 0 && alloc > A;
        $('#pi_amount_group').toggleClass('has-error', over || (noAmount && ($amt.val() !== '' || alloc > 0)));
        if (noAmount) { ok = false; lastErr = L.pi_err_amount_positive; }
        else if (over) { ok = false; lastErr = OVER_MSG; }
        if (!noAmount) { total = A; unused = Math.max(A - alloc, 0); }

        // Link Payment dialog footer: Unused Amount (negative when the rows take more than the Amount)
        var signed = noAmount ? 0 : A - alloc;
        $('#pi_link_unused').text(fmt(signed)).toggleClass('pi-neg', signed < 0);
        $('#pi_auto_btn').toggleClass('pi-dim', noAmount || signed <= 0);
        $('#pi_history_btn').toggle(EDIT || alloc > 0);

        $('#pi_total_payment').text(fmt(total));
        $('#pi_allocated').text(fmt(alloc));
        $('#pi_unused').text(fmt(unused));
        $('#pi_alloc_info').toggle(amountMode);
        $('#pi_submit').prop('disabled', !ok);
        return ok;
    }

    $form.on('change', '.pi-check', function () {
        var $tr = $(this).closest('tr');
        if (this.checked) { if (!tickRow($tr)) { this.checked = false; } } else { setRow($tr, false); }
        syncAmount(); recalc();
    });
    $form.on('change', '#pi_check_all', function () {
        var on = this.checked;
        // only the rows the filters currently show
        $('#pi_rows tr[data-due]:not(.pi-hide)').each(function () {
            var $tr = $(this), checked = $tr.find('.pi-check').prop('checked');
            if (on && !checked) { tickRow($tr); } else if (!on && checked) { setRow($tr, false); }
        });
        syncAmount(); recalc();
    });
    // typing a linked amount: clamped at every keystroke to the row balance and to what is still unused
    // amount boxes: numbers only (digits, one decimal point, thousands commas)
    function lpNumOnly(el) {
        var v = String(el.value), c = v.replace(/[^0-9.,]/g, '');
        var i = c.indexOf('.');
        if (i > -1) { c = c.slice(0, i + 1) + c.slice(i + 1).replace(/[.,]/g, ''); }
        if (c !== v) {
            var pos = (el.selectionStart || c.length) - (v.length - c.length);
            el.value = c;
            try { el.setSelectionRange(Math.max(pos, 0), Math.max(pos, 0)); } catch (e) {}
        }
    }
    function lpNumKey(e) {
        if (e.ctrlKey || e.metaKey || e.altKey || !e.key || e.key.length !== 1) { return; }
        if (!/[0-9.,]/.test(e.key) || (e.key === '.' && String(this.value).indexOf('.') > -1 && !(this.selectionStart === 0 && this.selectionEnd === this.value.length))) { e.preventDefault(); }
    }
    $form.on('keydown', '.pi-amount', lpNumKey);
    // typed amounts are shown the same way as the rest (thousand separators and 2 decimals) once the box is left
    $form.on('blur', '.pi-amount, #pi_amount, #pi_link_amount', function () {
        var $in = $(this);
        if ($in.prop('disabled') || $.trim($in.val()) === '') { return; }
        writeAmt($in, readAmt($in));
    });
    $form.on('input change', '.pi-amount', function () {
        lpNumOnly(this);
        var $in = $(this), $tr = $in.closest('tr'), max = rowDue($tr), A = enteredAmt();
        if (!amtAuto && A > 0) { max = Math.min(max, A - sumAlloc($tr[0])); }
        max = Math.max(max, 0);
        if (readAmt($in) > max) { writeAmt($in, max); }
        syncAmount(); recalc();
    });
    // clicking the (disabled) amount cell ticks the row
    $form.on('click', 'tr[data-due] td.pi-amt-cell', function () {
        var $tr = $(this).closest('tr');
        if (!$tr.find('.pi-check').prop('checked') && tickRow($tr)) { syncAmount(); recalc(); $tr.find('.pi-amount').focus().select(); }
    });

    // search / type filter
    $search.on('input', function () { applyFilter(); });
    $search.on('keydown', function (e) { if (e.which === 13) { e.preventDefault(); } });
    $type.on('change', function () { applyFilter(); });

    // the Amount typed by hand (main form or dialog): it stops following the rows
    $amt.on('input change', function () {
        amtAuto = $.trim($amt.val()) === '' && sumAlloc() > 0;
        $('#pi_link_amount').val($amt.val());
        recalc();
    });
    $('#pi_link_amount').on('input change', function () {
        $amt.val($(this).val());
        amtAuto = $.trim($amt.val()) === '' && sumAlloc() > 0;
        syncAmount();
        recalc();
        if (readAmt($amt) > 0 && sumAlloc() > readAmt($amt)) { toastr.error(OVER_MSG); }
    });

    // AUTO LINK (new payments only): spreads what is still unused over the rows shown, oldest first.
    // Dimmed (but still clickable) when there is nothing left to link: it answers "No balance to link".
    $('#pi_auto_btn').on('click', function () {
        var A = enteredAmt(), rem = A - sumAlloc();
        if (A <= 0 || rem <= 0) { toastr.info(L.no_balance_to_link); return; }
        $dataRows().each(function () {
            var $tr = $(this);
            if ($tr.hasClass('pi-hide') || rem <= 0) { return; }
            var cur = rowAmt($tr), a = Math.min(rowDue($tr) - cur, rem);
            if (a > 0) { setRow($tr, true, cur + a); rem -= a; }
        });
        amtAuto = false;
        recalc();
    });
    // RESET: clear every link; Unused Amount is the full Amount again
    $('#pi_reset_btn').on('click', function () {
        $dataRows().each(function () { setRow($(this), false); });
        $('#pi_check_all').prop('checked', false);
        if (amtAuto) { setAmountBoxes(0); amtAuto = false; }
        recalc();
    });

    // open / close the Link Payment dialog
    function takeSnap() {
        var rows = [];
        $dataRows().each(function () { var $tr = $(this); rows.push([$tr.find('.pi-check').prop('checked'), $tr.find('.pi-amount').val()]); });
        snap = { amt: $amt.val(), auto: amtAuto, rows: rows };
    }
    function restoreSnap() {
        if (!snap) { return; }
        $dataRows().each(function (i) {
            var $tr = $(this), r = snap.rows[i];
            if (!r) { return; }
            $tr.toggleClass('pi-on', !!r[0]).find('.pi-check').prop('checked', !!r[0]);
            $tr.find('.pi-amount').val(r[1]).prop('disabled', !r[0]);
        });
        $amt.val(snap.amt); amtAuto = snap.auto;
        $('#pi_link_amount').val(snap.amt);
        recalc();
    }
    $('#pi_link_btn').on('click', function () {
        if (!$('#pi_contact_id').val()) { toastr.error(L.pi_err_party); return; }
        takeSnap();
        $('#pi_link_party').text($.trim($('#pi_contact_id option:selected').text()) || '-');
        $('#pi_link_amount').val($amt.val());
        recalc();
        $form.addClass('pi-link-mode');
    });
    $('#pi_link_cancel').on('click', function () { restoreSnap(); $form.removeClass('pi-link-mode'); });
    $('#pi_link_done').on('click', function () {
        var A = enteredAmt();
        if (A > 0 && sumAlloc() > A) { toastr.error(OVER_MSG); return; }
        // a row left at 0 is not a link
        $dataRows().each(function () { var $tr = $(this); if ($tr.find('.pi-check').prop('checked') && readAmt($tr.find('.pi-amount')) <= 0) { setRow($tr, false); } });
        syncAmount();
        recalc();
        reorderRows();
        $form.removeClass('pi-link-mode');
    });

    // ---- payment history = the CURRENT payment (what is in the form now, not saved yet): view + print ----
    var curData = null;

    function currentPayment() {
        var A = enteredAmt(), amountMode = HAS_AMOUNT && A > 0, lines = [], alloc = 0;
        $dataRows().each(function () {
            var $tr = $(this);
            if (!$tr.find('.pi-check').prop('checked')) { return; }
            var m = readAmt($tr.find('.pi-amount'));
            if (m <= 0) { return; }
            var due = parseInt($tr.data('due'), 10), $td = $tr.children('td');
            lines.push({ date: $.trim($td.eq(1).text()), type: $.trim($td.eq(2).text()), ref: $.trim($td.eq(3).text()), due: due, paid: m, balance: due - m });
            alloc += m;
        });
        return {
            party: $.trim($('#pi_contact_id option:selected').text()),
            paid_on: $.trim($('#pi_paid_on').val()),
            method: $.trim($('#pi_method option:selected').text()),
            account: $('#pi_account_id').val() ? $.trim($('#pi_account_id option:selected').text()) : '',
            note: $.trim($('#pi_note').val()),
            lines: lines,
            allocated: alloc,
            unused: amountMode ? Math.max(A - alloc, 0) : 0,
            total: amountMode ? A : alloc
        };
    }

    function currentHtml(d) {
        if (d.total <= 0) { return '<p class="text-muted text-center">' + esc(L.ph_empty) + '</p>'; }
        var info = [[L.party, d.party], [L.ph_paid_on, d.paid_on], [L.ph_method, d.method]];
        if (d.account) { info.push([L.ph_account, d.account]); }
        info.push([L[AMOUNT_LABEL], fmt(d.total), true]);
        if (d.note) { info.push([L.ph_note, d.note]); }
        var h = '<table class="table table-bordered table-condensed pi-hist"><tbody>';
        $.each(info, function (i, r) {
            h += '<tr><th style="width:30%">' + esc(r[0]) + '</th><td>' + (r[2] ? r[1] : esc(r[1])) + '</td></tr>';
        });
        h += '</tbody></table>';

        h += '<table class="table table-bordered table-condensed pi-hist"><thead><tr>' +
            '<th style="width:34px">#</th><th>' + esc(L.date) + '</th><th>' + esc(L.type) + '</th><th>' + esc(L.ref_no) + '</th>' +
            '<th class="num">' + esc(L.outstanding) + '</th><th class="num">' + esc(L.ph_this_payment) + '</th><th class="num">' + esc(L.balance) + '</th>' +
            '</tr></thead><tbody>';
        $.each(d.lines, function (i, l) {
            h += '<tr><td>' + (i + 1) + '</td><td>' + esc(l.date) + '</td><td>' + esc(l.type) + '</td><td>' + esc(l.ref) + '</td>' +
                '<td class="num">' + fmt(l.due) + '</td><td class="num">' + fmt(l.paid) + '</td><td class="num">' + fmt(l.balance) + '</td></tr>';
        });
        if (d.unused > 0) {
            h += '<tr><td></td><td colspan="3"><em>' + esc(L.ph_unused_row) + '</em></td><td></td><td class="num">' + fmt(d.unused) + '</td><td></td></tr>';
        }
        h += '</tbody><tfoot>' +
            '<tr><th colspan="5" class="num">' + esc(L.total_payment) + '</th><th class="num">' + fmt(d.total) + '</th><th></th></tr>' +
            '</tfoot></table>';
        return h;
    }

    function printHistory() {
        if (!curData || curData.total <= 0) { return; }
        var title = esc(L.ph_title) + ' - ' + esc(curData.party);
        var css = 'body{font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#000;margin:16px}' +
            'h3{margin:0 0 4px}p{margin:0 0 10px}' +
            'table{width:100%;border-collapse:collapse;margin-bottom:14px}' +
            'th,td{border:1px solid #444;padding:4px 6px;vertical-align:top;text-align:left}' +
            'th{background:#eee}.num{text-align:right;white-space:nowrap}tr{page-break-inside:avoid}';
        var doc = '<!doctype html><html><head><meta charset="utf-8"><title>' + title + '</title><style>' + css + '</style></head><body>' +
            '<h3>' + title + '</h3><p>' + esc(L.ph_printed_on) + ': ' + esc(new Date().toLocaleString()) + '</p>' + currentHtml(curData) + '</body></html>';
        var $f = $('<iframe style="position:fixed;right:0;bottom:0;width:0;height:0;border:0" aria-hidden="true"></iframe>').appendTo('body');
        var w = $f[0].contentWindow;
        w.document.open(); w.document.write(doc); w.document.close();
        setTimeout(function () {
            try { w.focus(); w.print(); } finally { setTimeout(function () { $f.remove(); }, 1500); }
        }, 250);
    }

    $('#pi_contact_id').on('change', function () { amtAuto = false; });
    // built from the form every time it is opened, so it always shows the payment as it stands now
    $('#pi_history_btn').on('click', function () {
        if (!$('#pi_contact_id').val()) { toastr.error(L.pi_err_party); return; }
        curData = currentPayment();
        $('#pi_hist_title').html(esc(L.ph_title) + ' - ' + esc(curData.party) + ' <small class="text-muted">(' + esc(L.ph_current) + ')</small>');
        $('#pi_hist_body').html(currentHtml(curData));
        $('#pi_hist_print').prop('disabled', curData.total <= 0);
        $form.addClass('pi-history-mode');
    });
    $('#pi_hist_back').on('click', function () { $form.removeClass('pi-history-mode'); });
    $('#pi_hist_print').on('click', printHistory);

    $form.on('submit', function (e) {
        e.preventDefault();
        if (!$('#pi_contact_id').val()) { toastr.error(L.pi_err_party); return; }
        if (!recalc()) { toastr.error(lastErr || L.pi_err_no_rows); return; }
        var $btn = $('#pi_submit').prop('disabled', true);
        $.ajax({ method: 'POST', url: $form.attr('action'), dataType: 'json', data: $form.serialize() })
            .done(function (r) {
                if (r.success) {
                    toastr.success(r.msg);
                    lpAllowClose();
                    $modal.modal('hide');
                    if (typeof payment_party_table !== 'undefined' && payment_party_table.ajax) { payment_party_table.ajax.reload(null, false); }
                    if (typeof sell_table !== 'undefined' && sell_table.ajax) { sell_table.ajax.reload(); }
                    if (typeof purchase_table !== 'undefined' && purchase_table.ajax) { purchase_table.ajax.reload(); }
                    if (typeof get_contact_ledger === 'function' && $('#contact_ledger_div').length) { get_contact_ledger(); }
                } else {
                    toastr.error(r.msg);
                    $btn.prop('disabled', false);
                }
            })
            .fail(function () { toastr.error(LANG.something_went_wrong); $btn.prop('disabled', false); });
    });

    if (EDIT) { loadRows(); }
    else if ($('#pi_contact_id').val()) { loadRows(); }
    recalc();
})();
</script>
