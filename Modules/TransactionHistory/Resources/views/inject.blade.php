{{-- Transaction History: adds "History" to the Actions menu of list pages --}}
<div class="modal fade" id="th_history_modal" tabindex="-1" role="dialog" aria-labelledby="th_history_title"></div>
<style>
    #th_history_modal .th-entry{border:1px solid #e5e7eb;border-radius:6px;margin-bottom:12px;overflow:hidden}
    #th_history_modal .th-entry-head{display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;padding:8px 12px;background:#f8fafc;border-bottom:1px solid #e5e7eb}
    #th_history_modal .th-entry-head .th-when{color:#475569;font-size:12px}
    #th_history_modal .th-entry-head .th-who{font-weight:600}
    #th_history_modal .th-entry-head .th-via{margin-left:auto;color:#94a3b8;font-size:11px}
    #th_history_modal .th-entry-body{padding:8px 12px}
    #th_history_modal .th-entry-body table{margin-bottom:6px}
    #th_history_modal .th-old{color:#b91c1c;text-decoration:line-through;text-decoration-color:rgba(185,28,28,.4)}
    #th_history_modal .th-new{color:#15803d}
    #th_history_modal .th-sub{font-weight:600;margin:6px 0 4px;font-size:12px;text-transform:uppercase;color:#64748b;letter-spacing:.03em}
    #th_history_modal .th-row-list{list-style:none;padding:0;margin:0 0 6px}
    #th_history_modal .th-row-list li{padding:3px 0;border-bottom:1px dashed #eef2f7}
    #th_history_modal .th-row-list li:last-child{border-bottom:0}
</style>
<script>
(function () {
    if (!window.jQuery) { return; }
    var $ = window.jQuery;
    var url = @json($url);
    var label = @json(__('transactionhistory::lang.history'));
    var re = /\/(?:sells|pos|purchases|sell-return|purchase-return|purchase-order|sales-order|expenses)\/(\d+)(?:[\/?#]|$)/;

    function addItem($menu) {
        if (!$menu.length || $menu.find('.th-history').length) { return; }
        var id = null;
        $menu.find('a').each(function () {
            var s = [$(this).attr('href'), $(this).attr('data-href')];
            for (var i = 0; i < s.length; i++) {
                var m = s[i] ? String(s[i]).match(re) : null;
                if (m) { id = m[1]; return false; }
            }
        });
        if (!id) { return; }
        var $li = $('<li><a href="#" class="th-history" data-id="' + id + '"><i class="fas fa-history" aria-hidden="true"></i> ' + $('<span>').text(label).html() + '</a></li>');
        var $divider = $menu.children('li.divider').first();
        if ($divider.length) { $li.insertBefore($divider); } else { $menu.append($li); }
    }

    $(document).on('show.bs.dropdown', function (e) {
        addItem($(e.target).find('.dropdown-menu').first());
    });
    $(document).on('click', 'a.th-history', function (e) {
        e.preventDefault();
        var $m = $('#th_history_modal');
        $.ajax({
            url: url + '/' + $(this).data('id'),
            dataType: 'html',
            success: function (html) { $m.html(html).modal('show'); },
            error: function (x) { if (window.toastr) { toastr.error(x.status == 403 ? 'Unauthorized' : 'Could not load history'); } }
        });
    });
})();
</script>
