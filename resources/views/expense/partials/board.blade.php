{{-- Expense list: Category / Items view. Data from ExpenseBoardController, script public/js/expense_board.js --}}
<style>
    .exb-tabs{display:flex;background:#fff;border-radius:12px 12px 0 0;border-bottom:1px solid #e5e7eb;margin-top:4px}
    .exb-tab{flex:1;text-align:center;padding:12px 8px;font-weight:600;letter-spacing:.5px;color:#9ca3af;cursor:pointer;border-bottom:3px solid transparent;text-transform:uppercase;font-size:14px;user-select:none}
    .exb-tab:hover{color:#4b5563}.exb-tab.active{color:#1f2937;border-bottom-color:#2563eb}
    .exb-wrap{display:flex;gap:12px;background:#eef2f7;padding:12px;border-radius:0 0 12px 12px;margin-bottom:16px;min-height:520px}
    .exb-left{flex:0 0 32%;max-width:420px;background:#fff;border-radius:10px;box-shadow:0 1px 2px rgba(0,0,0,.06);display:flex;flex-direction:column;min-width:260px}
    .exb-right{flex:1;min-width:0;display:flex;flex-direction:column;gap:12px}
    .exb-tools{display:flex;align-items:center;gap:8px;padding:12px}
    .exb-search{flex:1;position:relative}.exb-search input{width:100%;height:36px;border:1px solid #d1d5db;border-radius:6px;padding:4px 30px 4px 32px;font-size:14px}
    .exb-search .fa-search{position:absolute;left:11px;top:11px;color:#9ca3af}.exb-search .exb-clear{position:absolute;right:9px;top:6px;cursor:pointer;color:#6b7280;font-size:18px;display:none}
    .exb-add{background:#e11d48;color:#fff !important;border-radius:20px;padding:7px 16px;font-weight:600;white-space:nowrap;text-decoration:none !important}
    .exb-add:hover{background:#be123c}
    .exb-lhead{display:flex;padding:10px 14px;font-size:12px;font-weight:700;color:#4b5563;text-transform:uppercase;border-bottom:1px solid #e5e7eb;background:#f9fafb}
    .exb-lhead span{cursor:pointer;user-select:none}.exb-lhead .exb-lname{flex:1}.exb-lhead .exb-lamt{width:110px;text-align:right;margin-right:6px}
    .exb-list{flex:1;overflow-y:auto;max-height:640px}
    .exb-item{display:flex;align-items:center;padding:11px 14px;border-bottom:1px solid #f1f5f9;cursor:pointer;font-size:14px;color:#374151}
    .exb-item:hover{background:#f5f8ff}.exb-item.active{background:#d6e6f5;font-weight:600}
    .exb-item .exb-n{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .exb-item .exb-a{width:110px;text-align:right;margin-right:6px}
    .exb-item.exb-sub .exb-n{padding-left:18px;color:#4b5563}.exb-item.exb-sub .exb-n:before{content:'\2014\00a0';color:#9ca3af}
    .exb-item .exb-c{font-size:11px;color:#9ca3af;margin-left:6px}
    .exb-empty{padding:24px;text-align:center;color:#9ca3af}
    .exb-card{background:#fff;border-radius:10px;box-shadow:0 1px 2px rgba(0,0,0,.06);padding:14px 16px}
    .exb-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
    .exb-head h3{margin:0;font-size:16px;font-weight:700;text-transform:uppercase;color:#1f2937}
    .exb-head .exb-sub-t{color:#6b7280;font-size:13px;margin-top:4px}
    .exb-tot{text-align:right;font-size:14px;color:#374151;line-height:1.9}
    .exb-tot b{color:#e11d48}.exb-tot .exb-bal b{color:#16a34a}
    #exb_table{width:100% !important}
    #exb_table thead th{font-size:12px;text-transform:uppercase;color:#4b5563;background:#f9fafb;white-space:nowrap}
    #exb_table tbody td{font-size:14px;vertical-align:middle}
    #exb_table .exb-num{display:block;text-align:right}
    .exb-paid{color:#16a34a;font-weight:600}.exb-partial{color:#d97706;font-weight:600}.exb-due{color:#dc2626;font-weight:600}
    .exb-dots{border:none;background:none;font-size:20px;line-height:1;color:#6b7280;padding:0 8px}
    .exb-dots:hover{color:#111827}
    @media (max-width: 900px){.exb-wrap{flex-direction:column}.exb-left{max-width:none}}
</style>

<div class="row" id="exb_root">
    <div class="col-md-12">
        <div class="exb-tabs">
            <div class="exb-tab active" data-mode="category">@lang('lang_v1.exb_category')</div>
            <div class="exb-tab" data-mode="item">@lang('lang_v1.exb_items')</div>
            <div class="exb-tab" data-mode="all">@lang('lang_v1.exb_all')</div>
        </div>
        <div class="exb-wrap" id="exb_board">
            <div class="exb-left">
                <div class="exb-tools">
                    <div class="exb-search">
                        <i class="fa fa-search"></i>
                        <input type="text" id="exb_search" autocomplete="off" placeholder="@lang('lang_v1.exb_search_cat')">
                        <span class="exb-clear">&times;</span>
                    </div>
                    @can('expense.add')
                        <a class="exb-add" href="{{ action([\App\Http\Controllers\ExpenseController::class, 'create']) }}"><i class="fa fa-plus-circle"></i> @lang('expense.add_expense')</a>
                    @endcan
                </div>
                <div class="exb-lhead">
                    <span class="exb-lname" data-sort="name"><span class="exb-lname-t">@lang('lang_v1.exb_category')</span> <i class="fa"></i></span>
                    <span class="exb-lamt" data-sort="amount">@lang('sale.amount') <i class="fa"></i></span>
                </div>
                <div class="exb-list" id="exb_list"><div class="exb-empty">@lang('lang_v1.loading')</div></div>
            </div>
            <div class="exb-right">
                <div class="exb-card exb-head">
                    <div>
                        <h3 id="exb_title">&nbsp;</h3>
                        <div class="exb-sub-t" id="exb_subtitle"></div>
                    </div>
                    <div class="exb-tot">
                        <div>@lang('lang_v1.exb_total') : <b id="exb_total">0</b></div>
                        <div class="exb-bal">@lang('lang_v1.exb_balance') : <b id="exb_balance">0</b></div>
                    </div>
                </div>
                <div class="exb-card" style="flex:1">
                    <table class="table table-striped table-hover" id="exb_table">
                        <thead>
                            <tr>
                                <th>@lang('messages.date')</th>
                                <th>@lang('lang_v1.exb_exp_no')</th>
                                <th>@lang('lang_v1.exb_party')</th>
                                <th>@lang('lang_v1.exb_payment_type')</th>
                                <th>@lang('sale.amount')</th>
                                <th>@lang('lang_v1.exb_balance')</th>
                                <th>@lang('lang_v1.exb_status')</th>
                                <th></th>
                            </tr>
                        </thead>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    window.EXB_CFG = {
        groups: "{{ url('expense-board/groups') }}",
        rows: "{{ url('expense-board/rows') }}",
        lang: {
            category: @json(__('lang_v1.exb_category')), item: @json(__('lang_v1.exb_item')),
            search_cat: @json(__('lang_v1.exb_search_cat')), search_item: @json(__('lang_v1.exb_search_item')),
            main: @json(__('lang_v1.exb_main_category')), sub_of: @json(__('lang_v1.exb_sub_of')),
            expense_item: @json(__('lang_v1.exb_expense_item')), entries: @json(__('lang_v1.exb_entries')),
            nothing: @json(__('lang_v1.exb_nothing')), select_left: @json(__('lang_v1.exb_select_left')),
            loading: @json(__('lang_v1.loading'))
        }
    };
</script>
