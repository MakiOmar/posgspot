<div class="job-sheet-comment" data-comment-id="{{ $comment->id }}" style="border-bottom: 1px solid #eee; padding: 8px 0;">
    <div>
        <strong>{{ $comment->author->user_full_name ?? $comment->author->username ?? '-' }}</strong>
        <span class="text-muted" style="margin-left: 8px;">{{ @format_datetime($comment->created_at) }}</span>
        @if($comment->canBeDeletedBy(auth()->user()))
            <a href="javascript:void(0);"
               class="text-danger pull-right delete_job_sheet_comment"
               data-href="{{ action([\Modules\Repair\Http\Controllers\JobSheetCommentController::class, 'destroy'], [$comment->job_sheet_id, $comment->id]) }}">
                <i class="fas fa-trash"></i>
            </a>
        @endif
    </div>
    <div style="white-space: pre-wrap;">{{ $comment->body }}</div>
</div>
