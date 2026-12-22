<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Adds the "previous history" drop-down (public/js/item_history.js) to the add / edit sale, POS and purchase pages. */
class InjectItemHistory
{
    const PAGES = [
        'sells.create' => 'sell', 'sells.edit' => 'sell', 'pos.create' => 'sell', 'pos.edit' => 'sell',
        'purchases.create' => 'purchase', 'purchases.edit' => 'purchase',
        'expenses.create' => 'expense', 'expenses.edit' => 'expense',
    ];

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        try {
            $route = $request->route();
            $name = $route ? $route->getName() : null;
            if (! isset(self::PAGES[$name]) || ! $request->isMethod('get') || $request->ajax()
                || ! $response instanceof Response || $response->getStatusCode() !== 200 || ! auth()->check()) {
                return $response;
            }
            $content = $response->getContent();
            $pos = is_string($content) ? strripos($content, '</body>') : false;
            if ($pos === false) {
                return $response;
            }
            $params = array_values($route->parameters());
            $cfg = [
                'type' => self::PAGES[$name],
                'url' => url('item-history'),
                'exclude_id' => in_array($name, ['sells.edit', 'pos.edit', 'purchases.edit', 'expenses.edit']) ? (int) ($params[0] ?? 0) : 0,
                'lang' => [
                    'title_sell' => __('lang_v1.ih_title_sell'),
                    'title_purchase' => __('lang_v1.ih_title_purchase'),
                    'title_expense' => __('lang_v1.ih_title_expense'),
                    'select_category' => __('lang_v1.ih_select_category'),
                    'category' => __('expense.expense_category'),
                    'paid_to' => __('lang_v1.ih_paid_to'),
                    'amount' => __('sale.amount'),
                    'none' => __('lang_v1.ih_none'),
                    'select_party' => __('lang_v1.ih_select_party'),
                    'sl' => __('lang_v1.ih_sl'),
                    'no' => __('lang_v1.ih_no'),
                    'date' => __('messages.date'),
                    'rate' => __('lang_v1.ih_rate'),
                    'qty' => __('lang_v1.quantity'),
                    'item' => __('sale.product'),
                    'supplier' => __('purchase.supplier'),
                    'loading' => __('lang_v1.loading'),
                ],
            ];
            $v = config('constants.asset_version', 1);
            $html = '<script>window.ITEM_HISTORY_CFG = '.json_encode($cfg).';</script>'
                .'<script src="'.asset('js/item_history.js?v='.$v).'"></script>';
            $response->setContent(substr($content, 0, $pos).$html.substr($content, $pos));
        } catch (\Throwable $e) {
            \Log::warning('Item history inject: '.$e->getMessage());
        }

        return $response;
    }
}
