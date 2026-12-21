@php
    $ref = $transaction ? ($transaction->invoice_no ?: $transaction->ref_no) : optional($histories->first())->ref_no;
    $badge = [
        'created' => 'bg-green', 'edited' => 'bg-blue', 'deleted' => 'bg-red',
        'payment' => 'bg-yellow', 'status' => 'bg-purple', 'shipping' => 'bg-aqua',
    ];
@endphp
<div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
        <div class="modal-header">
            <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            <h4 class="modal-title" id="th_history_title">
                {{ __('transactionhistory::lang.title') }}: {{ $ref }}
                @if($transaction && $transaction->contact_name)
                    <small>· {{ $transaction->contact_name }}</small>
                @endif
            </h4>
        </div>
        <div class="modal-body">
            @if(!$transaction)
                <div class="alert alert-warning">{{ __('transactionhistory::lang.deleted_note') }}</div>
            @endif

            <div style="margin-bottom:12px">
                <span class="label label-default" style="font-size:12px;padding:5px 9px;margin-right:6px;display:inline-block">{{ __('transactionhistory::lang.count_edited') }}: <b>{{ $counts['edited'] }}</b></span>
                <span class="label label-default" style="font-size:12px;padding:5px 9px;margin-right:6px;display:inline-block">{{ __('transactionhistory::lang.count_payment') }}: <b>{{ $counts['payment'] }}</b></span>
                @if(!is_null($counts['links']))
                    <span class="label label-success" style="font-size:12px;padding:5px 9px;display:inline-block">{{ __('transactionhistory::lang.count_links') }}: <b>{{ $counts['links'] }}</b></span>
                @endif
            </div>

            @forelse($histories as $h)
                @php($c = $h->changes ?? [])
                <div class="th-entry">
                    <div class="th-entry-head">
                        <span class="label {{ $badge[$h->action] ?? 'bg-gray' }}">{{ __('transactionhistory::lang.action_'.$h->action) }}</span>
                        <span class="th-when">{{ @format_datetime($h->created_at) }}</span>
                        <span>{{ __('transactionhistory::lang.by') }}
                            <span class="th-who">{{ $h->user ? trim($h->user->surname.' '.$h->user->first_name.' '.$h->user->last_name) : __('transactionhistory::lang.system') }}</span>
                        </span>
                        <span class="th-via" title="{{ $h->source }}">{{ __('transactionhistory::lang.ip') }}: {{ $h->ip_address }}</span>
                    </div>
                    <div class="th-entry-body">
                        @if(!empty($c['summary']))
                            <p style="margin:0 0 6px">
                                @foreach($c['summary'] as $s)
                                    <span style="margin-right:14px"><b>{{ $s['label'] }}:</b> {{ $s['value'] }}</span>
                                @endforeach
                            </p>
                        @endif

                        @if(!empty($c['fields']))
                            <table class="table table-condensed table-bordered">
                                <thead><tr>
                                    <th style="width:30%">{{ __('transactionhistory::lang.field') }}</th>
                                    <th>{{ __('transactionhistory::lang.old_value') }}</th>
                                    <th>{{ __('transactionhistory::lang.new_value') }}</th>
                                </tr></thead>
                                <tbody>
                                @foreach($c['fields'] as $f)
                                    <tr>
                                        <td>{{ $f['label'] }}</td>
                                        <td class="th-old">{{ $f['old'] }}</td>
                                        <td class="th-new">{{ $f['new'] }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        @endif

                        @foreach(['lines' => 'products', 'payments' => 'payments'] as $key => $title)
                            @if(!empty($c[$key]))
                                <div class="th-sub">{{ __('transactionhistory::lang.'.$title) }}</div>
                                <ul class="th-row-list">
                                    @foreach($c[$key] as $r)
                                        <li>
                                            @if($r['change'] == 'added')
                                                <span class="label bg-green">+ {{ __('transactionhistory::lang.added') }}</span>
                                                <b>{{ $r['name'] }}</b> — {{ $r['details'] }}
                                            @elseif($r['change'] == 'removed')
                                                <span class="label bg-red">− {{ __('transactionhistory::lang.removed') }}</span>
                                                <b>{{ $r['name'] }}</b> — <span class="th-old">{{ $r['details'] }}</span>
                                            @else
                                                <span class="label bg-blue">~ {{ __('transactionhistory::lang.changed') }}</span>
                                                <b>{{ $r['name'] }}</b> —
                                                @foreach($r['changes'] as $d)
                                                    {{ $d['label'] }}: <span class="th-old">{{ $d['old'] }}</span> → <span class="th-new">{{ $d['new'] }}</span>@if(!$loop->last);&nbsp;@endif
                                                @endforeach
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        @endforeach
                    </div>
                </div>
            @empty
                @if($legacy->isEmpty())
                    <p class="text-muted text-center">{{ __('transactionhistory::lang.no_history') }}</p>
                @endif
            @endforelse

            @if($legacy->isNotEmpty())
                <div class="th-sub" style="margin-top:14px">{{ __('transactionhistory::lang.older_activity') }}</div>
                <table class="table table-condensed table-striped">
                    @foreach($legacy as $a)
                        <tr>
                            <td style="width:180px">{{ @format_datetime($a->created_at) }}</td>
                            <td>{{ __('lang_v1.'.$a->description) }}</td>
                            <td>{{ $a->user_name }}</td>
                        </tr>
                    @endforeach
                </table>
            @endif
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
        </div>
    </div>
</div>
