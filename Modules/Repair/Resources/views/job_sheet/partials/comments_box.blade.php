@php
    $can_comment = auth()->user()->can('superadmin')
        || auth()->user()->can('job_sheet.edit')
        || auth()->user()->can('job_sheet.create')
        || (isset($is_admin) && $is_admin);
@endphp
<div class="box box-solid no-print">
    <div class="box-header with-border">
        <h3 class="box-title">@lang('repair::lang.comments')</h3>
    </div>
    <div class="box-body">
        <div id="job_sheet_comments_list">
            @forelse($comments as $comment)
                @include('repair::job_sheet.partials.comment_row', ['comment' => $comment])
            @empty
                <p class="text-muted" id="job_sheet_comments_empty">@lang('purchase.no_records_found')</p>
            @endforelse
        </div>
        @if($can_comment)
            <hr>
            {!! Form::open([
                'url' => action([\Modules\Repair\Http\Controllers\JobSheetCommentController::class, 'store'], [$job_sheet->id]),
                'method' => 'post',
                'id' => 'job_sheet_comment_form'
            ]) !!}
                <div class="form-group">
                    {!! Form::textarea('body', null, [
                        'class' => 'form-control',
                        'rows' => 3,
                        'required',
                        'placeholder' => __('repair::lang.add_comment_placeholder'),
                        'id' => 'job_sheet_comment_body'
                    ]) !!}
                </div>
                <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm">
                    @lang('repair::lang.add_comment')
                </button>
            {!! Form::close() !!}
        @endif
    </div>
</div>
