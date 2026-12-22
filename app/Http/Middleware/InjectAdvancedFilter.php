<?php

namespace App\Http\Middleware;

use App\Utils\AdvancedFilterUtil;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Adds the Advanced Filter panel (public/js/advanced_filter.js) to the Sale, Purchase, Expense and Product lists. */
class InjectAdvancedFilter
{
    const PAGES = [
        'sells.index' => ['sell', 'sell_table'],
        'purchases.index' => ['purchase', 'purchase_table'],
        'expenses.index' => ['expense', 'expense_table'],
        'products.index' => ['product', 'product_table'],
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
            [$module, $table] = self::PAGES[$name];
            $keys = ['title', 'match', 'all', 'any', 'add', 'apply', 'clear', 'remove', 'value', 'and_v', 'active',
                'none', 'incomplete', 'applied', 'cleared', 'select', 'op_eq', 'op_neq', 'op_contains', 'op_not_contains',
                'op_starts', 'op_ends', 'op_gt', 'op_gte', 'op_lt', 'op_lte', 'op_between', 'op_empty', 'op_not_empty', 'hint', ];
            $lang = [];
            foreach ($keys as $k) {
                $lang[$k] = __('lang_v1.af_'.$k);
            }
            $cfg = [
                'module' => $module,
                'table' => $table,
                'fields' => AdvancedFilterUtil::clientFields($module, $request->session()->get('user.business_id')),
                'ops' => AdvancedFilterUtil::OPS,
                'lang' => $lang,
            ];
            $v = config('constants.asset_version', 1);
            $html = '<script>window.ADV_FILTER_CFG = '.json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).';</script>'
                .'<script src="'.asset('js/advanced_filter.js?v='.$v).'"></script>';
            $response->setContent(substr($content, 0, $pos).$html.substr($content, $pos));
        } catch (\Throwable $e) {
            \Log::warning('Advanced filter inject: '.$e->getMessage());
        }

        return $response;
    }
}
