{{-- Add Journal Entry / Party to Party (Modules/LinkPayment). Loaded into .view_modal. $kind = journal|transfer --}}
@php
    $pe_base = $kind == 'journal' ? 'journal-entry' : 'party-to-party';
    $pe_title = $kind == 'journal' ? __('lang_v1.journal_entry') : __('lang_v1.party_transfer');
    $pe_edit = ! empty($entry);
    $e = $entry ?? [];
@endphp
<div class="modal-dialog" role="document">
  <div class="modal-content">
    {!! Form::open(['url' => $pe_edit ? url('link-payment/' . $pe_base . '/' . $e['id'] . '/update') : url('link-payment/' . $pe_base), 'method' => 'post', 'id' => 'party_entry_form']) !!}
    <div class="modal-header">
      <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      <h4 class="modal-title">{{ $pe_edit ? __('messages.edit') : __('messages.add') }} {{ $pe_title }}{{ $pe_edit && !empty($e['ref_no']) ? ' - ' . $e['ref_no'] : '' }}</h4>
    </div>

    <div class="modal-body">
      <div class="row">
        @if($kind == 'journal')
          <div class="col-md-12">
            <div class="form-group">
              {!! Form::label('pe_contact_id', __('contact.contact') . ':*') !!}
              <select name="contact_id" id="pe_contact_id" class="form-control pe-party" style="width:100%" required @if(!empty($e['party_locked'])) data-locked="1" @endif>@if($pe_edit)<option value="{{ $e['contact_id'] }}" selected>{{ $e['contact_text'] }}</option>@endif</select>
            </div>
          </div>
          <div class="col-md-12">
            <div class="form-group">
              <label>@lang('lang_v1.pe_side'):*</label><br>
              <label class="radio-inline"><input type="radio" name="sub_type" value="paid" @if(!$pe_edit || ($e['sub_type'] ?? '') == 'paid') checked @endif @if(!empty($e['party_locked']) && ($e['sub_type'] ?? '') != 'paid') disabled @endif> @lang('lang_v1.journal_entry') [@lang('lang_v1.pe_paid')]</label>
              <label class="radio-inline"><input type="radio" name="sub_type" value="received" @if($pe_edit && ($e['sub_type'] ?? '') == 'received') checked @endif @if(!empty($e['party_locked']) && ($e['sub_type'] ?? '') != 'received') disabled @endif> @lang('lang_v1.journal_entry') [@lang('lang_v1.pe_received')]</label>
              <p class="help-block">@lang('lang_v1.pe_journal_help')</p>
            </div>
          </div>
        @else
          <div class="col-md-6">
            <div class="form-group">
              {!! Form::label('pe_paid_contact_id', __('lang_v1.pe_paid_party') . ':*') !!}
              <select name="paid_contact_id" id="pe_paid_contact_id" class="form-control pe-party" style="width:100%" required @if(!empty($e['paid_locked'])) data-locked="1" @endif>@if($pe_edit)<option value="{{ $e['paid_contact_id'] }}" selected>{{ $e['paid_contact_text'] }}</option>@endif</select>
              <p class="help-block">@lang('lang_v1.pe_paid_party_help')</p>
            </div>
          </div>
          <div class="col-md-6">
            <div class="form-group">
              {!! Form::label('pe_received_contact_id', __('lang_v1.pe_received_party') . ':*') !!}
              <select name="received_contact_id" id="pe_received_contact_id" class="form-control pe-party" style="width:100%" required @if(!empty($e['received_locked'])) data-locked="1" @endif>@if($pe_edit)<option value="{{ $e['received_contact_id'] }}" selected>{{ $e['received_contact_text'] }}</option>@endif</select>
              <p class="help-block">@lang('lang_v1.pe_received_party_help')</p>
            </div>
          </div>
        @endif

        <div class="col-md-6">
          <div class="form-group">
            {!! Form::label('pe_amount', __('sale.amount') . ':*') !!}
            {!! Form::text('amount', $pe_edit ? @num_format($e['amount']) : null, ['class' => 'form-control input_number', 'id' => 'pe_amount', 'required']); !!}
            @if($pe_edit && ($e['min_amount'] ?? 0) > 0)<p class="help-block">@lang('linkpayment::lang.pl_col_allocated'): {{ @num_format($e['min_amount']) }}</p>@endif
          </div>
        </div>
        <div class="col-md-6">
          <div class="form-group">
            {!! Form::label('pe_date', __('messages.date') . ':*') !!}
            {!! Form::text('transaction_date', $pe_edit ? $e['date'] : @format_datetime('now'), ['class' => 'form-control', 'id' => 'pe_date', 'readonly', 'required']); !!}
          </div>
        </div>
        <div class="col-md-6">
          <div class="form-group">
            {!! Form::label('pe_ref_no', __('purchase.ref_no') . ':') !!}
            {!! Form::text('ref_no', $pe_edit ? $e['ref_no'] : null, ['class' => 'form-control', 'id' => 'pe_ref_no', 'placeholder' => __('lang_v1.leave_empty_to_autogenerate')]); !!}
          </div>
        </div>
        <div class="col-md-12">
          <div class="form-group">
            {!! Form::label('pe_note', __('brand.note') . ':') !!}
            {!! Form::textarea('note', $pe_edit ? $e['note'] : null, ['class' => 'form-control', 'id' => 'pe_note', 'rows' => 2]); !!}
          </div>
        </div>
      </div>
    </div>

    <div class="modal-footer">
      <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white" id="pe_submit">@lang('messages.save')</button>
      <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">@lang('messages.close')</button>
    </div>
    {!! Form::close() !!}
  </div>
</div>

@include('linkpayment::partials.close_guard')
<script>
(function () {
    var $modal = $('#party_entry_form').closest('.modal');
    var lpAllowClose = window.lpGuardModal ? window.lpGuardModal($modal) : function () {};
    var $form = $('#party_entry_form');

    $('#pe_date').datetimepicker({ format: moment_date_format + ' ' + moment_time_format, ignoreReadonly: true });

    // built after common.js's .view_modal "shown" handler (it re-runs select2 on .select2 elements)
    function initParties() {
        $form.find('select.pe-party').each(function () {
            var $sel = $(this);
            if ($sel.data('select2')) { return; }
            $sel.select2({
                width: '100%',
                dropdownParent: $modal,
                placeholder: @json(__('lang_v1.pe_search_party')),
                allowClear: true,
                minimumInputLength: 0,
                minimumResultsForSearch: 0,
                ajax: {
                    url: @json(url('link-payment/party-entry/contacts')),
                    dataType: 'json',
                    delay: 250,
                    data: function (p) { return { q: p.term || '' }; },
                    processResults: function (d) { return { results: d }; },
                    cache: true
                }
            });
        });
    }
    if ($modal.hasClass('in')) { initParties(); } else { $(document).one('shown.bs.modal', '.view_modal', initParties); }
    // edit: a party with payments / links against it stays as it is
    $form.on('select2:opening select2:unselecting', 'select.pe-party[data-locked]', function (e) {
        e.preventDefault();
        toastr.warning(@json(__('linkpayment::lang.pe_err_party_linked')));
    });

    $form.on('submit', function (e) {
        e.preventDefault();
        var amount = __read_number($('#pe_amount'));
        if (!(amount > 0)) { toastr.error(@json(__('lang_v1.pe_err_party_amount'))); return; }
        @if($kind == 'transfer')
        if ($('#pe_paid_contact_id').val() && $('#pe_paid_contact_id').val() === $('#pe_received_contact_id').val()) {
            toastr.error(@json(__('lang_v1.pe_err_same_party'))); return;
        }
        @endif
        var $btn = $('#pe_submit').prop('disabled', true);
        $.ajax({ method: 'POST', url: $form.attr('action'), dataType: 'json', data: $form.serialize() })
            .done(function (r) {
                if (r.success) {
                    toastr.success(r.msg);
                    lpAllowClose();
                    $modal.modal('hide');
                    $(document).trigger('party_entry_saved');
                } else {
                    toastr.error(r.msg);
                    $btn.prop('disabled', false);
                }
            })
            .fail(function () { toastr.error(LANG.something_went_wrong); $btn.prop('disabled', false); });
    });
})();
</script>
