/* Expense list: Category / Items view (left = list with totals, right = expenses of the selected one). */
$(function () {
    'use strict';
    var cfg = window.EXB_CFG;
    if (!cfg || !$('#exb_root').length) { return; }
    var L = cfg.lang;
    var state = { mode: 'category', groups: [], sel: null, sort: 'name', dir: 'asc', q: '' };
    var table = null, req = null;

    try { var m = localStorage.getItem('exb_mode'); if (m === 'item' || m === 'all' || m === 'category') { state.mode = m; } } catch (e) {}

    function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
    function num(n) { return typeof __number_f === 'function' ? __number_f(n) : Number(n || 0).toFixed(2); }

    // same filters as the expense table (Filters card above)
    function filters(d) {
        d.location_id = $('select#location_id').val() || '';
        d.expense_for = $('select#expense_for').val() || '';
        d.created_by = $('select#created_by').val() || '';
        d.contact_id = $('select#expense_contact_filter').val() || '';
        d.payment_status = $('select#expense_payment_status').val() || '';
        var dr = $('input#expense_date_range').data('daterangepicker');
        if (dr && $('input#expense_date_range').val()) {
            d.start_date = dr.startDate.format('YYYY-MM-DD');
            d.end_date = dr.endDate.format('YYYY-MM-DD');
        }
        return d;
    }

    function selKey(s) { return s ? (state.mode === 'item' ? 'i:' + String(s.key).toLowerCase() : 'c:' + s.cat + ':' + (s.sub || 0)) : ''; }

    function flat() {
        // list entries in display order: category → its sub categories
        var out = [], q = state.q.toLowerCase(), f = state.sort === 'amount' ? 'amount' : 'name', d = state.dir === 'desc' ? -1 : 1;
        var cmp = function (a, b) {
            if (f === 'amount') { return (a.amount - b.amount) * d; }
            return String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' }) * d;
        };
        var gs = state.groups.slice().sort(cmp);
        $.each(gs, function (i, g) {
            if (state.mode === 'item') {
                if (!q || String(g.name).toLowerCase().indexOf(q) > -1) { out.push({ t: 'item', g: g, key: g.key }); }
                return;
            }
            var subs = (g.subs || []).slice().sort(cmp);
            var subHit = $.grep(subs, function (s) { return !q || String(s.name).toLowerCase().indexOf(q) > -1; });
            var hit = !q || String(g.name).toLowerCase().indexOf(q) > -1;
            if (!hit && !subHit.length) { return; }
            out.push({ t: 'cat', g: g, cat: g.id, sub: 0 });
            $.each(hit && !q ? subs : subHit, function (j, s) { out.push({ t: 'sub', g: s, parent: g, cat: g.id, sub: s.id }); });
        });
        return out;
    }

    function renderList() {
        var rows = flat(), $l = $('#exb_list').empty(), cur = selKey(state.sel);
        if (!rows.length) { $l.html('<div class="exb-empty">' + esc(L.nothing) + '</div>'); return rows; }
        $.each(rows, function (i, r) {
            var $it = $('<div class="exb-item"></div>').toggleClass('exb-sub', r.t === 'sub')
                .append('<span class="exb-n" title="' + esc(r.g.name) + '">' + esc(r.g.name) + '<span class="exb-c">(' + r.g.count + ')</span></span>')
                .append('<span class="exb-a">' + num(r.g.amount) + '</span>');
            $it.data('r', r);
            if (selKey(r) === cur) { $it.addClass('active'); }
            $l.append($it);
        });
        // sort arrows
        $('.exb-lhead .fa').removeClass('fa-arrow-up fa-arrow-down');
        $('.exb-lhead [data-sort=' + state.sort + '] .fa').addClass(state.dir === 'asc' ? 'fa-arrow-up' : 'fa-arrow-down');
        return rows;
    }

    function showHead() {
        var s = state.sel;
        if (!s) { $('#exb_title').text(L.select_left); $('#exb_subtitle').text(''); $('#exb_total,#exb_balance').text(num(0)); return; }
        $('#exb_title').text(s.g.name);
        $('#exb_subtitle').text(s.t === 'item' ? L.expense_item : (s.t === 'sub' ? L.sub_of + ' ' + s.parent.name : L.main) + ' · ' + s.g.count + ' ' + L.entries);
        $('#exb_total').text(num(s.g.amount));
        $('#exb_balance').text(num(s.g.due));
    }

    function select(r) {
        state.sel = r;
        $('#exb_list .exb-item').removeClass('active').filter(function () { return selKey($(this).data('r')) === selKey(r); }).addClass('active');
        showHead();
        if (table) { table.ajax.reload(); }
    }

    function loadGroups() {
        if (state.mode === 'all') { return; }
        if (req) { req.abort(); }
        $('#exb_list').html('<div class="exb-empty">' + esc(L.loading) + '</div>');
        var keep = selKey(state.sel);
        req = $.getJSON(cfg.groups, filters({ mode: state.mode }), function (res) {
            state.groups = res.groups || [];
            var rows = renderList(), found = null;
            $.each(rows, function (i, r) { if (selKey(r) === keep) { found = r; return false; } });
            state.sel = null;
            select(found || rows[0] || null);
        });
    }

    function initTable() {
        table = $('#exb_table').DataTable({
            processing: true,
            serverSide: true,
            fixedHeader: false,
            aaSorting: [[0, 'desc']],
            pageLength: 25,
            ajax: {
                url: cfg.rows,
                data: function (d) {
                    var s = state.sel;
                    d.mode = state.mode === 'item' ? 'item' : 'category';
                    if (s) {
                        if (s.t === 'item') { d.item = s.key; } else { d.cat_id = s.cat; d.sub_id = s.sub || 0; }
                    } else { d.item = '\u0000none'; d.mode = 'item'; }
                    filters(d);
                }
            },
            columns: [
                { data: 'transaction_date', name: 't.transaction_date', searchable: false },
                { data: 'ref_no', name: 'ref_no' },
                { data: 'party', name: 'party' },
                { data: 'pay_with', name: 'pay_with', orderable: false, searchable: false },
                { data: 'amount', name: 'amount', searchable: false },
                { data: 'balance', name: 'balance', searchable: false },
                { data: 'payment_status', name: 't.payment_status', searchable: false },
                { data: 'action', name: 'action', orderable: false, searchable: false, width: '30px' }
            ]
        });
    }

    function setMode(mode) {
        state.mode = mode;
        try { localStorage.setItem('exb_mode', mode); } catch (e) {}
        $('.exb-tab').removeClass('active').filter('[data-mode=' + mode + ']').addClass('active');
        var all = mode === 'all';
        $('#exb_board').toggle(!all);
        $('#exb_pane_all').toggle(all);
        $('#af_card').toggle(all); // the advanced filter belongs to the full list
        if (all) {
            if ($.fn.dataTable.isDataTable('#expense_table')) { $('#expense_table').DataTable().columns.adjust(); }
            return;
        }
        $('.exb-lname-t').text(mode === 'item' ? L.item : L.category);
        $('#exb_search').attr('placeholder', mode === 'item' ? L.search_item : L.search_cat).val('');
        state.q = ''; state.sel = null; state.groups = [];
        $('.exb-search .exb-clear').hide();
        if (!table) { initTable(); }
        loadGroups();
    }

    // events
    $('.exb-tab').on('click', function () { setMode($(this).data('mode')); });
    $('#exb_list').on('click', '.exb-item', function () { select($(this).data('r')); });
    $('#exb_search').on('input', function () {
        state.q = $.trim($(this).val());
        $('.exb-search .exb-clear').toggle(state.q !== '');
        renderList();
    });
    $('.exb-search .exb-clear').on('click', function () { $('#exb_search').val('').trigger('input').focus(); });
    $('.exb-lhead [data-sort]').on('click', function () {
        var f = $(this).data('sort');
        if (state.sort === f) { state.dir = state.dir === 'asc' ? 'desc' : 'asc'; } else { state.sort = f; state.dir = f === 'amount' ? 'desc' : 'asc'; }
        renderList();
    });
    // filters card changes → refresh
    $(document).on('change', 'select#location_id, select#expense_for, select#created_by, select#expense_contact_filter, select#expense_payment_status', function () { loadGroups(); });
    $('input#expense_date_range').on('apply.daterangepicker cancel.daterangepicker', function () { setTimeout(loadGroups, 50); });
    // after deleting / paying an expense → refresh
    $(document).ajaxSuccess(function (e, xhr, s) {
        if (state.mode === 'all' || !s || !s.url) { return; }
        var t = (s.type || '').toUpperCase();
        if ((t === 'DELETE' && /\/expenses\/\d+/.test(s.url)) || (t === 'POST' && /payments|payment-out|linkpayment/.test(s.url))) {
            setTimeout(loadGroups, 300);
        }
    });

    setTimeout(function () { setMode(state.mode); }, 0);
});
