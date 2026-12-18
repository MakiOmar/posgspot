<div class="modal-dialog" role="document">
    <div class="modal-content">
        {!! Form::open([
            'url' => action([\Modules\Repair\Http\Controllers\DeviceTransferController::class, 'store'], [$job_sheet->id]),
            'method' => 'post',
            'id' => 'device_transfer_form'
        ]) !!}
        <div class="modal-header">
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
            <h4 class="modal-title">@lang('repair::lang.start_device_transfer')</h4>
        </div>
        <div class="modal-body">
            <p>
                <strong>@lang('repair::lang.device_current_location'):</strong>
                {{ $current_place['name'] }}
                @if($current_place['type'] === 'external')
                    <span class="label label-warning">@lang('repair::lang.external')</span>
                @else
                    <span class="label label-info">@lang('repair::lang.internal')</span>
                @endif
            </p>
            <div class="form-group">
                {!! Form::label('to_type', __('repair::lang.destination_type') . ':*') !!}
                {!! Form::select('to_type', [
                    'internal' => __('repair::lang.internal'),
                    'external' => __('repair::lang.external'),
                ], 'internal', ['class' => 'form-control', 'id' => 'transfer_to_type', 'required']) !!}
            </div>
            <div class="form-group" id="transfer_internal_wrap">
                {!! Form::label('to_location_id', __('repair::lang.internal_destination') . ':*') !!}
                {!! Form::select('to_location_id', $business_locations, null, [
                    'class' => 'form-control select2',
                    'style' => 'width:100%',
                    'placeholder' => __('messages.please_select'),
                    'id' => 'to_location_id'
                ]) !!}
            </div>
            <div class="form-group hide" id="transfer_external_wrap">
                {!! Form::label('to_external_location_id', __('repair::lang.external_destination') . ':*') !!}
                {!! Form::select('to_external_location_id', $external_locations, null, [
                    'class' => 'form-control select2',
                    'style' => 'width:100%',
                    'placeholder' => __('messages.please_select'),
                    'id' => 'to_external_location_id'
                ]) !!}
                @if($external_locations->isEmpty())
                    <p class="help-block text-danger">@lang('repair::lang.no_external_locations')</p>
                @endif
            </div>
            <div class="form-group">
                {!! Form::label('send_note', __('brand.note') . ':') !!}
                {!! Form::textarea('send_note', null, ['class' => 'form-control', 'rows' => 2]) !!}
            </div>
            <p class="help-block">@lang('repair::lang.transfer_confirm_help')</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">@lang('messages.close')</button>
            <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white">@lang('repair::lang.start_transfer')</button>
        </div>
        {!! Form::close() !!}
    </div>
</div>
<script type="text/javascript">
    (function () {
        function toggleTransferDestination() {
            var type = $('#transfer_to_type').val();
            if (type === 'external') {
                $('#transfer_internal_wrap').addClass('hide');
                $('#transfer_external_wrap').removeClass('hide');
                $('#to_location_id').prop('required', false);
                $('#to_external_location_id').prop('required', true);
            } else {
                $('#transfer_external_wrap').addClass('hide');
                $('#transfer_internal_wrap').removeClass('hide');
                $('#to_external_location_id').prop('required', false);
                $('#to_location_id').prop('required', true);
            }
        }
        $('#transfer_to_type').off('change.transfer').on('change.transfer', toggleTransferDestination);
        toggleTransferDestination();
        if ($('#device_transfer_form .select2').length) {
            $('#device_transfer_form .select2').select2({ dropdownParent: $('#device_transfer_form').closest('.modal') });
        }
    })();
</script>
