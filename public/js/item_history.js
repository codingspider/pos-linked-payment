/*
 * Previous history of an item under its price box (add / edit sale, POS, purchase). View only.
 * Sale: last 5 sales of the item to the selected party. Purchase: last 5 purchases of the item.
 * Opens when the price box gets focus and right after a row is added; closes on click outside / Esc.
 */
(function () {
    if (!window.jQuery || !window.ITEM_HISTORY_CFG) { return; }
    var $ = window.jQuery, cfg = window.ITEM_HISTORY_CFG, L = cfg.lang || {};
    var isSell = cfg.type === 'sell', isExpense = cfg.type === 'expense';
    var PRICE = isExpense ? 'input.el-rate' : (isSell ? 'input.pos_unit_price, input.pos_unit_price_inc_tax' : 'input.purchase_unit_cost_without_discount');
    // expense: each row has its own category / sub category
    var CAT = 'select.el-cat', SUB = 'select.el-sub';
    function rowCat($input) { return String($input.closest('tr').find(CAT).val() || ''); }
    function rowSub($input) { return String($input.closest('tr').find(SUB).val() || ''); }
    var TABLE = isSell ? '#pos_table' : '#purchase_entry_table';
    var cache = {};
    var $box = null, $for = null;

    function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
    function party() { return isSell ? String($('#customer_id').val() || '') : ''; }
    // expense: the history is by category (and sub category when chosen)
    function expenseKey($input) { return rowCat($input) + '|' + rowSub($input); }
    function variationOf($input) {
        if (isExpense) { return 'expense'; }
        var $tr = $input.closest('tr');
        var $v = isSell ? $tr.find('input.row_variation_id') : $tr.find('input[name$="[variation_id]"]');
        return String($v.first().val() || '');
    }

    function ensureBox() {
        if ($box) { return $box; }
        $box = $('<div id="item_history_box" style="position:absolute;z-index:3000;display:none;background:#fff;border:1px solid #cbd5e1;' +
            'border-radius:6px;box-shadow:0 8px 24px rgba(0,0,0,.15);min-width:320px;max-width:560px;font-size:12px"></div>').appendTo('body');
        $box.on('mousedown', function (e) { e.stopPropagation(); });
        return $box;
    }
    function place() {
        if (!$box || !$for || !$for.length || !$for.is(':visible')) { hide(); return; }
        var o = $for.offset();
        var left = Math.max(4, Math.min(o.left, $(window).width() - $box.outerWidth() - 8));
        $box.css({ top: o.top + $for.outerHeight() + 2, left: left });
    }
    function hide() { if ($box) { $box.hide(); } $for = null; }

    function render(d) {
        var title = isExpense ? L.title_expense : (isSell ? L.title_sell : L.title_purchase);
        var h = '<div style="padding:6px 10px;background:#f1f5f9;border-bottom:1px solid #e2e8f0;font-weight:700">' + esc(title) + '</div>';
        if (d === null) { h += '<div style="padding:8px 10px;color:#64748b">' + esc(L.loading) + '</div>'; }
        else if (d.need_category) { h += '<div style="padding:8px 10px;color:#64748b">' + esc(L.select_category) + '</div>'; }
        else if (d.need_party) { h += '<div style="padding:8px 10px;color:#64748b">' + esc(L.select_party) + '</div>'; }
        else if (!d.rows || !d.rows.length) { h += '<div style="padding:8px 10px;color:#64748b">' + esc(L.none) + '</div>'; }
        else {
            var th = function (t, r) { return '<th style="padding:4px 8px;' + (r ? 'text-align:right' : '') + '">' + esc(t) + '</th>'; };
            var td = function (t, r) { return '<td style="padding:4px 8px;border-top:1px solid #f1f5f9;' + (r ? 'text-align:right;' : '') + '">' + t + '</td>'; };
            if (isExpense) {
                h += '<table style="width:100%;border-collapse:collapse"><thead><tr>' + th(L.sl) + th(L.no) + th(L.date) + th(L.category) + th(L.paid_to) + th(L.amount, true) + '</tr></thead><tbody>';
                $.each(d.rows, function (i, r) {
                    h += '<tr>' + td(i + 1) + td(esc(r.no) + ' <span style="color:#94a3b8">#' + esc(r.id) + '</span>') + td(esc(r.date)) +
                        td(esc(r.category)) + td(esc(r.to)) + td('<b>' + esc(r.rate) + '</b>', true) + '</tr>';
                });
                h += '</tbody></table>';
                ensureBox().html(h);
                place();
                return;
            }
            h += '<table style="width:100%;border-collapse:collapse"><thead><tr>' + th(L.sl) + th(L.no) + th(L.date) +
                (isSell ? '' : th(L.item) + th(L.supplier)) + th(L.qty, true) + th(L.rate, true) + '</tr></thead><tbody>';
            $.each(d.rows, function (i, r) {
                h += '<tr>' + td(i + 1) + td(esc(r.no) + ' <span style="color:#94a3b8">#' + esc(r.id) + '</span>') + td(esc(r.date)) +
                    (isSell ? '' : td(esc(r.item)) + td(esc(r.supplier))) + td(esc(r.qty), true) + td('<b>' + esc(r.rate) + '</b>', true) + '</tr>';
            });
            h += '</tbody></table>';
        }
        ensureBox().html(h);
        place();
    }

    function show($input) {
        var vid = variationOf($input);
        if (!vid) { return; }
        $for = $input;
        ensureBox().show();
        var key = isExpense ? 'e|' + expenseKey($input) : vid + '|' + party();
        if (cache[key]) { render(cache[key]); return; }
        render(null);
        var q = isExpense
            ? { type: 'expense', category_id: rowCat($input), sub_category_id: rowSub($input), exclude_id: cfg.exclude_id || '' }
            : { type: cfg.type, variation_id: vid, contact_id: party(), exclude_id: cfg.exclude_id || '' };
        $.getJSON(cfg.url, q)
            .done(function (d) { cache[key] = d; if ($for && $for.is($input)) { render(d); } })
            .fail(function () { hide(); });
    }

    $(document).on('focus click', PRICE, function () { show($(this)); });
    $(document).on('mousedown', function (e) {
        if ($for && !$(e.target).is($for)) { hide(); }
    });
    $(document).on('keydown', function (e) { if (e.which === 27) { hide(); } });
    $(window).on('resize scroll', place);
    $(document).on('scroll', '.table-responsive, .pos-form-scroll', place);

    // party changed: history is per party, so drop what was loaded and refresh an open box
    if (isSell) {
        $(document).on('change', '#customer_id', function () {
            cache = {};
            if ($for && $box && $box.is(':visible')) { show($for); }
        });
    }

    // expense: category / sub category picked -> show its history under the Total amount box
    if (isExpense) {
        $(document).on('change', CAT + ', ' + SUB, function () {
            var $t = $(this).closest('tr').find(PRICE).first();
            // the sub category list is reloaded after a category change: wait for it
            if (rowCat($t) && $t.length) { setTimeout(function () { show($t); }, 400); } else { hide(); }
        });
    }

    // a row was just added: open the history under its price box
    $(function () {
        var tb = $(TABLE).find('tbody')[0];
        if (!tb || !window.MutationObserver) { return; }
        new MutationObserver(function (muts) {
            var $added = $();
            $.each(muts, function (i, m) {
                $.each(m.addedNodes, function (j, n) { if (n.nodeName === 'TR') { $added = $added.add(n); } });
            });
            var $in = $added.last().find(PRICE).filter(':visible').first();
            if ($in.length) { setTimeout(function () { show($in); }, 150); }
        }).observe(tb, { childList: true });
    });
})();
