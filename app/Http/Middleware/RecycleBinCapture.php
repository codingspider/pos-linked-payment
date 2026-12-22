<?php

namespace App\Http\Middleware;

use App\Utils\RecycleBinUtil;
use Closure;
use Illuminate\Http\Request;

/**
 * Keeps a copy of a sale, purchase, return, expense, product or contact in the Recycle Bin when it is deleted.
 * The copy is taken before the delete runs and kept only if the record is really gone afterwards,
 * so a refused delete (return exists, product used, ...) leaves nothing in the bin.
 */
class RecycleBinCapture
{
    public function handle(Request $request, Closure $next)
    {
        $snaps = [];
        $business_id = null;
        try {
            $snaps = $this->captureFor($request, $business_id);
        } catch (\Throwable $e) {
            \Log::warning('Recycle bin capture: '.$e->getMessage());
            $snaps = [];
        }

        $response = $next($request);

        if (! empty($snaps)) {
            try {
                $util = new RecycleBinUtil();
                foreach ($snaps as $snap) {
                    if ($util->isGone($snap)) {
                        $util->store($business_id, $snap);
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('Recycle bin store: '.$e->getMessage());
            }
        }

        return $response;
    }

    protected function captureFor(Request $request, &$business_id)
    {
        $route = $request->route();
        if (empty($route) || ! auth()->check()) {
            return [];
        }
        $uri = $route->uri();
        $ids = [];
        $kind = null;
        $segs = explode('/', trim($uri, '/'));
        if ($request->isMethod('delete') && count($segs) == 2 && isset(RecycleBinUtil::ROUTES[$segs[0]])) {
            $kind = RecycleBinUtil::ROUTES[$segs[0]];
            $params = array_values($route->parameters());
            $ids = [$params[0] ?? null];
        } elseif ($request->isMethod('post') && $uri === 'products/mass-delete') {
            $kind = 'product';
            $ids = explode(',', (string) $request->input('selected_rows'));
        }
        if (empty($kind)) {
            return [];
        }
        $business_id = $request->session()->get('user.business_id') ?: auth()->user()->business_id;
        if (empty($business_id) || ! RecycleBinUtil::ready(true)) {
            return [];
        }
        $util = new RecycleBinUtil();
        $snaps = [];
        foreach ($ids as $id) {
            $id = is_object($id) ? ($id->id ?? null) : $id;
            $snap = $util->capture($business_id, $kind, $id);
            if (! empty($snap)) {
                $snaps[] = $snap;
            }
        }

        return $snaps;
    }
}
