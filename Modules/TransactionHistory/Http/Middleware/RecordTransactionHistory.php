<?php

namespace Modules\TransactionHistory\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\TransactionHistory\Utils\HistoryRecorder;

class RecordTransactionHistory
{
    /** first URI segment => the route's first parameter is a transaction id */
    const TXN_PREFIXES = ['sells', 'pos', 'purchases', 'sell-return', 'purchase-return', 'expenses', 'purchase-order', 'sales-order', 'payments'];

    /** list pages that get the "History" action */
    const LIST_PAGES = '#^(sells(/drafts|/quotations)?|pos|purchases|sell-return|purchase-return|purchase-order|sales-order|expenses|contacts/\d+)$#';

    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethod('get') || $request->isMethod('head') || ! HistoryRecorder::isInstalled()) {
            $response = $next($request);

            return $this->inject($request, $response);
        }

        try {
            HistoryRecorder::start();
            $this->touchFromRoute($request);
        } catch (\Throwable $e) {
            \Log::error('TransactionHistory start: '.$e->getMessage());
        }

        try {
            return $next($request);
        } finally {
            try {
                HistoryRecorder::finish($request);
            } catch (\Throwable $e) {
                \Log::error('TransactionHistory finish: '.$e->getMessage());
            }
        }
    }

    /** Take the "before" snapshot up-front when the URL names the transaction. */
    protected function touchFromRoute(Request $request)
    {
        $route = $request->route();
        $segment = explode('/', trim($request->path(), '/'))[0] ?? '';
        if ($route && in_array($segment, self::TXN_PREFIXES)) {
            foreach ($route->parameters() as $value) {
                if (is_numeric($value)) {
                    if ($segment == 'payments') {
                        $tid = \App\TransactionPayment::where('id', $value)->value('transaction_id');
                        HistoryRecorder::touch($tid ?: $value);
                    } else {
                        HistoryRecorder::touch((int) $value);
                    }
                }
            }
        }
        $tid = $request->input('transaction_id');
        if (is_numeric($tid)) {
            HistoryRecorder::touch((int) $tid);
        }
    }

    protected function inject(Request $request, $response)
    {
        try {
            if (! $request->isMethod('get') || $request->ajax() || ! $response instanceof Response || $response->getStatusCode() !== 200
                || ! preg_match(self::LIST_PAGES, trim($request->path(), '/')) || ! auth()->check() || ! HistoryRecorder::isInstalled()) {
                return $response;
            }
            $content = $response->getContent();
            $pos = is_string($content) ? strripos($content, '</body>') : false;
            if ($pos === false) {
                return $response;
            }
            $html = view('transactionhistory::inject', ['url' => url('transaction-history')])->render();
            $response->setContent(substr($content, 0, $pos).$html.substr($content, $pos));
        } catch (\Throwable $e) {
            \Log::error('TransactionHistory inject: '.$e->getMessage());
        }

        return $response;
    }
}
