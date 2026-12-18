@php
    $open_transfer = $job_sheet->openTransfer;
    $can_mutate = auth()->user()->can('superadmin')
        || auth()->user()->can('job_sheet.edit')
        || (isset($is_admin) && $is_admin);
@endphp
<div class="box box-solid no-print">
    <div class="box-header with-border">
        <h3 class="box-title">@lang('repair::lang.device_transfers')</h3>
        @if($can_mutate && empty($open_transfer))
            <button type="button"
                class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-primary tw-text-white pull-right"
                id="btn_start_device_transfer"
                data-href="{{ action([\Modules\Repair\Http\Controllers\DeviceTransferController::class, 'create'], [$job_sheet->id]) }}">
                <i class="fa fa-exchange-alt"></i> @lang('repair::lang.start_transfer')
            </button>
        @endif
    </div>
    <div class="box-body">
        @if(!empty($open_transfer))
            <div class="callout callout-warning">
                <p>
                    <strong>@lang('repair::lang.transfer_in_transit'):</strong>
                    {{ $open_transfer->fromPlaceName() }} → {{ $open_transfer->toPlaceName() }}
                    @if($open_transfer->to_type === 'external')
                        <span class="label label-warning">@lang('repair::lang.external')</span>
                    @endif
                </p>
                <p class="text-muted">
                    @lang('repair::lang.sent_by'): {{ $open_transfer->sentBy->user_full_name ?? '-' }}
                    · {{ @format_datetime($open_transfer->sent_at) }}
                </p>
                @if(!empty($open_transfer->send_note))
                    <p>{{ $open_transfer->send_note }}</p>
                @endif
                @if($can_mutate)
                    <button type="button"
                        class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-success tw-text-white btn_confirm_transfer_receive"
                        data-href="{{ action([\Modules\Repair\Http\Controllers\DeviceTransferController::class, 'editReceive'], [$job_sheet->id, $open_transfer->id]) }}">
                        @lang('repair::lang.confirm_receive')
                    </button>
                    {!! Form::open([
                        'url' => action([\Modules\Repair\Http\Controllers\DeviceTransferController::class, 'cancel'], [$job_sheet->id, $open_transfer->id]),
                        'method' => 'post',
                        'style' => 'display:inline',
                        'onsubmit' => 'return confirm("'.__('repair::lang.confirm_cancel_transfer').'");'
                    ]) !!}
                        <button type="submit" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-neutral tw-text-white">
                            @lang('messages.cancel')
                        </button>
                    {!! Form::close() !!}
                @endif
            </div>
        @endif

        @if($transfers->isEmpty())
            <p class="text-muted">@lang('purchase.no_records_found')</p>
        @else
            <table class="table table-condensed">
                <thead>
                    <tr>
                        <th>@lang('lang_v1.date')</th>
                        <th>@lang('repair::lang.from')</th>
                        <th>@lang('repair::lang.to')</th>
                        <th>@lang('sale.status')</th>
                        <th>@lang('lang_v1.by')</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($transfers as $transfer)
                        <tr>
                            <td>{{ @format_datetime($transfer->sent_at ?? $transfer->created_at) }}</td>
                            <td>{{ $transfer->fromPlaceName() }}</td>
                            <td>
                                {{ $transfer->toPlaceName() }}
                                @if($transfer->to_type === 'external')
                                    <span class="label label-warning">@lang('repair::lang.external')</span>
                                @endif
                            </td>
                            <td>{{ $transfer->statusDisplay() }}</td>
                            <td>
                                {{ $transfer->sentBy->user_full_name ?? '-' }}
                                @if($transfer->status === 'received')
                                    <br><small>@lang('repair::lang.received_by'): {{ $transfer->receivedBy->user_full_name ?? '-' }}</small>
                                    @if(!empty($transfer->external_confirmed_by))
                                        <br><small>@lang('repair::lang.external_confirmed_by'): {{ $transfer->external_confirmed_by }}</small>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
<div class="modal fade" id="device_transfer_modal" tabindex="-1" role="dialog"></div>
