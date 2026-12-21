{{-- Link Payment to Transactions (Modules/LinkPayment). Injected before </body>. --}}
@php($L = $config['lang'])
<style>
    .lp-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;margin:10px 0 14px;}
    .lp-bar .lp-summary{font-size:13px;color:#374151}
    .lp-bar .lp-summary b{font-weight:600}
    .lp-locked{pointer-events:none;opacity:.75}
    .lp-locked .select2-selection{background:#eef2f7 !important}
    #lp_modal .lp-head{display:flex;flex-wrap:wrap;gap:10px 22px;align-items:flex-end;margin-bottom:12px}
    #lp_modal .lp-head .lp-k{font-size:12px;color:#6b7280;display:block}
    #lp_modal .lp-head .lp-v{font-size:15px;font-weight:600}
    #lp_modal .lp-head input{width:130px;text-align:right}
    #lp_modal .lp-toolbar{display:flex;gap:8px;margin-bottom:8px;flex-wrap:wrap}
    #lp_modal .lp-toolbar select{max-width:240px}
    #lp_modal .lp-toolbar input{max-width:260px}
    #lp_modal .lp-grid-wrap{max-height:52vh;overflow:auto;border:1px solid #e5e7eb}
    #lp_modal table{margin:0}
    #lp_modal thead th{position:sticky;top:0;background:#16a34a;color:#fff;z-index:1;white-space:nowrap}
    #lp_modal td.num,#lp_modal th.num{text-align:right;white-space:nowrap}
    #lp_modal .lp-linked{width:130px;text-align:right;margin-left:auto}
    #lp_modal tr.lp-on{background:#f0fdf4}#lp_modal tr.lp-off td{opacity:.45}
    #lp_modal .lp-foot{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;width:100%}
    #lp_modal .lp-rem{font-size:15px;text-align:left}
    #lp_modal .lp-rem.lp-neg .lp-rem-v{color:#dc2626}
    #lp_modal .lp-note{color:#b45309;font-size:12px;margin-top:6px}
    #lp_history_modal td.num,#lp_history_modal th.num{text-align:right}
</style>

<div class="modal fade" id="lp_modal" tabindex="-1" role="dialog" aria-labelledby="lp_modal_title">
    <div class="modal-dialog modal-lg" role="document" style="width:min(1000px,96vw)">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close lp-cancel" aria-label="{{ $L['close'] }}"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="lp_modal_title">{{-- the dialog is named after the page it is opened from --}}{{ $L[[
                    'sell' => ! empty($config['pos']) ? 'page_pos' : (! empty($config['is_edit']) ? 'page_edit_sale' : 'page_add_sale'),
                    'pos_edit' => 'page_edit_pos',
                    'purchase' => ! empty($config['is_edit']) ? 'page_edit_purchase' : 'page_add_purchase',
                    'expense' => ! empty($config['is_edit']) ? 'page_edit_expense' : 'page_add_expense',
                    'sell_return' => ! empty($config['is_edit']) ? 'page_edit_sell_return' : 'page_sell_return',
                    'purchase_return' => ! empty($config['is_edit']) ? 'page_edit_purchase_return' : 'page_purchase_return',
                ][$config['mode']] ?? 'dialog_title'] ?? $L['dialog_title'] }}</h4>
            </div>
            <div class="modal-body">
                <div class="lp-head">
                    <div><span class="lp-k">{{ $L['party'] }}</span><span class="lp-v" id="lp_party"></span></div>
                    <div><span class="lp-k">{{ $L['total_amount'] }}</span><span class="lp-v" id="lp_total"></span></div>
                    <div id="lp_paid_wrap">
                        <label class="lp-k" for="lp_paid">{{ $config['mode'] == 'purchase' ? $L['paid_during_purchase'] : ($config['mode'] == 'expense' ? ($L['paid_during_expense'] ?? 'Paid during expense') : ($config['mode'] == 'sell_return' ? ($L['paid_during_return'] ?? 'Paid during return') : ($config['mode'] == 'purchase_return' ? ($L['received_during_return'] ?? 'Received during return') : $L['received_during_sale']))) }}</label>
                        <input type="text" class="form-control input-sm" id="lp_paid">
                    </div>
                    <div id="lp_incoming_wrap" style="display:none"><span class="lp-k">{{ $L['linked_from_other'] }}</span><span class="lp-v" id="lp_incoming"></span></div>
                    <div><span class="lp-k">{{ $L['amount_to_link'] }}</span><span class="lp-v" id="lp_amount_to_link"></span></div>
                    <div style="margin-left:auto">
                        <button type="button" class="btn btn-primary btn-sm" id="lp_auto" title="{{ $L['auto_link_tooltip'] }}"><i class="fa fa-magic"></i> {{ $L['auto_link'] }}</button>
                        <button type="button" class="btn btn-default btn-sm" id="lp_reset" title="{{ $L['reset_tooltip'] }}"><i class="fa fa-undo"></i> {{ $L['reset'] }}</button>
                    </div>
                </div>
                <div class="lp-toolbar">
                    <select class="form-control input-sm" id="lp_type_filter"><option value="">{{ $L['all_transactions'] }}</option></select>
                    <input type="search" class="form-control input-sm" id="lp_search" placeholder="{{ $L['search'] }}">
                </div>
                <div class="lp-grid-wrap">
                    <table class="table table-bordered table-condensed">
                        <thead>
                            <tr>
                                <th style="width:34px"></th>
                                <th>{{ $L['date'] }}</th>
                                <th>{{ $L['type'] }}</th>
                                <th>{{ $L['ref_no'] }}</th>
                                <th class="num">{{ $L['amount'] }}</th>
                                <th class="num">{{ $L['available'] }}</th>
                                <th class="num">{{ $L['linked_amount'] }}</th>
                            </tr>
                        </thead>
                        <tbody id="lp_rows"></tbody>
                    </table>
                </div>
                <div class="lp-note" id="lp_note" style="display:none"></div>
            </div>
            <div class="modal-footer">
                <div class="lp-foot">
                    <div class="lp-rem" id="lp_rem_wrap">{{ $L['remaining_to_link'] }}: <b class="lp-rem-v" id="lp_remaining"></b></div>
                    <div>
                        <button type="button" class="btn btn-default lp-cancel">{{ $L['cancel'] }}</button>
                        <button type="button" class="btn btn-success" id="lp_done">{{ $L['done'] }}</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="lp_history_modal" tabindex="-1" role="dialog" aria-labelledby="lp_history_title">
    <div class="modal-dialog" role="document" style="width:min(760px,96vw)">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="{{ $L['close'] }}"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="lp_history_title">{{ $L['payment_history'] }}</h4>
            </div>
            <div class="modal-body" id="lp_history_body"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" id="lp_history_print"><i class="fa fa-print"></i> {{ $L['print'] ?? 'Print' }}</button>
                <button type="button" class="btn btn-default" data-dismiss="modal">{{ $L['close'] }}</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    if (!window.jQuery) { return; }
    var $ = window.jQuery;
    var cfg = @json($config);
    var L = cfg.lang || {};

    // ---------- money helpers (integer minor units, no float drift) ----------
    var P = parseInt(window.__currency_precision, 10);
    if (isNaN(P) || P < 0 || P > 4) { P = 2; }
    var F = Math.pow(10, P);
    function toMinor(n) { n = parseFloat(n); return isNaN(n) ? 0 : Math.round(n * F); }
    function fromMinor(m) { return m / F; }
    function fmt(m) {
        return typeof window.__currency_trans_from_en === 'function'
            ? window.__currency_trans_from_en(fromMinor(m), false)
            : fromMinor(m).toFixed(P);
    }
    function parseText(s) {
        if (typeof window.__number_uf === 'function') { return window.__number_uf(String(s)); }
        return parseFloat(String(s).replace(/,/g, '')) || 0;
    }
    function readNum($el, pageCurrency) {
        if (!$el || !$el.length) { return 0; }
        return typeof window.__read_number === 'function' ? (window.__read_number($el, !!pageCurrency) || 0) : (parseFloat($el.val()) || 0);
    }
    function writeNum($el, v) {
        if (typeof window.__write_number === 'function') { window.__write_number($el, v); } else { $el.val(v); }
    }
    function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
    function toast(type, msg) {
        if (window.toastr && window.toastr[type]) { window.toastr[type](msg); } else { window.alert(msg); }
    }
    function sum(obj) { var s = 0; for (var k in obj) { if (obj.hasOwnProperty(k)) { s += obj[k]; } } return s; }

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
    // an expense is on the same side as a purchase (we owe the party)
    var isExpense = cfg.mode === 'expense';
    var isPurchase = cfg.mode === 'purchase' || isExpense;
    var pc = isPurchase && !isExpense; // purchase pages read amounts in the purchase currency
    var isPosEdit = cfg.mode === 'pos_edit';
    var isSellReturn = cfg.mode === 'sell_return';
    var isPos = !!cfg.pos;
    var isReturn = isSellReturn || cfg.mode === 'purchase_return';
    // the business pays (purchase, sell return) => "paid" wording; the business receives (sale, purchase return) => "received"
    var paidWord = isPurchase || isSellReturn;
    var $form, contactSel;
    // a Purchase Return made without an invoice picks its supplier on the page
    var isStandalone = !!cfg.standalone;
    if (isExpense) { $form = $('form#add_expense_form'); contactSel = '#contact_id'; }
    else if (isPurchase) { $form = $('form#add_purchase_form'); contactSel = '#supplier_id'; }
    else if (isReturn && isStandalone) { $form = $('form#purchase_return_form'); contactSel = '#supplier_id'; }
    else if (isReturn) { $form = $(isSellReturn ? 'form#sell_return_form' : 'form#purchase_return_form'); contactSel = '#lp_no_contact'; }
    else if (isPosEdit) { $form = $('form#edit_pos_sell_form'); contactSel = '#customer_id'; }
    else if (isPos) { $form = $('form#add_pos_sell_form'); contactSel = '#customer_id'; }
    else { $form = cfg.is_edit ? $('form#edit_sell_form') : $('form#add_sell_form'); contactSel = '#customer_id'; }

    // links[targetId] = minor units; this is what gets posted with the bill
    var state = { links: {}, submitted: false, meta: {}, contactId: cfg.contact_id ? String(cfg.contact_id) : null };
    $.each(cfg.existing_links || {}, function (id, amt) { state.links[String(id)] = toMinor(amt); });
    $.each(cfg.outgoing || [], function (i, r) { state.meta[String(r.id)] = r; });
    var incomingMinor = toMinor(cfg.incoming_total || 0);

    // ---------- hidden fields ----------
    function writeHidden() {
        var $box = $form.find('#lp_hidden');
        if (!$box.length) { $box = $('<div id="lp_hidden" style="display:none"></div>').appendTo($form); }
        var h = '<input type="hidden" name="link_payment[enabled]" value="1">';
        if (cfg.transaction_id) { h += '<input type="hidden" name="link_payment[transaction_id]" value="' + esc(cfg.transaction_id) + '">'; }
        if (state.submitted) {
            h += '<input type="hidden" name="link_payment[submitted]" value="1">';
            var i = 0;
            $.each(state.links, function (id, m) {
                if (m <= 0) { return; }
                h += '<input type="hidden" name="link_payment[links][' + i + '][target_id]" value="' + esc(id) + '">';
                h += '<input type="hidden" name="link_payment[links][' + i + '][amount]" value="' + fromMinor(m).toFixed(P) + '">';
                i++;
            });
        }
        $box.html(h);
    }

    // ---------- keep link payment rows out of editable payment lists (sell edit / POS edit) ----------
    // Payments the party made through Payment In / Out and applied to this sale: they stay in the sale
    // (the form keeps posting them unchanged) but are not shown in the payment section.
    function hidePartyPaymentRows() {
        var ids = $.map(cfg.party_child_ids || [], function (v) { return String(v); });
        if (!ids.length) { return; }
        $form.find('input[name$="[payment_id]"]').each(function () {
            if ($.inArray(String($(this).val()), ids) === -1) { return; }
            var m = this.name.match(/^payment\[([^\]]+)\]\[payment_id\]$/);
            if (!m) { return; }
            var $amt = $form.find('input[name="payment[' + m[1] + '][amount]"]');
            if (!$amt.length) { return; }
            $amt.addClass('lp-party-hidden').removeClass('payment-amount');
            $amt.closest('.payment_row').hide();
        });
        if (typeof window.calculate_balance_due === 'function') { try { window.calculate_balance_due(); } catch (e) {} }
    }
    // The sale edit page always keeps one empty Cash row for a new payment, even when every
    // existing payment is a linked one (those are hidden).
    function ensureCashRow() {
        if ($form.find('input.payment-amount').filter(function () { return $(this).closest('.payment_row').is(':visible'); }).length) { return; }
        var $src = $form.find('input.lp-party-hidden, input.lp-stripped').first().closest('.payment_row');
        if (!$src.length) { return; }
        var max = -1;
        $form.find('input[name^="payment["]').each(function () {
            var m = this.name.match(/^payment\[(\d+)\]/);
            if (m) { max = Math.max(max, parseInt(m[1], 10)); }
        });
        var from = ($src.find('input[name$="[amount]"]').attr('name').match(/^payment\[(\d+)\]/) || [])[1];
        if (typeof from === 'undefined') { return; }
        var to = max + 1;
        var $c = $src.clone(false);
        $c.find('[name]').each(function () {
            this.name = this.name.replace('payment[' + from + ']', 'payment[' + to + ']');
        });
        $c.find('[id]').each(function () { this.id = this.id.replace(new RegExp('_' + from + '$'), '_' + to); });
        $c.find('.payment_row_index').val(to);
        var $a = $c.find('input[name$="[amount]"]');
        $a.removeClass('lp-party-hidden lp-stripped').addClass('payment-amount').prop('readonly', false);
        writeNum($a, 0);
        $c.find('textarea[name$="[note]"]').val('');
        var $m = $c.find('select[name$="[method]"]');
        if ($m.find('option[value="cash"]').length) { $m.val('cash'); }
        $c.show().insertAfter($src);
    }
    function stripLinkPaymentRows() {
        hidePartyPaymentRows();
        var ids = $.map(cfg.link_payment_ids || [], function (v) { return String(v); });
        if (!ids.length) { return; }
        var stripped = [];
        $form.find('input[name$="[payment_id]"]').each(function () {
            if ($.inArray(String($(this).val()), ids) === -1) { return; }
            var m = this.name.match(/^payment\[([^\]]+)\]\[payment_id\]$/);
            if (!m) { return; }
            var $amt = $form.find('input[name="payment[' + m[1] + '][amount]"]');
            $(this).remove();
            if ($amt.length) {
                $amt.prop('readonly', false);
                writeNum($amt, 0);
                stripped.push($amt);
            }
        });
        if (!stripped.length) { return; }
        var strippedEls = $.map(stripped, function ($a) { return $a[0]; });
        var others = $form.find('input.payment-amount').filter(function () { return $.inArray(this, strippedEls) === -1; });
        $.each(stripped, function (i, $amt) {
            var $row = $amt.closest('.payment_row');
            if (i === 0 && !others.length) {
                // keep one empty row so a new payment can still be entered
                var $method = $row.find('select.payment_types_dropdown');
                if ($method.find('option[value="cash"]').length) { $method.val('cash').trigger('change'); }
                // the row only carried the link payment: do not leave its "Linked payment: ..." note behind
                var $note = $row.find('textarea[name$="[note]"]');
                if (/^\s*Linked payment:/i.test(String($note.val() || ''))) { $note.val(''); }
                return;
            }
            $amt.addClass('lp-stripped').removeClass('payment-amount');
            $row.hide();
        });
        $.each(stripped, function (i, $amt) { $amt.trigger('change'); });
        if (typeof window.calculate_balance_due === 'function') { try { window.calculate_balance_due(); } catch (e) {} }
    }

    // ---------- form readers ----------
    // edit pages: the "Add payment" box shows (and sets) everything paid on the bill itself
    var cashIsTotal = !!cfg.is_edit;
    function ownPaidMinor() {
        var box = toMinor(readNum($('#lp_cash_amount'), pc));
        return cashIsTotal ? box : toMinor(cfg.non_link_paid || 0) + box;
    }
    function paymentInputs() { return $form.find('input.payment-amount').not('.lp-helper'); }
    function getTotalMinor() {
        if (isReturn && isStandalone) { return toMinor(parseFloat($('input#total_amount').val()) || 0); }
        if (isReturn) {
            // "Return Total" shown on the page (already includes discount and tax)
            var t = String($('#net_return').text()).replace(/[^0-9.,\-]/g, '');
            return toMinor(parseText(t));
        }
        if (isExpense) { return toMinor(readNum($('input#final_total'))); }
        if (isPurchase) {
            var ex = parseFloat($('#exchange_rate').val());
            if (!(ex > 0)) { ex = 1; }
            return toMinor(readNum($('#grand_total_hidden'), true) * ex);
        }
        return toMinor(readNum($('#final_total_input')));
    }
    function getPaidMinor() {
        if (isReturn) { return ownPaidMinor(); }
        if (isPurchase && cfg.is_edit) { return ownPaidMinor(); }
        var s = 0;
        paymentInputs().each(function () { s += toMinor(readNum($(this), pc)); });
        if (!isPurchase) { var $cr = $form.find('#change_return'); if ($cr.length) { s -= toMinor(readNum($cr)); } }
        return Math.max(0, s);
    }
    // what was typed as payments (change return does not hide an overpayment)
    function grossPaidMinor() {
        if (isReturn) { return ownPaidMinor(); }
        if (isPurchase && cfg.is_edit) { return ownPaidMinor(); }
        var s = 0;
        paymentInputs().each(function () { var m = toMinor(readNum($(this), pc)); if (m > 0) { s += m; } });
        return s;
    }
    function hasNegativePayment() {
        var neg = false;
        paymentInputs().add($('#lp_cash_amount')).each(function () { if (toMinor(readNum($(this), pc)) < 0) { neg = true; } });
        return neg;
    }
    function editablePaidInput() {
        if (isReturn || (isPurchase && cfg.is_edit)) { return null; }
        var $i = paymentInputs().filter(function () { return !$(this).prop('readonly'); });
        return $i.length === 1 ? $i : null;
    }
    function contactId() {
        if (isReturn && !isStandalone) { return cfg.contact_id ? String(cfg.contact_id) : null; }
        var v = $(contactSel).val(); return v ? String(v) : null;
    }
    function contactName() {
        if (isReturn && !isStandalone) { return cfg.contact_name || ''; }
        var $s = $(contactSel);
        var d = $s.data('select2') ? $s.select2('data') : null;
        if (d && d[0] && d[0].text) { return d[0].text; }
        return $s.find('option:selected').text() || cfg.contact_name || '';
    }
    function saleIsFinal() { var $s = $form.find('[name="status"]'); return isPurchase || isReturn || !$s.length || $s.val() === 'final'; }

    // POS edit (isPosEdit) runs through the same path as the other edit pages:
    // the link rows are stripped from the payment list and the dialog is available.

    // ---------- party lock ----------
    function hasLinks() { return sum(state.links) > 0 || incomingMinor > 0; }
    function refreshLock() {
        var $c = $(contactSel).next('.select2');
        if (hasLinks()) { $c.addClass('lp-locked').attr('title', L.party_locked); }
        else { $c.removeClass('lp-locked').removeAttr('title'); }
    }

    // ---------- purchase edit: "Add payment" box (cash received / paid) ----------
    function buildCashBox() {
        var types = cfg.payment_types || {cash: 'Cash'};
        var opts = '';
        $.each(types, function (k, v) { opts += '<option value="' + esc(k) + '"' + (k === 'cash' ? ' selected' : '') + '>' + esc(v) + '</option>'; });
        var $box = $('<div class="box box-solid lp-cash-box" style="margin-bottom:10px;clear:both"><div class="box-header with-border"><h3 class="box-title">' + esc(L.add_payment || 'Add payment') + '</h3>' +
            (!cashIsTotal && cfg.non_link_paid > 0 ? ' <small class="text-muted" style="margin-left:8px">' + esc(L.already_paid || 'Already paid') + ': ' + fmt(toMinor(cfg.non_link_paid)) + '</small>' : '') +
            '</div><div class="box-body"><div class="row">' +
            '<div class="col-sm-4"><label>' + esc(L.amount) + '</label><input type="text" class="form-control input_number" id="lp_cash_amount" name="lp_cash[amount]" value="' + (cashIsTotal ? fmt(toMinor(cfg.non_link_paid || 0)) : '0.00') + '" autocomplete="off">' + (cashIsTotal ? '<input type="hidden" name="lp_cash[total]" value="1">' : '') + '</div>' +
            '<div class="col-sm-4"><label>' + esc(L.payment_method || 'Payment Method') + '</label><select class="form-control" id="lp_cash_method" name="lp_cash[method]">' + opts + '</select></div>' +
            '<div class="col-sm-4"><label>' + esc(L.paid_on || 'Paid on') + '</label><input type="text" class="form-control" id="lp_cash_date" name="lp_cash[paid_on]" autocomplete="off"></div>' +
            '</div><div class="row" style="margin-top:8px"><div class="col-sm-12"><label>' + esc(L.cash_note_label || 'Payment note') + '</label><textarea class="form-control" rows="2" name="lp_cash[note]"></textarea></div></div></div></div>');
        var $btn = isStandalone ? $('#submit_purchase_return_form') : ((isReturn || isExpense) ? $form.find('button[type="submit"]').last() : $('#submit_purchase_form')), $anchor = $btn.closest('.row');
        // a submit button in a floated column with no .row around it (Edit Expense): put the box before that column
        if (!$anchor.length) { $anchor = $btn.closest('[class*="col-"]'); }
        if ($anchor.length) { $box.insertBefore($anchor); } else { $form.append($box); }
        try {
            if (window.moment && window.moment_date_format) {
                var fm = window.moment_date_format + ' ' + (window.moment_time_format || 'HH:mm');
                $('#lp_cash_date').val(window.moment().format(fm));
                if ($.fn.datetimepicker) { $('#lp_cash_date').datetimepicker({format: fm, ignoreReadonly: true}); }
            }
        } catch (e) {}
    }

    // ---------- summary bar ----------
    var $bar;
    function buildBar() {
        $bar = $('<div class="lp-bar">' +
            '<button type="button" class="btn btn-success" id="lp_open" data-toggle="tooltip" title="' + esc(L.link_payment_tooltip) + '"><i class="fa fa-link"></i> ' + esc(String(L.link_payment).toUpperCase()) + '</button>' +
            '<button type="button" class="btn btn-default" id="lp_history" style="display:none"><i class="fa fa-history"></i> ' + esc(String(L.payment_history).toUpperCase()) + '</button>' +
            '<span class="lp-summary" id="lp_summary"></span></div>');
        if (isPos) {
            var $sec = $('.pos-footer-secondary').first();
            $bar.css({margin: 0, display: 'flex', alignItems: 'center', gap: '8px'});
            if ($sec.length) { $bar.prependTo($sec); } else { $form.append($bar); }
            return;
        }
        var $btn = isExpense ? $form.find('button[type="submit"]').last() : (isPurchase ? $('#submit_purchase_form') : (isReturn ? (isStandalone ? $('#submit_purchase_return_form') : $form.find('button[type="submit"]').last()) : $('#submit-sell')));
        var $anchor = $btn.closest('.row');
        if ($anchor.length) { $bar.insertBefore($anchor); } else if ($btn.length) { $bar.insertBefore($btn); } else { $form.append($bar); }
    }
    // Link Payment is only offered while an amount is still due (unpaid / partly paid).
    // Stays visible when links already exist so they can still be edited.
    function refreshVisibility() {
        // POS: the payment box is pre-filled with the total, so offer the button as soon as there is a total
        var show = hasLinks() || (getTotalMinor() - getPaidMinor() > 0) || (isPos && getTotalMinor() > 0);
        if (!show && $('#lp_modal').hasClass('in')) { show = true; }
        $('#lp_open').toggle(show);
    }
    // POS: the linked amount counts as paid for the POS' own balance / change return / express checkout
    function syncPosHelper() {
        if (!isPos) { return; }
        var $div = $('#payment_rows_div');
        if (!$div.length) { return; }
        var $h = $div.find('input.lp-helper');
        if (!$h.length) { $h = $('<input type="text" class="payment-amount lp-helper" style="display:none" tabindex="-1" autocomplete="off">').appendTo($div); }
        var m = sum(state.links) + incomingMinor;
        var before = $h.data('lpm');
        if (before === m) { return; }
        $h.data('lpm', m);
        writeNum($h, fromMinor(m));
        if (typeof window.calculate_balance_due === 'function') { try { window.calculate_balance_due(); } catch (e) {} }
    }
    function refreshSummary() {
        syncPosHelper();
        refreshVisibility();
        var linked = sum(state.links);
        var any = linked > 0 || incomingMinor > 0;
        $('#lp_history').toggle(any);
        if (!any) { $('#lp_summary').html(''); return; }
        var total = getTotalMinor(), paid = getPaidMinor();
        var allPaid = paid + linked + incomingMinor;
        var html = '<b>' + esc(L.linked_amount) + ':</b> ' + fmt(linked + incomingMinor) +
            ' <i class="fa fa-info-circle text-info" title="' + esc(L.history_linked_here) + ': ' + fmt(linked) + (incomingMinor ? ' | ' + esc(L.history_linked_other) + ': ' + fmt(incomingMinor) : '') + '"></i>' +
            ' &nbsp;|&nbsp; <b>' + esc(paidWord ? L.total_paid : L.total_received) + ':</b> ' + fmt(allPaid) +
            ' &nbsp;|&nbsp; <b>' + esc(L.balance) + ':</b> <span class="' + (total - allPaid < 0 ? 'text-danger' : '') + '">' + fmt(total - allPaid) + '</span>';
        if (state.submitted) { html += ' <small class="text-muted">(' + esc(L.unsaved_note) + ')</small>'; }
        $('#lp_summary').html(html);
    }

    // ---------- dialog ----------
    var ds = null; // dialog draft

    function rowById(id) { for (var i = 0; i < ds.rows.length; i++) { if (ds.rows[i].id === id) { return ds.rows[i]; } } return null; }
    function amountToLink() { return ds.total - ds.paid - incomingMinor; }
    function remaining() { return amountToLink() - sum(ds.linked); }

    function openDialog() {
        var cid = contactId();
        if (!cid) { toast('warning', L.select_party_first); return; }
        if (state.contactId && state.contactId !== cid && sum(state.links) > 0) {
            state.links = {}; state.submitted = true; writeHidden();
        }
        var $rows = $('#lp_rows').html('<tr><td colspan="7" class="text-center text-muted">' + esc(L.loading) + '</td></tr>');
        var $paidEl = editablePaidInput();
        ds = { rows: [], linked: {}, total: getTotalMinor(), paid: getPaidMinor(), paidEl: $paidEl, paidChanged: false };
        // New sale: Ultimate POS pre-fills the payment with the full total; start linking from 0 received instead.
        if (!isPurchase && !cfg.is_edit && $paidEl && sum(state.links) === 0 && ds.paid === ds.total && ds.total > 0) {
            ds.paid = 0; ds.paidChanged = true;
        }
        $('#lp_party').text(contactName());
        // returns: what is paid / received on the return page (earlier payments + the Add payment box), read only
        $('#lp_paid_wrap').show();
        $('#lp_paid').val(fmt(ds.paid)).prop('readonly', !$paidEl);
        $('#lp_incoming_wrap').toggle(incomingMinor > 0);
        $('#lp_incoming').text(fmt(incomingMinor));
        $('#lp_search').val('');
        $('#lp_type_filter').val('');
        $('#lp_note').toggle(!saleIsFinal()).text(L.sale_not_final);
        if (ds.total <= 0) { $('#lp_note').show().text(L.enter_total_first); }
        refreshDialog();
        $('#lp_modal').modal({ backdrop: 'static', keyboard: false });

        $.ajax({
            url: cfg.linkable_url,
            dataType: 'json',
            data: { bill_type: isReturn ? cfg.mode : (isExpense ? 'expense' : (isPurchase ? 'purchase' : 'sell')), contact_id: cid, transaction_id: cfg.transaction_id || '', parent_id: isReturn && cfg.parent_id ? cfg.parent_id : '' },
            success: function (res) {
                ds.rows = $.map(res.rows || [], function (r) {
                    var row = { id: String(r.id), date: r.date || '', dateDisplay: r.date_display, type: r.type, typeLabel: r.type_label, ref: r.ref_no, total: toMinor(r.total), avail: toMinor(r.available), ctx: r.context === true, ctxAmt: toMinor(r.linked || 0) };
                    state.meta[row.id] = { id: r.id, date_display: r.date_display, type_label: r.type_label, ref_no: r.ref_no };
                    return row;
                });
                if (state.contactId === cid || !state.contactId) {
                    $.each(state.links, function (id, m) { var r = rowById(id); if (r && !r.ctx && m > 0) { ds.linked[id] = Math.min(m, r.avail); } });
                }
                // fixed Vyapar-style list, then any other type that is in the rows
                var base = (isPurchase || isSellReturn) ? LP_TYPES_RECEIVABLE : LP_TYPES_PAYABLE;
                var $f = $('#lp_type_filter').find('option:not(:first)').remove().end();
                var seenType = {};
                $.each(base, function (i, b) { seenType[b[0]] = true; $f.append($('<option>').val(b[0]).text(b[1])); });
                $.each(ds.rows, function (i, r) { if (!seenType[r.typeLabel]) { seenType[r.typeLabel] = true; $f.append($('<option>').val(r.typeLabel).text(r.typeLabel)); } });
                // links worth more than the bill now (e.g. total reduced): trim newest first, never negative
                if (remaining() < 0) {
                    var ids = $.map(ds.linked, function (m, id) { return id; });
                    ids.sort(function (a, b) { var ra = rowById(a), rb = rowById(b); return (ra.date < rb.date ? 1 : (ra.date > rb.date ? -1 : 0)); });
                    $.each(ids, function (i, id) {
                        var over = -remaining();
                        if (over <= 0) { return false; }
                        var cut = Math.min(over, ds.linked[id]);
                        ds.linked[id] -= cut;
                        if (ds.linked[id] <= 0) { delete ds.linked[id]; }
                    });
                    toast('warning', L.links_trimmed || 'Linked amounts were more than the amount to link, so they were reduced to fit.');
                }
                ds.sortOnRender = true;
                renderRows();
            },
            error: function () { $rows.html('<tr><td colspan="7" class="text-center text-danger">Error</td></tr>'); }
        });
    }

    function renderRows() {
        var $tb = $('#lp_rows').empty();
        if (!ds.rows.length) { $tb.html('<tr><td colspan="7" class="text-center text-muted">' + esc(L.no_rows) + '</td></tr>'); refreshDialog(); return; }
        $.each(ds.rows, function (i, r) {
            var m = r.ctx ? r.ctxAmt : (ds.linked[r.id] || 0);
            $tb.append(
                '<tr data-id="' + esc(r.id) + '" data-idx="' + i + '" data-type="' + esc(r.type) + '" class="' + (m > 0 ? 'lp-on' : '') + '">' +
                '<td class="text-center"><input type="checkbox" class="lp-chk"' + (m > 0 ? ' checked' : '') + (r.ctx ? ' disabled' : '') + '></td>' +
                '<td>' + esc(r.dateDisplay) + '</td>' +
                '<td>' + esc(r.typeLabel) + '</td>' +
                '<td>' + esc(r.ref) + '</td>' +
                '<td class="num">' + fmt(r.total) + '</td>' +
                '<td class="num lp-avail">' + fmt(r.avail - m) + '</td>' +
                '<td class="num"><input type="text" inputmode="decimal" autocomplete="off" class="form-control input-sm lp-linked" value="' + (m > 0 ? fmt(m) : '') + '"' + (r.ctx ? ' readonly' : '') + '></td>' +
                '</tr>');
        });
        if (ds.sortOnRender) { ds.sortOnRender = false; reorderRows(); }
        applyFilter();
        refreshDialog();
    }

    // unselected rows first (original order), selected rows last
    var reorderTimer = null;
    function reorderRows() {
        var $tb = $('#lp_rows');
        var active = document.activeElement;
        var trs = $tb.children('tr[data-id]').get();
        trs.sort(function (a, b) {
            var sa = $(a).hasClass('lp-on') ? 1 : 0, sb = $(b).hasClass('lp-on') ? 1 : 0;
            if (sa !== sb) { return sa - sb; }
            return parseInt($(a).attr('data-idx'), 10) - parseInt($(b).attr('data-idx'), 10);
        });
        $.each(trs, function (i, tr) { $tb.append(tr); });
        if (active && $.contains($tb[0], active) && document.activeElement !== active) { active.focus(); }
    }
    function reorderSoon() {
        clearTimeout(reorderTimer);
        reorderTimer = setTimeout(reorderRows, 300);
    }

    function refreshRow(id) {
        var r = rowById(id); if (!r || r.ctx) { return; }
        var m = ds.linked[id] || 0;
        var $tr = $('#lp_rows tr[data-id="' + id + '"]');
        $tr.toggleClass('lp-on', m > 0);
        $tr.find('.lp-chk').prop('checked', m > 0);
        $tr.find('.lp-avail').text(fmt(r.avail - m));
    }
    function writeRowInput(id) {
        var cr = rowById(id); if (cr && cr.ctx) { return; }
        var m = ds.linked[id] || 0;
        $('#lp_rows tr[data-id="' + id + '"] .lp-linked').val(m > 0 ? fmt(m) : '');
    }

    function refreshDialog() {
        $('#lp_total').text(fmt(ds.total));
        $('#lp_amount_to_link').text(fmt(amountToLink()));
        var rem = remaining();
        $('#lp_remaining').text(fmt(rem));
        $('#lp_rem_wrap').toggleClass('lp-neg', rem < 0);
        $('#lp_auto').toggle(rem > 0);
        // fully allocated: rows that are not ticked cannot be selected
        $('#lp_rows tr[data-id]').each(function () {
            var r = rowById($(this).data('id').toString());
            if (!r || r.ctx) { return; }
            var off = rem <= 0 && !(ds.linked[r.id] > 0);
            $(this).find('.lp-chk, .lp-linked').prop('disabled', off);
            $(this).toggleClass('lp-off', off);
        });
    }

    function applyFilter() {
        var t = $('#lp_type_filter').val();
        var q = $.trim($('#lp_search').val()).toLowerCase();
        $('#lp_rows tr[data-id]').each(function () {
            var r = rowById($(this).data('id').toString());
            var ok = (!t || r.typeLabel === t) && (!q || (r.ref + ' ' + r.typeLabel + ' ' + r.dateDisplay).toLowerCase().indexOf(q) !== -1);
            $(this).toggle(ok);
        });
    }

    function autoLink() {
        ds.linked = {};
        var rem = amountToLink();
        var sorted = ds.rows.slice().sort(function (a, b) {
            // unused payments (one row per Payment In / Out) are used last, after real transactions
            if ((a.type === 'unused_balance') !== (b.type === 'unused_balance')) { return a.type === 'unused_balance' ? 1 : -1; }
            if (a.date !== b.date) { return a.date < b.date ? -1 : 1; }
            return parseInt(String(a.id).replace(/\D/g, ''), 10) - parseInt(String(b.id).replace(/\D/g, ''), 10);
        });
        $.each(sorted, function (i, r) {
            if (r.ctx) { return; }
            var amt = Math.min(r.avail, Math.max(rem, 0));
            if (amt > 0) { ds.linked[r.id] = amt; rem -= amt; }
        });
        renderRows();
    }

    function done() {
        if (remaining() < 0) { toast('error', L.paid_more_than_total); return; }
        var links = {};
        $.each(ds.linked, function (id, m) { if (m > 0) { links[id] = m; } });
        state.links = links;
        state.submitted = true;
        state.contactId = contactId();
        if (ds.paidEl && ds.paidChanged) {
            writeNum(ds.paidEl, fromMinor(ds.paid));
            ds.paidEl.trigger('change').trigger('keyup');
        }
        writeHidden();
        refreshLock();
        refreshSummary();
        $('#lp_modal').modal('hide');
    }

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

    function bindDialog() {
        var $m = $('#lp_modal');
        $m.on('change', '.lp-chk', function () {
            var id = $(this).closest('tr').data('id').toString();
            var r = rowById(id);
            if (this.checked) {
                delete ds.linked[id];
                var rem = remaining();
                var amt = rem > 0 ? Math.min(r.avail, rem) : 0;
                if (amt > 0) { ds.linked[id] = amt; } else { this.checked = false; toast('warning', (L.nothing_left_to_link || 'Full amount is already linked. Nothing left to link.')); }
            } else {
                delete ds.linked[id];
            }
            writeRowInput(id); refreshRow(id); refreshDialog();
        });
        $m.on('focus', '.lp-linked, #lp_paid', function () { var el = this; setTimeout(function () { el.select(); }, 0); });
        $m.on('keydown', '.lp-linked', lpNumKey);
        // the return / purchase / expense "Add payment" amount: shown with decimals once the box is left
        $(document).on('blur', '#lp_cash_amount', function () {
            var $in = $(this);
            if ($.trim($in.val()) === '') { return; }
            writeNum($in, readNum($in, pc));
        });
        $m.on('input', '.lp-linked', function () {
            lpNumOnly(this);
            var id = $(this).closest('tr').data('id').toString();
            var r = rowById(id);
            var m = Math.max(0, toMinor(parseText($(this).val())));
            var cap = Math.max(0, Math.min(r.avail, remaining() + (ds.linked[id] || 0)));
            if (m > cap) { m = cap; ds.linked[id] = m; writeRowInput(id); }
            if (m > 0) { ds.linked[id] = m; } else { delete ds.linked[id]; }
            refreshRow(id); refreshDialog();
        });
        $m.on('blur change', '.lp-linked', function () {
            var id = $(this).closest('tr').data('id').toString();
            var r = rowById(id);
            var cap = Math.max(0, Math.min(r.avail, remaining() + (ds.linked[id] || 0)));
            var m = Math.min(Math.max(0, toMinor(parseText($(this).val()))), cap);
            if (m > 0) { ds.linked[id] = m; } else { delete ds.linked[id]; }
            writeRowInput(id); refreshRow(id); refreshDialog();
        });
        $m.on('input', '#lp_paid', function () {
            if (!ds.paidEl) { return; }
            ds.paid = Math.max(0, toMinor(parseText($(this).val())));
            // never more than what is left after the links (remaining cannot go negative)
            ds.paid = Math.min(ds.paid, Math.max(0, ds.total - incomingMinor - sum(ds.linked)));
            ds.paidChanged = true;
            refreshDialog();
        });
        $m.on('blur', '#lp_paid', function () { $(this).val(fmt(ds.paid)); });
        $('#lp_auto').on('click', autoLink);
        $('#lp_reset').on('click', function () { ds.linked = {}; renderRows(); });
        $('#lp_type_filter').on('change', applyFilter);
        $('#lp_search').on('input', applyFilter);
        $('#lp_done').on('click', done);
        $m.on('click', '.lp-cancel', function () { $m.modal('hide'); });
        $m.on('keydown', '.lp-linked', function (e) { if (e.which === 13) { e.preventDefault(); $(this).trigger('blur'); } });
    }

    // ---------- payment history ----------
    function showHistory() {
        var th = function (t, num) { return '<th' + (num ? ' class="num"' : '') + '>' + esc(t) + '</th>'; };
        var td = function (t, num) { return '<td' + (num ? ' class="num"' : '') + '>' + t + '</td>'; };
        var h = '<table class="table table-bordered table-condensed"><thead><tr>' + th(L.transaction_date) + th(L.ref_no) +
            th(L.transaction_type) + th(L.amount, true) + '</tr></thead><tbody>';
        var total = 0;
        // payments entered on the bill itself
        var payLabel = L.history_payment || 'Payment';
        if (isReturn || (isPurchase && cfg.is_edit)) {
            var np = cashIsTotal ? 0 : toMinor(cfg.non_link_paid || 0);
            if (np > 0) { total += np; h += '<tr>' + td('') + td('-') + td(esc(payLabel)) + td(fmt(np), true) + '</tr>'; }
            var nc = toMinor(readNum($('#lp_cash_amount'), pc));
            if (nc > 0) { total += nc; h += '<tr>' + td(esc($('#lp_cash_date').val())) + td('-') + td(esc($.trim($('#lp_cash_method option:selected').text()) || payLabel)) + td(fmt(nc), true) + '</tr>'; }
        } else {
            paymentInputs().each(function () {
                var m = toMinor(readNum($(this), pc));
                if (m <= 0) { return; }
                var $row = $(this).closest('.payment_row');
                var date = String($row.find('input[name$="[paid_on]"]').val() || '');
                var $sel = $row.find('select[name$="[method]"]');
                var method = $sel.length ? $sel.find('option:selected').text() : String($row.find('input[name$="[method]"]').val() || '');
                total += m;
                h += '<tr>' + td(esc(date)) + td('-') + td(esc($.trim(method) || payLabel)) + td(fmt(m), true) + '</tr>';
            });
            if (!isPurchase) {
                var $cr = $form.find('#change_return');
                var cr = $cr.length ? toMinor(readNum($cr)) : 0;
                if (cr > 0) { total -= cr; h += '<tr>' + td('') + td('-') + td(esc(L.change_return || 'Change Return')) + td('-' + fmt(cr), true) + '</tr>'; }
            }
        }
        // links made from this bill
        $.each(state.links, function (id, m) {
            if (m <= 0) { return; }
            var r = state.meta[id] || {};
            total += m;
            h += '<tr>' + td(esc(r.date_display)) + td(esc(r.ref_no)) + td(esc(r.type_label)) + td(fmt(m), true) + '</tr>';
        });
        $.each(cfg.incoming || [], function (i, r) {
            var m = toMinor(r.amount);
            total += m;
            h += '<tr>' + td(esc(r.date_display)) + td(esc(r.ref_no)) + td(esc(r.type_label) +
                ' <small class="text-muted">(' + esc(L.history_linked_other) + ')</small>') + td(fmt(m), true) + '</tr>';
        });
        h += '</tbody><tfoot><tr><th colspan="3" class="num">' + esc(L.total) + '</th><th class="num">' + fmt(total) + '</th></tr></tfoot></table>';
        if (state.submitted) { h += '<p class="text-muted"><small>' + esc(L.unsaved_note) + '</small></p>'; }
        $('#lp_history_body').html(h);
        $('#lp_history_modal').modal('show');
    }

    // ---------- submit guard ----------
    function bindSubmitGuard() {
        if (isReturn) {
            // the sell return page saves through its own validate/ajax handler, so stop it at the Save button
            $form.find('button[type="submit"]').on('click', function (e) {
                var linked = sum(state.links);
                if (linked > 0 && getTotalMinor() - getPaidMinor() - incomingMinor - linked < 0) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    toast('error', L.err_paid_more_than_total);
                    return false;
                }
            });
        }
        $form.on('submit', function (e) {
            var linked = sum(state.links);
            var stop = function (msg) {
                e.preventDefault();
                e.stopImmediatePropagation();
                toast('error', msg);
                $('#submit_purchase_form, #submit-sell, #save-and-print').prop('disabled', false).removeAttr('disabled');
                return false;
            };
            if (saleIsFinal()) {
                if (hasNegativePayment()) { return stop(L.err_negative_payment); }
                // POS edit already carries the change return as its own payment, so its gross
                // total sits above the invoice total: net that out before comparing.
                var paid = isPosEdit ? getPaidMinor() : grossPaidMinor();
                if (paid + incomingMinor + linked > getTotalMinor()) {
                    return stop(linked > 0 ? L.err_paid_more_than_total : L.err_overpaid);
                }
            }
            if (linked <= 0) { return; }
            if (getTotalMinor() - getPaidMinor() - incomingMinor - linked < 0) {
                return stop(L.err_paid_more_than_total);
            }
            if (!saleIsFinal()) { toast('warning', L.sale_not_final); }
        });
    }

    $(function () {
        if (!$form.length) { return; }
        // POS edit keeps its own payment rows as they are: only the link rows are taken out.
        if (cfg.is_edit && !isPurchase && !isReturn) { stripLinkPaymentRows(); if (!isPosEdit) { ensureCashRow(); } }
        $('#lp_modal, #lp_history_modal').appendTo('body');
        if ((isPurchase && cfg.is_edit) || isReturn) { buildCashBox(); }
        if (isPurchase && cfg.is_edit && cfg.status_locked) {
            // Received is permanent: the other statuses can not be picked
            var $st = $('#status');
            $st.find('option').not(':selected').prop('disabled', true);
            if ($st.hasClass('select2')) { try { $st.trigger('change.select2'); } catch (e) {} }
            $st.closest('.form-group').append('<p class="text-muted" style="margin-top:4px">' + esc(L.received_locked) + '</p>');
        }
        buildBar();
        bindDialog();
        bindSubmitGuard();
        // Until something is actually linked the POS edit form must post exactly like the
        // core page does: link_payment[enabled]=1 makes the module run its payment checks.
        if (isPosEdit && !(cfg.link_payment_ids || []).length && !(cfg.party_child_ids || []).length) {
            $form.find('#lp_hidden').remove();
        } else {
            writeHidden();
        }
        $('#lp_open').on('click', openDialog);
        $('#lp_history').on('click', showHistory);
        $(document).on('click', '#lp_history_print', function () {
            var w = window.open('', '_blank', 'width=800,height=600');
            if (!w) { return; }
            var title = String($('#lp_history_title').text());
            w.document.write('<!doctype html><html><head><meta charset="utf-8"><title>' + esc(title) + '</title><style>' +
                'body{font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#111;margin:20px}h3{margin:0 0 12px}' +
                'table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:5px 8px;text-align:left}' +
                'th.num,td.num{text-align:right}tfoot th{background:#f3f3f3}.text-muted{color:#666}</style></head><body><h3>' + esc(title) + '</h3>' +
                $('#lp_history_body').html() + '</body></html>');
            w.document.close();
            w.focus();
            setTimeout(function () { w.print(); }, 250);
        });
        if (!isPurchase && !isReturn && !cfg.is_edit) {
            // pos.js re-fills the first payment with the full total after every recalculation
            $(document).on('invoice_total_calculated', function () {
                var linked = sum(state.links);
                var $p = paymentInputs().first();
                if (linked <= 0 || !$p.length) { return; }
                var want = Math.max(0, getTotalMinor() - incomingMinor - linked);
                if (toMinor(readNum($p)) > want) { writeNum($p, fromMinor(want)); }
            });
        }
        $(contactSel).on('select2:opening', function (e) {
            if (hasLinks()) { e.preventDefault(); toast('warning', L.party_locked); }
        });
        if ($.fn.tooltip) { $('#lp_open').tooltip(); }
        $form.on('input change keyup', '#lp_cash_amount, input.payment-amount, #change_return, input.return_qty, #discount_amount, #discount_type', refreshVisibility);
        $(document).on('invoice_total_calculated', refreshVisibility);
        // Purchase Return without an invoice: the total is a hidden field set by script, check it after any change
        if (isStandalone) {
            $form.on('input change keyup click', function () { setTimeout(refreshVisibility, 60); });
            $(contactSel).on('change', function () { setTimeout(function () { refreshVisibility(); refreshSummary(); }, 60); });
        }
        refreshLock();
        refreshSummary();
        if (isPos) {
            // the sale was saved and the POS form was cleared: start again without links
            $form.on('reset', function () {
                state.links = {}; state.submitted = false; incomingMinor = 0; state.contactId = null;
                writeHidden(); refreshSummary(); refreshLock();
            });
            // Finalize / express checkout buttons save through the POS' own handler: stop an overpayment there
            document.addEventListener('click', function (e) {
                var b = e.target && e.target.closest ? e.target.closest('#pos-save, #pos-save-card, button.pos-express-finalize') : null;
                if (!b || !saleIsFinal()) { return; }
                if ($(b).data('pay_method') === 'suspend') { return; }
                var linked = sum(state.links), msg = null;
                var paid = isPosEdit ? getPaidMinor() : grossPaidMinor();
                if (hasNegativePayment()) { msg = L.err_negative_payment; }
                else if (paid + incomingMinor + linked > getTotalMinor()) { msg = linked > 0 ? L.err_paid_more_than_total : L.err_overpaid; }
                if (msg) { e.preventDefault(); e.stopImmediatePropagation(); toast('error', msg); }
            }, true);
        }
        setInterval(function () { refreshSummary(); refreshLock(); }, 1000);
        if (cfg.auto_open) {
            // wait until the page has worked out its total, then open the dialog
            var tries = 0, wait = setInterval(function () {
                tries++;
                if (getTotalMinor() > 0 || tries > 25) {
                    clearInterval(wait);
                    $('#lp_open').trigger('click');
                }
            }, 200);
        }
    });
})();
</script>
