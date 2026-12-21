{{-- History (who added / edited / linked) of one Payment In / Payment Out. Loaded into .view_modal --}}
<div class="modal-dialog modal-lg" role="document" style="width:min(1000px,96vw)">
  <div class="modal-content">
    <div class="modal-header">
      <button type="button" class="close" data-dismiss="modal" aria-label="@lang('linkpayment::lang.close')"><span aria-hidden="true">&times;</span></button>
      <h4 class="modal-title">@lang('linkpayment::lang.pl_hist_title') - {{ $payment->payment_ref_no }} <small>{{ $payment->contact_name }}</small></h4>
    </div>
    <div class="modal-body">
      {{-- counts --}}
      <div style="margin-bottom:12px">
        <span class="label label-default" style="font-size:12px;padding:5px 9px;margin-right:6px">@lang('linkpayment::lang.pl_hist_count_edited'): <b>{{ $counts['edited'] }}</b></span>
        <span class="label label-success" style="font-size:12px;padding:5px 9px;margin-right:6px">@lang('linkpayment::lang.pl_hist_count_linked'): <b>{{ $counts['linked_now'] }}</b></span>
        <span class="label label-info" style="font-size:12px;padding:5px 9px">@lang('linkpayment::lang.pl_hist_count_changes'): <b>{{ $counts['link_changes'] }}</b></span>
      </div>

      {{-- what is linked right now --}}
      <h5 style="margin-top:0"><b>@lang('linkpayment::lang.pl_hist_current')</b>
        <small class="text-muted" style="margin-left:10px">
          @lang('linkpayment::lang.pl_col_amount'): <b>{{ $current['amount'] }}</b> &middot;
          @lang('linkpayment::lang.pl_col_allocated'): <b>{{ $current['allocated'] }}</b> &middot;
          @lang('linkpayment::lang.pl_col_unused'): <b>{{ $current['unused'] }}</b>
        </small>
      </h5>
      <div class="table-responsive">
        <table class="table table-bordered table-condensed">
          <thead>
            <tr>
              <th>@lang('linkpayment::lang.pl_hist_invoice')</th>
              <th>@lang('linkpayment::lang.pl_hist_type')</th>
              <th>@lang('linkpayment::lang.pl_hist_date')</th>
              <th class="text-right">@lang('linkpayment::lang.pl_hist_total')</th>
              <th class="text-right">@lang('linkpayment::lang.pl_hist_amount')</th>
              <th>@lang('linkpayment::lang.pl_hist_via')</th>
            </tr>
          </thead>
          <tbody>
            @forelse($current['rows'] as $r)
              <tr>
                <td>{{ $r[0] }}</td><td>{{ $r[1] }}</td><td>{{ $r[2] }}</td>
                <td class="text-right">{{ $r[3] }}</td><td class="text-right">{{ $r[4] }}</td><td>{{ $r[5] }}</td>
              </tr>
            @empty
              <tr><td colspan="6" class="text-center text-muted">@lang('linkpayment::lang.pl_hist_no_invoices')</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>

      {{-- who did what --}}
      <h5><b>@lang('linkpayment::lang.pl_hist_log')</b></h5>
      <div class="table-responsive">
        <table class="table table-bordered table-condensed">
          <thead>
            <tr>
              <th style="width:16%">@lang('linkpayment::lang.pl_hist_when')</th>
              <th style="width:12%">@lang('linkpayment::lang.pl_hist_by')</th>
              <th style="width:12%">@lang('linkpayment::lang.pl_hist_action')</th>
              <th>@lang('linkpayment::lang.pl_hist_details')</th>
            </tr>
          </thead>
          <tbody>
            @foreach($entries as $e)
              <tr>
                <td>{{ $e['when'] }}</td>
                <td>{{ $e['by'] }}</td>
                <td>{{ $e['action'] }}</td>
                <td>
                  @foreach($e['lines'] as $line)<div>{{ $line }}</div>@endforeach
                  @if(!empty($e['table']))
                    <table class="table table-bordered table-condensed" style="margin:6px 0 0;background:#fafafa">
                      <thead>
                        <tr>
                          <th>@lang('linkpayment::lang.pl_hist_invoice')</th>
                          <th>@lang('linkpayment::lang.pl_hist_type')</th>
                          <th>@lang('linkpayment::lang.pl_hist_date')</th>
                          <th class="text-right">@lang('linkpayment::lang.pl_hist_total')</th>
                          <th class="text-right">@lang('linkpayment::lang.pl_hist_amount')</th>
                        </tr>
                      </thead>
                      <tbody>
                        @foreach($e['table'] as $r)
                          <tr>
                            <td>{{ $r[0] }}</td><td>{{ $r[1] }}</td><td>{{ $r[2] }}</td>
                            <td class="text-right">{{ $r[3] }}</td><td class="text-right">{{ $r[4] }}</td>
                          </tr>
                        @endforeach
                      </tbody>
                    </table>
                  @endif
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
    <div class="modal-footer">
      <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">@lang('messages.close')</button>
    </div>
  </div>
</div>
