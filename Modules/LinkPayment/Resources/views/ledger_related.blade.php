{{-- Related transactions of one party ledger row. Loaded into .view_modal --}}
<div class="modal-dialog modal-lg" role="document" style="width:min(900px,96vw)">
  <div class="modal-content">
    <div class="modal-header">
      <button type="button" class="close" data-dismiss="modal" aria-label="@lang('linkpayment::lang.close')"><span aria-hidden="true">&times;</span></button>
      <h4 class="modal-title">@lang('linkpayment::lang.lr_title') - {{ $title }}</h4>
    </div>
    <div class="modal-body">
      @if(!empty($summary))
        <div style="margin-bottom:12px">
          @foreach($summary as $label => $value)
            <span class="label label-default" style="font-size:12px;padding:5px 9px;margin:0 6px 6px 0;display:inline-block">{{ $label }}: <b>{{ $value }}</b></span>
          @endforeach
        </div>
      @endif
      @foreach($sections as $s)
        <h5><b>{{ $s['title'] }}</b></h5>
        <div class="table-responsive">
          <table class="table table-bordered table-condensed">
            <thead>
              <tr>@foreach($s['head'] as $i => $h)<th>{{ $h }}</th>@endforeach</tr>
            </thead>
            <tbody>
              @forelse($s['rows'] as $row)
                <tr>@foreach($row as $i => $cell)<td>{{ $cell }}</td>@endforeach</tr>
              @empty
                <tr><td colspan="{{ count($s['head']) }}" class="text-center text-muted">{{ $s['empty'] ?? '-' }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      @endforeach
    </div>
    <div class="modal-footer">
      <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">@lang('messages.close')</button>
    </div>
  </div>
</div>
