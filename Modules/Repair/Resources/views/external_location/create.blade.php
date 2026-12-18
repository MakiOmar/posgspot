<div class="modal-dialog" role="document">
    <div class="modal-content">
        {!! Form::open(['url' => action([\Modules\Repair\Http\Controllers\ExternalLocationController::class, 'store']), 'method' => 'post', 'id' => 'external_location_form' ]) !!}
        <div class="modal-header">
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
            <h4 class="modal-title">
                @lang('repair::lang.add_external_location')
            </h4>
        </div>
        <div class="modal-body">
            <div class="form-group">
                {!! Form::label('name', __('lang_v1.name') . ':*' )!!}
                {!! Form::text('name', null, ['class' => 'form-control', 'required' ]) !!}
            </div>
            <div class="form-group">
                {!! Form::label('landmark', __('business.landmark') . ':' )!!}
                {!! Form::text('landmark', null, ['class' => 'form-control' ]) !!}
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('city', __('business.city') . ':' )!!}
                        {!! Form::text('city', null, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('state', __('business.state') . ':' )!!}
                        {!! Form::text('state', null, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('country', __('business.country') . ':' )!!}
                        {!! Form::text('country', null, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('zip_code', __('business.zip_code') . ':' )!!}
                        {!! Form::text('zip_code', null, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('contact_name', __('repair::lang.contact_name') . ':' )!!}
                        {!! Form::text('contact_name', null, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('contact_phone', __('repair::lang.contact_phone') . ':' )!!}
                        {!! Form::text('contact_phone', null, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
            </div>
            <div class="form-group">
                {!! Form::label('notes', __('brand.note') . ':' )!!}
                {!! Form::textarea('notes', null, ['class' => 'form-control', 'rows' => 2 ]) !!}
            </div>
            <div class="form-group">
                <label>
                    {!! Form::checkbox('is_active', 1, true, ['class' => 'input-icheck']) !!}
                    @lang('repair::lang.active')
                </label>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">
                @lang('messages.close')
            </button>
            <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white">
                @lang('messages.save')
            </button>
        </div>
        {!! Form::close() !!}
    </div>
</div>
