<?php

namespace Modules\LinkPayment\Http\Middleware;

use App\Transaction;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\LinkPayment\Utils\LinkPaymentUtil;

/**
 * Adds the Link Payment UI to the Add/Edit Purchase and Add/Edit Sale pages
 * by appending a small partial before </body>. On the POS edit screen the same
 * dialog is offered and link payment rows are kept out of the editable payment list.
 *
 * Nothing in the core views or controllers is changed. Any error here leaves
 * the page exactly as it was.
 */
class InjectLinkPaymentUi
{
    public function handle(Request $request, Closure $next)
    {
        if ($blocked = $this->receivedGuard($request)) {
            return $blocked;
        }

        $response = $next($request);

        // A purchase return whose links were refused is rolled back by core with a generic message:
        // show the real reason instead.
        if (! empty(LinkPaymentUtil::$last_error) && $request->isMethod('post') && $request->hasSession()) {
            $request->session()->flash('status', ['success' => 0, 'msg' => LinkPaymentUtil::$last_error]);
            LinkPaymentUtil::$last_error = null;
        }

        try {
            if (! $request->isMethod('get') || $request->ajax() || ! $response instanceof Response
                || $response->getStatusCode() !== 200) {
                return $response;
            }
            $route = $request->route();
            $name = $route ? $route->getName() : null;
            // the Sell Return / Purchase Return pages (opened from an invoice) have no route name
            $uri = $route ? $route->uri() : '';
            if ($uri === 'sell-return/add/{id}') {
                $name = 'sell_return.add';
            } elseif ($uri === 'purchase-return/add/{id}') {
                $name = 'purchase_return.add';
            } elseif ($uri === 'purchase-return/create') {
                // Purchase Return made without an invoice (Add Purchase Return)
                $name = 'purchase_return.create';
            } elseif ($uri === 'purchase-return/edit/{id}') {
                $name = 'purchase_return.edit';
            }
            // Every page: "Sell Return" / "Purchase Return" from a sale or purchase that was already returned
            // shows that return (no second return). The return lists' own Edit links are left alone.
            if (auth()->check() && ! in_array($uri, ['sell-return', 'purchase-return'])) {
                $c = $response->getContent();
                $p = is_string($c) ? strripos($c, '</body>') : false;
                if ($p !== false && strpos($c, 'lp-return-once') === false) {
                    $chk = json_encode(url('link-payment/return-check'));
                    $js = '<script id="lp-return-once">(function(){if(!window.jQuery){return;}var $=window.jQuery;'
                        .'$(document).on("click","a[href*=\"/sell-return/add/\"],a[href*=\"/purchase-return/add/\"]",function(e){'
                        .'var a=this,h=String(a.getAttribute("href")||""),m=h.match(/\/(sell|purchase)-return\/add\/(\d+)/);'
                        .'if(!m||$(a).find(".glyphicon-edit").length||a.getAttribute("data-lp-ok")){return;}'
                        .'e.preventDefault();e.stopImmediatePropagation();'
                        .'$.getJSON('.$chk.',{type:m[1],id:m[2]}).done(function(r){'
                        .'if(r&&r.exists){var t=r.msg;if(typeof swal==="function"){swal({title:r.title,text:t,icon:"warning"});}else{alert(t);}return;}'
                        .'window.location.href=h;}).fail(function(){window.location.href=h;});});})();</script>';
                    $response->setContent(substr($c, 0, $p).$js.substr($c, $p));
                }
            }
            if ($name == 'contacts.show') {
                // party page: no "Pay Due Amount" button; the Edit of a payment opens its Payment In / Out
                $c = $response->getContent();
                $p = is_string($c) ? strripos($c, '</body>') : false;
                if ($p !== false) {
                    $target = json_encode(url('link-payment/payment-edit-target'));
                    $js = '<style>.pay_purchase_due,.pay_sale_due{display:none !important}</style><script>(function(){if(!window.jQuery){return;}var $=window.jQuery;var T='.$target.';'
                        .'document.addEventListener("click",function(e){var b=e.target.closest?e.target.closest("#contact_payments_div button.btn-modal"):null;if(!b){return;}'
                        .'var h=b.getAttribute("data-href")||"";var m=h.match(/\\/payments\\/(\\d+)\\/edit/);if(!m){return;}'
                        .'e.preventDefault();e.stopImmediatePropagation();'
                        .'$.getJSON(T,{id:m[1]},function(r){if(r&&r.success){if(r.kind==="bill"){window.open(r.url,"_blank");}else{$.get(r.url,function(html){$("div.view_modal").html(html).modal("show");}).fail(function(){toastr.error(LANG.something_went_wrong);});}}'
                        .'else{$("div.view_modal").load(h,function(){$("div.view_modal").modal("show");});}}).fail(function(){$("div.view_modal").load(h,function(){$("div.view_modal").modal("show");});});'
                        .'},true);})();</script>';
                    $response->setContent(substr($c, 0, $p).$js.substr($c, $p));
                }

                return $response;
            }
            if ($name == 'purchases.index') {
                // Update Status popup: a Received purchase can not go back to another status
                $c = $response->getContent();
                $p = is_string($c) ? strripos($c, '</body>') : false;
                if ($p !== false) {
                    $msg = json_encode(__('linkpayment::lang.received_locked'));
                    $js = '<script>(function(){if(!window.jQuery){return;}var $=window.jQuery;$(document).on("shown.bs.modal","#update_purchase_status_modal",function(){var $m=$("#update_purchase_status_modal"),$s=$m.find("select[name=status]");$m.find(".lp-recv-note").remove();$s.find("option").prop("disabled",false);if($s.val()==="received"){$s.find("option").not(":selected").prop("disabled",true);$s.after("<p class=\"text-muted lp-recv-note\" style=\"margin-top:6px\">"+'.$msg.'+"</p>");}});})();</script>';
                    $response->setContent(substr($c, 0, $p).$js.substr($c, $p));
                }

                return $response;
            }
            if (! in_array($name, ['purchases.create', 'purchases.edit', 'sells.create', 'pos.create', 'sells.edit', 'pos.edit', 'sell_return.add', 'purchase_return.add', 'purchase_return.create', 'purchase_return.edit', 'expenses.create', 'expenses.edit'])) {
                return $response;
            }
            if (! auth()->check() || ! LinkPaymentUtil::isInstalled()) {
                return $response;
            }
            $content = $response->getContent();
            $pos = is_string($content) ? strripos($content, '</body>') : false;
            if ($pos === false) {
                return $response;
            }

            $config = $this->buildConfig($request, $name, $route);
            if (empty($config)) {
                return $response;
            }

            $html = view('linkpayment::inject', ['config' => $config])->render();
            $response->setContent(substr($content, 0, $pos).$html.substr($content, $pos));
        } catch (\Throwable $e) {
            \Log::error('LinkPayment inject: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
        }

        return $response;
    }

    /** A purchase that is Received keeps that status: refuse any change to another status. */
    protected function receivedGuard(Request $request)
    {
        try {
            if (! $request->isMethod('post') && ! $request->isMethod('put') && ! $request->isMethod('patch')) {
                return null;
            }
            $id = null;
            $json = false;
            if ($request->path() === 'purchases/update-status') {
                $id = $request->input('purchase_id');
                $json = true;
            } else {
                $route = $request->route();
                if ($route && $route->getName() === 'purchases.update') {
                    $id = $route->parameter('purchase');
                }
            }
            $new = $request->input('status');
            if (empty($id) || empty($new) || $new === 'received') {
                return null;
            }
            $current = Transaction::where('type', 'purchase')->where('id', $id)->value('status');
            if ($current !== 'received') {
                return null;
            }
            $msg = __('linkpayment::lang.received_locked');
            if ($json) {
                return response()->json(['success' => 0, 'msg' => $msg]);
            }

            return redirect()->back()->withInput()->with('status', ['success' => 0, 'msg' => $msg]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function buildConfig(Request $request, $name, $route)
    {
        $business_id = $request->session()->get('user.business_id');
        $util = new LinkPaymentUtil();
        LinkPaymentUtil::unusedReady(true);
        $params = array_values($route->parameters());
        $id = $params[0] ?? null;

        $config = [
            'mode' => null,
            'is_edit' => false,
            'pos' => false,
            'transaction_id' => null,
            'contact_id' => null,
            'existing_links' => [],
            'outgoing' => [],
            'incoming' => [],
            'incoming_total' => 0,
            'link_payment_ids' => [],
            'party_child_ids' => [],
            'non_link_paid' => 0,
            'linkable_url' => url('link-payment/linkable'),
            // ?lp_open=1 (from the party ledger): open the Link Payment dialog as soon as the page is ready
            'auto_open' => (bool) $request->query('lp_open'),
            'lang' => trans('linkpayment::lang'),
        ];

        if ($name == 'sell_return.add' || $name == 'purchase_return.add') {
            $is_sell = $name == 'sell_return.add';
            $parent = Transaction::where('business_id', $business_id)
                ->where('type', $is_sell ? 'sell' : 'purchase')
                ->with('contact')
                ->find($id);
            if (empty($parent) || empty($parent->contact_id) || ($is_sell && $parent->status != 'final')) {
                return null;
            }
            $config['mode'] = $is_sell ? 'sell_return' : 'purchase_return';
            // the party is the parent invoice's party and cannot be changed
            $config['contact_id'] = $parent->contact_id;
            $config['contact_name'] = optional($parent->contact)->name;
            $config['parent_id'] = $parent->id;
            // payment methods for the return's "Add payment" (cash refund) box
            $config['payment_types'] = (new \App\Utils\TransactionUtil())->payment_types($parent->location_id, false, $business_id);
            $ret = Transaction::where('business_id', $business_id)
                ->where('type', $is_sell ? 'sell_return' : 'purchase_return')
                ->where('return_parent_id', $parent->id)
                ->first();
            if (! empty($ret)) {
                $ctx = $util->billContext($ret->setRelation('contact', $parent->contact));
                $config['is_edit'] = true;
                $config['transaction_id'] = $ret->id;
                // a return edits every link touching it: links made to it from other bills are its own here
                $config['outgoing'] = array_merge($ctx['outgoing'], $ctx['incoming']);
                $config['incoming'] = [];
                $config['incoming_total'] = 0;
                $config['link_payment_ids'] = $ctx['link_payment_ids'];
                $config['non_link_paid'] = $ctx['non_link_paid'];
                foreach (array_merge($ctx['outgoing'], $ctx['incoming']) as $o) {
                    $key = (string) $o['id'];
                    $config['existing_links'][$key] = ($config['existing_links'][$key] ?? 0) + $o['amount'];
                }
            }
        } elseif ($name == 'purchase_return.create' || $name == 'purchase_return.edit') {
            // Purchase Return without an invoice: the supplier is picked on the page
            $config['mode'] = 'purchase_return';
            $config['standalone'] = true;
            $loc = null;
            if ($name == 'purchase_return.edit') {
                $ret = Transaction::where('business_id', $business_id)->where('type', 'purchase_return')
                    ->whereNull('return_parent_id')->with('contact')->find($id);
                if (empty($ret)) {
                    return null;
                }
                $loc = $ret->location_id;
                $ctx = $util->billContext($ret);
                $config['is_edit'] = true;
                $config['transaction_id'] = $ret->id;
                $config['contact_id'] = $ret->contact_id;
                $config['contact_name'] = optional($ret->contact)->name;
                $config['outgoing'] = array_merge($ctx['outgoing'], $ctx['incoming']);
                $config['link_payment_ids'] = $ctx['link_payment_ids'];
                $config['party_child_ids'] = $ctx['party_child_ids'] ?? [];
                $config['non_link_paid'] = $ctx['non_link_paid'];
                foreach (array_merge($ctx['outgoing'], $ctx['incoming']) as $o) {
                    $key = (string) $o['id'];
                    $config['existing_links'][$key] = ($config['existing_links'][$key] ?? 0) + $o['amount'];
                }
            }
            // payment methods for the "Add payment" (cash received) box
            $config['payment_types'] = (new \App\Utils\TransactionUtil())->payment_types($loc, false, $business_id);
        } elseif ($name == 'purchases.create') {
            $config['mode'] = 'purchase';
        } elseif ($name == 'expenses.create') {
            $config['mode'] = 'expense';
        } elseif ($name == 'sells.create' || $name == 'pos.create') {
            $config['pos'] = ($name == 'pos.create');
            // not for sales orders / quotations / drafts
            if ($request->input('sale_type') == 'sales_order' || in_array($request->input('status'), ['quotation', 'draft'])) {
                return null;
            }
            $config['mode'] = 'sell';
        } else {
            $types = ['purchases.edit' => 'purchase', 'sells.edit' => 'sell', 'pos.edit' => 'sell', 'expenses.edit' => 'expense'];
            $bill = Transaction::where('business_id', $business_id)
                ->where('type', $types[$name])
                ->with('contact')
                ->find($id);
            if (empty($bill)) {
                return null;
            }
            $ctx = $util->billContext($bill);
            if ($name == 'pos.edit') {
                // POS edit: the Link Payment dialog like on the other sale pages, and the
                // link rows are kept away from the editable payment list.
                $config['mode'] = 'pos_edit';
                // puts the button in the POS footer bar and counts the linked amount as paid
                $config['pos'] = true;
            } else {
                $config['mode'] = $types[$name];
            }
            $config['status_locked'] = ($name == 'purchases.edit' && $bill->status === 'received');
            if ($name == 'purchases.edit' || $name == 'expenses.edit') {
                // the "Add payment" box of the purchase / expense edit page
                $config['payment_types'] = (new \App\Utils\TransactionUtil())->payment_types($bill->location_id, false, $business_id);
            }
            $config['is_edit'] = true;
            $config['transaction_id'] = $bill->id;
            $config['contact_id'] = $bill->contact_id;
            $config['contact_name'] = optional($bill->contact)->name;
            // every link touching this bill is its own here: links made to it from other bills too
            $config['outgoing'] = array_merge($ctx['outgoing'], $ctx['incoming']);
            $config['incoming'] = [];
            $config['incoming_total'] = 0;
            $config['link_payment_ids'] = $ctx['link_payment_ids'];
            $config['party_child_ids'] = $ctx['party_child_ids'];
            $config['non_link_paid'] = $ctx['non_link_paid'];
            foreach (array_merge($ctx['outgoing'], $ctx['incoming']) as $o) {
                $key = (string) $o['id'];
                $config['existing_links'][$key] = ($config['existing_links'][$key] ?? 0) + $o['amount'];
            }
        }

        return $config;
    }
}
