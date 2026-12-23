<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Highlights the row being worked on (for identification only): the item row whose input has focus
 * on the add / edit Sale, POS, Purchase, Expense and Product pages, and the clicked row in the lists.
 */
class InjectActiveRow
{
    const PAGES = [
        'sells.create', 'sells.edit', 'pos.create', 'pos.edit',
        'purchases.create', 'purchases.edit', 'expenses.create', 'expenses.edit',
        'products.create', 'products.edit',
        'sells.index', 'purchases.index', 'expenses.index', 'products.index',
    ];

    const SCRIPT = <<<'HTML'
<style>
tr.ar-active > td{background-color:#fff3c4 !important;transition:background-color .15s}
tr.ar-active > td:first-child{box-shadow:inset 4px 0 0 #2563eb}
</style>
<script>
(function ($) {
    if (!$) { return; }
    // item rows on add / edit pages (activated by the input that has focus)
    var ENTRY = '#pos_table, #purchase_entry_table, #expense_lines_table, #product_form_part table, #product_variation_form_part table';
    // list tables (activated by clicking the row)
    var LIST = '#sell_table, #purchase_table, #expense_table, #product_table, #exb_table, #stock_report_table';
    function activate($tr) {
        if (!$tr.length || $tr.hasClass('ar-active')) { return; }
        $tr.closest('table').find('tr.ar-active').removeClass('ar-active');
        $tr.addClass('ar-active');
    }
    $(document).on('focusin', 'input, select, textarea, .select2-selection', function () {
        var $tr = $(this).closest('tbody > tr');
        if ($tr.closest(ENTRY).length) { activate($tr); }
    });
    $(document).on('mousedown', 'tbody > tr', function () {
        var $tr = $(this);
        if ($tr.closest(LIST).length && !$tr.find('td.dataTables_empty').length) { activate($tr); }
        else if ($tr.closest(ENTRY).length) { activate($tr); }
    });
})(window.jQuery);
</script>
HTML;

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        try {
            $route = $request->route();
            $name = $route ? $route->getName() : null;
            if (! in_array($name, self::PAGES, true) || ! $request->isMethod('get') || $request->ajax()
                || ! $response instanceof Response || $response->getStatusCode() !== 200) {
                return $response;
            }
            $content = $response->getContent();
            $pos = is_string($content) ? strripos($content, '</body>') : false;
            if ($pos !== false) {
                $response->setContent(substr($content, 0, $pos).self::SCRIPT.substr($content, $pos));
            }
        } catch (\Throwable $e) {
            \Log::warning('Active row inject: '.$e->getMessage());
        }

        return $response;
    }
}
