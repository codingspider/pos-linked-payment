/* Advanced column-based filter panel for the Sale, Purchase, Expense and Product lists.
 * Sends adv_filter (JSON) with every DataTables request of the list table; the server applies it. */
(function ($) {
    'use strict';
    var cfg = window.ADV_FILTER_CFG;
    if (!cfg || !$ || !document.getElementById(cfg.table)) { return; }
    var L = cfg.lang, F = {}, applied = { logic: 'and', rules: [] };
    $.each(cfg.fields, function (i, f) { F[f.key] = f; });
    function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }

    var css = '<style>' +
        '.af-card{background:#fff;border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.08);margin:0 0 16px;border:1px solid #e5e7eb}' +
        '.af-head{display:flex;align-items:center;gap:10px;padding:10px 16px;cursor:pointer;user-select:none}' +
        '.af-head h4{margin:0;font-size:15px;font-weight:600;flex:0 0 auto}' +
        '.af-badge{background:#2563eb;color:#fff;border-radius:10px;padding:1px 9px;font-size:12px}' +
        '.af-chips{flex:1;display:flex;flex-wrap:wrap;gap:6px;min-width:0}' +
        '.af-chip{background:#eef2ff;color:#1e3a8a;border:1px solid #c7d2fe;border-radius:14px;padding:2px 6px 2px 10px;font-size:12px;white-space:nowrap}' +
        '.af-chip b{font-weight:600}.af-chip .af-x{margin-left:6px;cursor:pointer;color:#6b7280;font-weight:bold}.af-chip .af-x:hover{color:#dc2626}' +
        '.af-logic-chip{font-size:11px;color:#6b7280;align-self:center}.af-muted{color:#9ca3af;font-size:12px;align-self:center}' +
        '.af-caret{transition:transform .2s}.af-open .af-caret{transform:rotate(180deg)}' +
        '.af-body{display:none;border-top:1px solid #e5e7eb;padding:12px 16px}.af-open .af-body{display:block}' +
        '.af-logic{margin-bottom:10px;font-size:13px}.af-logic label{font-weight:normal;margin:0 12px 0 6px;cursor:pointer}' +
        '.af-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:8px;padding:6px;border-radius:8px;background:#f9fafb}' +
        '.af-row.af-bad{background:#fef2f2;outline:1px solid #fca5a5}' +
        '.af-row .af-join{width:38px;text-align:center;font-size:11px;font-weight:600;color:#2563eb}' +
        '.af-row select,.af-row input{height:32px;padding:4px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;background:#fff}' +
        '.af-f{min-width:190px}.af-op{min-width:170px}.af-v{min-width:170px}.af-and{font-size:12px;color:#6b7280}' +
        '.af-del{border:none;background:none;color:#9ca3af;font-size:18px;line-height:1;cursor:pointer;padding:0 6px}.af-del:hover{color:#dc2626}' +
        '.af-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:6px}.af-actions .af-hint{margin-left:auto;color:#9ca3af;font-size:12px}' +
        '</style>';

    var $card = $(css + '<div class="af-card" id="af_card">' +
        '<div class="af-head"><i class="fa fa-sliders-h fas fa-sliders-h"></i><h4>' + esc(L.title) + '</h4>' +
        '<span class="af-badge" style="display:none"></span><div class="af-chips"></div><i class="fa fa-chevron-down af-caret"></i></div>' +
        '<div class="af-body">' +
        '<div class="af-logic">' + esc(L.match) +
        '<label><input type="radio" name="af_logic" value="and" checked> ' + esc(L.all) + '</label>' +
        '<label><input type="radio" name="af_logic" value="or"> ' + esc(L.any) + '</label></div>' +
        '<div class="af-rows"></div>' +
        '<div class="af-actions">' +
        '<button type="button" class="btn btn-default btn-sm af-add-btn"><i class="fa fa-plus"></i> ' + esc(L.add) + '</button>' +
        '<button type="button" class="btn btn-primary btn-sm af-apply-btn"><i class="fa fa-filter"></i> ' + esc(L.apply) + '</button>' +
        '<button type="button" class="btn btn-danger btn-sm af-clear-btn">&times; ' + esc(L.clear) + '</button>' +
        '<span class="af-hint">' + esc(L.hint) + '</span></div></div></div>');

    // place under the page's normal Filters card, else above the table's card
    var $filters = $('[id^="pf_"]').not('[id$="_body"]').filter(function () { return $(this).find('.pf-btn').length; }).first();
    if ($filters.length) { $card.insertAfter($filters); }
    else {
        var $t = $('#' + cfg.table), $box = $t.closest('.box, .tw-rounded-xl, .tw-rounded-2xl');
        ($box.length ? $box : $t.closest('.table-responsive, div')).before($card);
    }
    var $c = $('#af_card'), $rows = $c.find('.af-rows');

    function opOptions(type, sel) {
        return $.map(cfg.ops[type] || [], function (o) {
            return '<option value="' + o + '"' + (o === sel ? ' selected' : '') + '>' + esc(L['op_' + o]) + '</option>';
        }).join('');
    }
    function valueHtml(f, op, v, v2) {
        if (!f || op === 'empty' || op === 'not_empty') { return ''; }
        if (f.type === 'select') {
            return '<select class="af-v"><option value="">' + esc(L.select) + '</option>' + $.map(f.options || [], function (o) {
                return '<option value="' + esc(o.v) + '"' + (String(v) === o.v ? ' selected' : '') + '>' + esc(o.l) + '</option>';
            }).join('') + '</select>';
        }
        var t = f.type === 'number' ? 'number" step="any' : (f.type === 'date' ? 'date' : 'text');
        var h = '<input type="' + t + '" class="af-v" placeholder="' + esc(L.value) + '" value="' + esc(v || '') + '">';
        if (op === 'between') {
            h += '<span class="af-and">' + esc(L.and_v) + '</span><input type="' + t + '" class="af-v2 af-v" placeholder="' + esc(L.value) + '" value="' + esc(v2 || '') + '">';
        }
        return h;
    }
    function renderValue($r, keep) {
        var f = F[$r.find('.af-f').val()], op = $r.find('.af-op').val();
        var v = keep ? $r.find('.af-v').first().val() : '', v2 = keep ? $r.find('.af-v2').val() : '';
        $r.find('.af-val').html(valueHtml(f, op, v, v2));
    }
    function joinLabels() {
        var lg = $c.find('input[name=af_logic]:checked').val() === 'or' ? 'OR' : 'AND';
        $rows.find('.af-row').each(function (i) { $(this).find('.af-join').text(i === 0 ? '' : lg); });
    }
    function addRow(rule) {
        rule = rule || {};
        var key = rule.f || cfg.fields[0].key, f = F[key];
        var op = rule.op && $.inArray(rule.op, cfg.ops[f.type]) > -1 ? rule.op : cfg.ops[f.type][0];
        var $r = $('<div class="af-row"><span class="af-join"></span>' +
            '<select class="af-f">' + $.map(cfg.fields, function (x) {
                return '<option value="' + x.key + '"' + (x.key === key ? ' selected' : '') + '>' + esc(x.label) + '</option>';
            }).join('') + '</select>' +
            '<select class="af-op">' + opOptions(f.type, op) + '</select>' +
            '<span class="af-val" style="display:inline-flex;gap:8px;align-items:center"></span>' +
            '<button type="button" class="af-del" title="' + esc(L.remove) + '">&times;</button></div>');
        $rows.append($r);
        $r.find('.af-val').html(valueHtml(f, op, rule.v, rule.v2));
        joinLabels();
        return $r;
    }
    function collect(strict) {
        var rules = [], bad = false;
        $rows.find('.af-row').each(function () {
            var $r = $(this).removeClass('af-bad'), op = $r.find('.af-op').val();
            var rule = { f: $r.find('.af-f').val(), op: op, v: $.trim($r.find('.af-v').first().val() || ''), v2: $.trim($r.find('.af-v2').val() || '') };
            var need = op !== 'empty' && op !== 'not_empty';
            if (need && (rule.v === '' || (op === 'between' && rule.v2 === ''))) {
                // a completely untouched single row is simply ignored
                if (strict) { $r.addClass('af-bad'); bad = true; }
                return;
            }
            rules.push(rule);
        });
        return bad ? null : rules;
    }
    function ruleText(r) {
        var f = F[r.f]; if (!f) { return ''; }
        var show = function (v) {
            if (f.type !== 'select') { return v; }
            var o = $.grep(f.options || [], function (x) { return x.v === String(v); })[0];
            return o ? o.l : v;
        };
        var t = '<b>' + esc(f.label) + '</b> ' + esc(L['op_' + r.op].toLowerCase());
        if (r.op === 'between') { t += ' ' + esc(r.v) + ' ' + esc(L.and_v) + ' ' + esc(r.v2); }
        else if (r.op !== 'empty' && r.op !== 'not_empty') { t += ' "' + esc(show(r.v)) + '"'; }
        return t;
    }
    function renderSummary() {
        var n = applied.rules.length, $ch = $c.find('.af-chips').empty();
        $c.find('.af-badge').toggle(n > 0).text(n + ' ' + L.active);
        if (!n) { $ch.append('<span class="af-muted">' + esc(L.none) + '</span>'); return; }
        $.each(applied.rules, function (i, r) {
            if (i > 0) { $ch.append('<span class="af-logic-chip">' + (applied.logic === 'or' ? 'OR' : 'AND') + '</span>'); }
            $ch.append('<span class="af-chip" data-i="' + i + '">' + ruleText(r) + '<span class="af-x" title="' + esc(L.remove) + '">&times;</span></span>');
        });
    }
    function reload() {
        var $t = $('#' + cfg.table);
        if ($.fn.dataTable && $.fn.dataTable.isDataTable($t)) { $t.DataTable().ajax.reload(); }
    }
    function rebuildRows() {
        $rows.empty();
        if (applied.rules.length) { $.each(applied.rules, function (i, r) { addRow(r); }); } else { addRow(); }
        $c.find('input[name=af_logic][value=' + applied.logic + ']').prop('checked', true);
        joinLabels();
    }
    function apply() {
        var rules = collect(true);
        if (rules === null) {
            // allow a lone, untouched row to mean "nothing"
            var $rs = $rows.find('.af-row');
            if (!($rs.length === 1 && !$.trim($rs.find('.af-v').first().val() || ''))) {
                if (window.toastr) { toastr.warning(L.incomplete); }
                return;
            }
            $rs.removeClass('af-bad'); rules = [];
        }
        applied = { logic: $c.find('input[name=af_logic]:checked').val() === 'or' ? 'or' : 'and', rules: rules };
        renderSummary(); reload();
        if (window.toastr && rules.length) { toastr.success(L.applied); }
    }

    // events
    $c.on('click', '.af-head', function (e) { if (!$(e.target).closest('.af-chip').length) { $c.toggleClass('af-open'); } });
    $c.on('click', '.af-x', function (e) {
        e.stopPropagation();
        applied.rules.splice(parseInt($(this).closest('.af-chip').data('i'), 10), 1);
        rebuildRows(); renderSummary(); reload();
    });
    $c.on('change', '.af-f', function () {
        var $r = $(this).closest('.af-row'), f = F[$(this).val()];
        $r.find('.af-op').html(opOptions(f.type, cfg.ops[f.type][0]));
        renderValue($r, false);
    });
    $c.on('change', '.af-op', function () { renderValue($(this).closest('.af-row'), true); });
    $c.on('click', '.af-del', function () {
        $(this).closest('.af-row').remove();
        if (!$rows.find('.af-row').length) { addRow(); }
        joinLabels();
    });
    $c.on('input change', '.af-v', function () { $(this).closest('.af-row').removeClass('af-bad'); });
    $c.on('change', 'input[name=af_logic]', joinLabels);
    $c.on('click', '.af-add-btn', function () { addRow().find('.af-f').focus(); });
    $c.on('click', '.af-apply-btn', apply);
    $c.on('keydown', '.af-v', function (e) { if (e.which === 13) { e.preventDefault(); apply(); } });
    $c.on('click', '.af-clear-btn', function () {
        var had = applied.rules.length;
        applied = { logic: 'and', rules: [] };
        rebuildRows(); renderSummary();
        if (had) { reload(); }
        if (window.toastr) { toastr.info(L.cleared); }
    });

    // send the applied filter with every request of this table (search / sort / paging keep working)
    $(document).on('preXhr.dt', function (e, settings, data) {
        if (!settings || !settings.nTable || settings.nTable.id !== cfg.table) { return; }
        if (applied.rules.length) { data.adv_filter = JSON.stringify(applied); } else { delete data.adv_filter; }
    });

    rebuildRows(); renderSummary();
})(window.jQuery);
