<?php

namespace Modules\TransactionHistory\Http\Controllers;

use App\System;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\TransactionHistory\Entities\TransactionHistory;

class HistoryController extends Controller
{
    public function show($id)
    {
        $business_id = request()->session()->get('user.business_id');
        $user = auth()->user();

        $transaction = DB::table('transactions as t')
            ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')
            ->where('t.business_id', $business_id)->where('t.id', $id)
            ->select('t.*', DB::raw("COALESCE(NULLIF(c.supplier_business_name, ''), c.name) as contact_name"))
            ->first();

        $histories = TransactionHistory::where('business_id', $business_id)
            ->where('transaction_id', $id)
            ->with('user')
            ->orderBy('created_at', 'desc')->orderBy('id', 'desc')
            ->get();

        if (empty($transaction) && $histories->isEmpty()) {
            abort(404);
        }

        $type = $transaction->type ?? $histories->first()->transaction_type;
        $is_purchase_side = in_array($type, ['purchase', 'purchase_return', 'purchase_order', 'expense']);
        $allowed = $is_purchase_side
            ? ($user->can('purchase.view') || $user->can('view_own_purchase') || $user->can('purchase.create') || $user->can('purchase.update') || $user->can('all_expense.access') || $user->can('view_own_expense'))
            : ($user->can('sell.view') || $user->can('direct_sell.view') || $user->can('view_own_sell_only') || $user->can('direct_sell.access') || $user->can('sell.create') || $user->can('so.view_all') || $user->can('so.view_own'));
        if (! $allowed) {
            abort(403, 'Unauthorized action.');
        }

        // Ultimate POS' own activity log from before this module was installed (no field details there)
        $legacy = collect();
        try {
            $installed_at = System::getProperty('transactionhistory_installed_at');
            $legacy = DB::table('activity_log as a')
                ->leftJoin('users as u', 'u.id', '=', 'a.causer_id')
                ->where('a.subject_type', \App\Transaction::class)
                ->where('a.subject_id', $id)
                ->when($installed_at, fn ($q) => $q->where('a.created_at', '<', $installed_at))
                ->select('a.description', 'a.created_at', DB::raw("TRIM(CONCAT(COALESCE(u.surname, ''), ' ', COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as user_name"))
                ->orderBy('a.created_at', 'desc')
                ->get();
        } catch (\Throwable $e) {
        }

        // totals shown above the list
        $counts = [
            'edited' => $histories->where('action', 'edited')->count(),
            'payment' => $histories->where('action', 'payment')->count(),
            'links' => null,
        ];
        try {
            if (! empty($transaction)
                && class_exists(\Modules\LinkPayment\Utils\LinkPaymentUtil::class)
                && \Modules\LinkPayment\Utils\LinkPaymentUtil::isInstalled()) {
                \Modules\LinkPayment\Utils\LinkPaymentUtil::unusedReady();
                $bill = \App\Transaction::find($id);
                $ctx = (new \Modules\LinkPayment\Utils\LinkPaymentUtil())->billContext($bill);
                // links to other transactions, payments taken from unused balance, and Payment In / Out applied to it
                $counts['links'] = count($ctx['outgoing']) + count($ctx['incoming'])
                    + \App\TransactionPayment::where('transaction_id', $id)->whereNotNull('parent_id')->count();
            }
        } catch (\Throwable $e) {
        }

        return view('transactionhistory::modal', compact('transaction', 'histories', 'legacy', 'id', 'counts'));
    }
}
