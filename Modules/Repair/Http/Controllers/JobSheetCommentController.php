<?php

namespace Modules\Repair\Http\Controllers;

use App\Utils\ModuleUtil;
use App\Utils\Util;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Repair\Entities\JobSheet;
use Modules\Repair\Entities\JobSheetComment;

class JobSheetCommentController extends Controller
{
    protected $moduleUtil;

    protected $commonUtil;

    public function __construct(ModuleUtil $moduleUtil, Util $commonUtil)
    {
        $this->moduleUtil = $moduleUtil;
        $this->commonUtil = $commonUtil;
    }

    private function assertJobSheetAccess(int $business_id): void
    {
        if (! (auth()->user()->can('superadmin')
            || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module')
                && (auth()->user()->can('job_sheet.view_assigned')
                    || auth()->user()->can('job_sheet.view_all')
                    || auth()->user()->can('job_sheet.create')
                    || auth()->user()->can('job_sheet.edit'))))) {
            abort(403, 'Unauthorized action.');
        }
    }

    private function findAccessibleJobSheet(int $business_id, int $job_sheet_id): JobSheet
    {
        $query = JobSheet::where('business_id', $business_id);

        if (! ($this->commonUtil->is_admin(auth()->user(), $business_id) || auth()->user()->can('job_sheet.view_all'))) {
            $user_id = auth()->user()->id;
            $query->where(function ($q) use ($user_id) {
                $q->where('repair_job_sheets.service_staff', $user_id)
                    ->orWhere('repair_job_sheets.created_by', $user_id);
            });
        }

        return $query->findOrFail($job_sheet_id);
    }

    /**
     * Store a new comment on a job sheet.
     */
    public function store(Request $request, int $job_sheet_id)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertJobSheetAccess($business_id);

        if (! (auth()->user()->can('superadmin')
            || auth()->user()->can('job_sheet.edit')
            || auth()->user()->can('job_sheet.create')
            || $this->commonUtil->is_admin(auth()->user(), $business_id))) {
            abort(403, 'Unauthorized action.');
        }

        $job_sheet = $this->findAccessibleJobSheet($business_id, $job_sheet_id);

        $validated = $request->validate([
            'body' => 'required|string|max:5000',
        ]);

        $comment = JobSheetComment::create([
            'business_id' => $business_id,
            'job_sheet_id' => $job_sheet->id,
            'body' => trim($validated['body']),
            'created_by' => auth()->id(),
        ]);

        if ($request->ajax() || $request->wantsJson()) {
            $comment->load('author');

            return [
                'success' => true,
                'msg' => __('lang_v1.success'),
                'html' => view('repair::job_sheet.partials.comment_row', compact('comment'))->render(),
            ];
        }

        return redirect()
            ->action([JobSheetController::class, 'show'], [$job_sheet->id])
            ->with('status', ['success' => true, 'msg' => __('lang_v1.success')]);
    }

    /**
     * Soft-delete a comment (author or admin).
     */
    public function destroy(int $job_sheet_id, int $comment_id)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertJobSheetAccess($business_id);

        $job_sheet = $this->findAccessibleJobSheet($business_id, $job_sheet_id);
        $comment = JobSheetComment::where('business_id', $business_id)
            ->where('job_sheet_id', $job_sheet->id)
            ->findOrFail($comment_id);

        if (! $comment->canBeDeletedBy(auth()->user())) {
            abort(403, 'Unauthorized action.');
        }

        $comment->delete();

        if (request()->ajax() || request()->wantsJson()) {
            return [
                'success' => true,
                'msg' => __('lang_v1.success'),
            ];
        }

        return redirect()
            ->action([JobSheetController::class, 'show'], [$job_sheet->id])
            ->with('status', ['success' => true, 'msg' => __('lang_v1.success')]);
    }
}
