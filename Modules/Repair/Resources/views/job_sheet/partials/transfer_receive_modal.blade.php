<div class="modal-dialog" role="document">
    <div class="modal-content">
        {!! Form::open([
            'url' => action([\Modules\Repair\Http\Controllers\DeviceTransferController::class, 'confirmReceive'], [$job_sheet->id, $transfer->id]),
            'method' => 'post',
            'id' => 'device_transfer_receive_form'
        ]) !!}
        <div class="modal-header">
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
            <h4 class="modal-title">@lang('repair::lang.confirm_transfer_receive')</h4>
        </div>
        <div class="modal-body">
            <p>
                <strong>@lang('repair::lang.from'):</strong> {{ $transfer->fromPlaceName() }}
                <br>
                <strong>@lang('repair::lang.to'):</strong> {{ $transfer->toPlaceName() }}
                @if($transfer->to_type === 'external')
                    <span class="label label-warning">@lang('repair::lang.external')</span>
                @endif
            </p>
            @if($transfer->to_type === 'external')
                <div class="form-group">
                    {!! Form::label('external_confirmed_by', __('repair::lang.external_confirmed_by') . ':') !!}
                    @show_tooltip(__('repair::lang.external_confirmed_by_help'))
                    {!! Form::text('external_confirmed_by', null, ['class' => 'form-control', 'placeholder' => __('repair::lang.external_confirmed_by_placeholder')]) !!}
                </div>
            @endif
            <div class="form-group">
                {!! Form::label('receive_note', __('brand.note') . ':') !!}
                {!! Form::textarea('receive_note', null, ['class' => 'form-control', 'rows' => 2]) !!}
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">@lang('messages.close')</button>
            <button type="submit" class="tw-dw-btn tw-dw-btn-success tw-text-white">@lang('repair::lang.confirm_receive')</button>
        </div>
        {!! Form::close() !!}
    </div>
</div>
