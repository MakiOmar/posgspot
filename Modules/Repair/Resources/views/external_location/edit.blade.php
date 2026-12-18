<div class="modal-dialog" role="document">
    <div class="modal-content">
        {!! Form::open(['url' => action([\Modules\Repair\Http\Controllers\ExternalLocationController::class, 'update'], [$location->id]), 'method' => 'put', 'id' => 'external_location_form' ]) !!}
        <div class="modal-header">
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
            <h4 class="modal-title">
                @lang('repair::lang.edit_external_location')
            </h4>
        </div>
        <div class="modal-body">
            <div class="form-group">
                {!! Form::label('name', __('lang_v1.name') . ':*' )!!}
                {!! Form::text('name', $location->name, ['class' => 'form-control', 'required' ]) !!}
            </div>
            <div class="form-group">
                {!! Form::label('landmark', __('business.landmark') . ':' )!!}
                {!! Form::text('landmark', $location->landmark, ['class' => 'form-control' ]) !!}
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('city', __('business.city') . ':' )!!}
                        {!! Form::text('city', $location->city, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('state', __('business.state') . ':' )!!}
                        {!! Form::text('state', $location->state, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('country', __('business.country') . ':' )!!}
                        {!! Form::text('country', $location->country, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('zip_code', __('business.zip_code') . ':' )!!}
                        {!! Form::text('zip_code', $location->zip_code, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('contact_name', __('repair::lang.contact_name') . ':' )!!}
                        {!! Form::text('contact_name', $location->contact_name, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        {!! Form::label('contact_phone', __('repair::lang.contact_phone') . ':' )!!}
                        {!! Form::text('contact_phone', $location->contact_phone, ['class' => 'form-control' ]) !!}
                    </div>
                </div>
            </div>
            <div class="form-group">
                {!! Form::label('notes', __('brand.note') . ':' )!!}
                {!! Form::textarea('notes', $location->notes, ['class' => 'form-control', 'rows' => 2 ]) !!}
            </div>
            <div class="form-group">
                <label>
                    {!! Form::checkbox('is_active', 1, $location->is_active, ['class' => 'input-icheck']) !!}
                    @lang('repair::lang.active')
                </label>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="tw-dw-btn tw-dw-btn-neutral tw-text-white" data-dismiss="modal">
                @lang('messages.close')
            </button>
            <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white">
                @lang('messages.update')
            </button>
        </div>
        {!! Form::close() !!}
    </div>
</div>
