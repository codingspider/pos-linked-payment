{{-- Edit History of a Journal Entry / Party to Party (Modules/LinkPayment). Loaded into .view_modal --}}
<div class="modal-dialog modal-lg" role="document" style="width:min(900px,96vw)">
  <div class="modal-content">
    <div class="modal-header">
      <button type="button" class="close" data-dismiss="modal" aria-label="@lang('linkpayment::lang.close')"><span aria-hidden="true">&times;</span></button>
      <h4 class="modal-title">@lang('linkpayment::lang.edit_history') - {{ $title }}</h4>
    </div>
    <div class="modal-body">
      <div class="table-responsive">
        <table class="table table-bordered table-condensed">
          <thead>
            <tr>
              <th>@lang('messages.date')</th>
              <th>@lang('messages.action')</th>
              <th>@lang('contact.contact')</th>
              <th>@lang('lang_v1.by')</th>
              <th>@lang('linkpayment::lang.pe_history_changes')</th>
            </tr>
          </thead>
          <tbody>
            @forelse($list as $h)
              <tr>
                <td>{{ $h['date'] }}</td>
                <td>{{ $h['action'] }}</td>
                <td>{{ $h['row'] }}</td>
                <td>{{ $h['by'] }}</td>
                <td>
                  @forelse($h['details'] as $line)
                    <div>{{ $line }}</div>
                  @empty
                    -
                  @endforelse
                </td>
              </tr>
            @empty
              <tr><td colspan="5" class="text-center text-muted">@lang('linkpayment::lang.pe_history_none')</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </div>
    <div class="modal-footer">
      <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">@lang('messages.close')</button>
    </div>
  </div>
</div>
