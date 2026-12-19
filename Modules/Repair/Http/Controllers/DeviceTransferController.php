<?php

namespace Modules\Repair\Http\Controllers;

use App\BusinessLocation;
use App\Utils\ModuleUtil;
use App\Utils\Util;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Repair\Entities\DeviceTransfer;
use Modules\Repair\Entities\ExternalLocation;
use Modules\Repair\Entities\JobSheet;

class DeviceTransferController extends Controller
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

    private function assertCanMutate(int $business_id): void
    {
        if (! (auth()->user()->can('superadmin')
            || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module')
                && (auth()->user()->can('job_sheet.edit')
                    || $this->commonUtil->is_admin(auth()->user(), $business_id))))) {
            abort(403, 'Unauthorized action.');
        }
    }

    private function isPrivileged(int $business_id): bool
    {
        $user = auth()->user();

        return $user->can('superadmin') || $this->commonUtil->is_admin($user, $business_id);
    }

    private function assertRepairModule(int $business_id): void
    {
        if (! (auth()->user()->can('superadmin')
            || $this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module'))) {
            abort(403, 'Unauthorized action.');
        }
    }

    private function findAccessibleJobSheet(int $business_id, int $job_sheet_id): JobSheet
    {
        $query = JobSheet::where('business_id', $business_id);

        if (! ($this->isPrivileged($business_id) || auth()->user()->can('job_sheet.view_all'))) {
            $user_id = auth()->user()->id;
            $query->where(function ($q) use ($user_id) {
                $q->where('repair_job_sheets.service_staff', $user_id)
                    ->orWhere('repair_job_sheets.created_by', $user_id);
            });
        }

        return $query->findOrFail($job_sheet_id);
    }

    private function findJobSheetForReceive(int $business_id, int $job_sheet_id): JobSheet
    {
        $query = JobSheet::where('business_id', $business_id);
        $user = auth()->user();

        if (! ($this->isPrivileged($business_id) || $user->can('job_sheet.view_all'))) {
            $user_id = $user->id;
            $permitted = $user->permitted_locations();
            $query->where(function ($q) use ($user_id, $permitted, $user) {
                $q->where('repair_job_sheets.service_staff', $user_id)
                    ->orWhere('repair_job_sheets.created_by', $user_id)
                    ->orWhereHas('transfers', function ($tq) use ($user, $permitted) {
                        $tq->where('status', DeviceTransfer::STATUS_IN_TRANSIT)
                            ->where(function ($open) use ($user, $permitted) {
                                $open->where(function ($external) use ($user) {
                                    $external->where('to_type', DeviceTransfer::TYPE_EXTERNAL)
                                        ->where('sent_by', $user->id);
                                })->orWhere(function ($internal) use ($permitted) {
                                    $internal->where('to_type', DeviceTransfer::TYPE_INTERNAL);
                                    if ($permitted !== 'all') {
                                        $internal->whereIn('to_location_id', ! empty($permitted) ? $permitted : [0]);
                                    }
                                });
                            });
                    });
            });
        }

        return $query->findOrFail($job_sheet_id);
    }

    private function assertCanConfirmReceive(int $business_id, DeviceTransfer $transfer): void
    {
        $this->assertRepairModule($business_id);

        if (! $transfer->userCanConfirmReceive(auth()->user(), $this->isPrivileged($business_id))) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * Modal to start a device transfer.
     */
    public function create(int $job_sheet_id)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertJobSheetAccess($business_id);
        $this->assertCanMutate($business_id);

        $job_sheet = $this->findAccessibleJobSheet($business_id, $job_sheet_id);
        $job_sheet->load(['currentLocation', 'currentExternalLocation', 'businessLocation', 'openTransfer']);

        if ($job_sheet->openTransfer) {
            return response()->json([
                'success' => false,
                'msg' => __('repair::lang.transfer_already_open'),
            ], 422);
        }

        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $external_locations = ExternalLocation::forDropdown($business_id, true);
        $current_place = $job_sheet->effectiveCurrentPlace();

        return view('repair::job_sheet.partials.transfer_create_modal')
            ->with(compact('job_sheet', 'business_locations', 'external_locations', 'current_place'));
    }

    /**
     * Start a transfer (device leaves current place → in_transit).
     */
    public function store(Request $request, int $job_sheet_id)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertJobSheetAccess($business_id);
        $this->assertCanMutate($business_id);

        $job_sheet = $this->findAccessibleJobSheet($business_id, $job_sheet_id);
        $job_sheet->load(['currentLocation', 'currentExternalLocation', 'businessLocation']);

        if (DeviceTransfer::where('job_sheet_id', $job_sheet->id)->inTransit()->exists()) {
            return redirect()->back()->with('status', [
                'success' => false,
                'msg' => __('repair::lang.transfer_already_open'),
            ]);
        }

        $validated = $request->validate([
            'to_type' => 'required|in:internal,external',
            'to_location_id' => 'nullable|integer',
            'to_external_location_id' => 'nullable|integer',
            'send_note' => 'nullable|string|max:2000',
        ]);

        $to_type = $validated['to_type'];
        $to_location_id = null;
        $to_external_location_id = null;

        if ($to_type === DeviceTransfer::TYPE_INTERNAL) {
            $to_location_id = (int) ($validated['to_location_id'] ?? 0);
            $exists = BusinessLocation::where('business_id', $business_id)->where('id', $to_location_id)->exists();
            if (! $exists) {
                return redirect()->back()->with('status', [
                    'success' => false,
                    'msg' => __('repair::lang.invalid_transfer_destination'),
                ]);
            }
        } else {
            $to_external_location_id = (int) ($validated['to_external_location_id'] ?? 0);
            $exists = ExternalLocation::forBusiness($business_id)->active()->where('id', $to_external_location_id)->exists();
            if (! $exists) {
                return redirect()->back()->with('status', [
                    'success' => false,
                    'msg' => __('repair::lang.invalid_transfer_destination'),
                ]);
            }
        }

        $from = $job_sheet->effectiveCurrentPlace();
        if (empty($from['id'])) {
            return redirect()->back()->with('status', [
                'success' => false,
                'msg' => __('repair::lang.invalid_transfer_origin'),
            ]);
        }

        // Block no-op transfers to the same place.
        if ($from['type'] === $to_type
            && (int) $from['id'] === (int) ($to_type === DeviceTransfer::TYPE_INTERNAL ? $to_location_id : $to_external_location_id)) {
            return redirect()->back()->with('status', [
                'success' => false,
                'msg' => __('repair::lang.transfer_same_place'),
            ]);
        }

        try {
            DB::beginTransaction();

            $transfer = DeviceTransfer::create([
                'business_id' => $business_id,
                'job_sheet_id' => $job_sheet->id,
                'from_type' => $from['type'],
                'from_location_id' => $from['type'] === DeviceTransfer::TYPE_INTERNAL ? $from['id'] : null,
                'from_external_location_id' => $from['type'] === DeviceTransfer::TYPE_EXTERNAL ? $from['id'] : null,
                'to_type' => $to_type,
                'to_location_id' => $to_location_id,
                'to_external_location_id' => $to_external_location_id,
                'status' => DeviceTransfer::STATUS_IN_TRANSIT,
                'sent_by' => auth()->id(),
                'sent_at' => now(),
                'send_note' => $validated['send_note'] ?? null,
            ]);

            activity()
                ->performedOn($job_sheet)
                ->causedBy(auth()->user())
                ->withProperties([
                    'transfer_id' => $transfer->id,
                    'from' => $transfer->fromPlaceName(),
                    'to' => $transfer->toPlaceName(),
                    'update_note' => $validated['send_note'] ?? null,
                ])
                ->log('device_transfer_started');

            DB::commit();

            return redirect()
                ->action([JobSheetController::class, 'show'], [$job_sheet->id])
                ->with('status', ['success' => true, 'msg' => __('repair::lang.transfer_started')]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return redirect()->back()->with('status', [
                'success' => false,
                'msg' => __('messages.something_went_wrong'),
            ]);
        }
    }

    /**
     * Modal to confirm receive.
     */
    public function editReceive(int $job_sheet_id, int $transfer_id)
    {
        $business_id = (int) request()->session()->get('user.business_id');

        $job_sheet = $this->findJobSheetForReceive($business_id, $job_sheet_id);
        $transfer = DeviceTransfer::where('business_id', $business_id)
            ->where('job_sheet_id', $job_sheet->id)
            ->with(['toLocation', 'toExternalLocation', 'fromLocation', 'fromExternalLocation'])
            ->findOrFail($transfer_id);

        $this->assertCanConfirmReceive($business_id, $transfer);

        if (! $transfer->isInTransit()) {
            return response()->json([
                'success' => false,
                'msg' => __('repair::lang.transfer_not_in_transit'),
            ], 422);
        }

        return view('repair::job_sheet.partials.transfer_receive_modal')
            ->with(compact('job_sheet', 'transfer'));
    }

    /**
     * Confirm receive at destination (staff marks receive; for external, optional confirmed-by name).
     */
    public function confirmReceive(Request $request, int $job_sheet_id, int $transfer_id)
    {
        $business_id = (int) request()->session()->get('user.business_id');

        $job_sheet = $this->findJobSheetForReceive($business_id, $job_sheet_id);
        $transfer = DeviceTransfer::where('business_id', $business_id)
            ->where('job_sheet_id', $job_sheet->id)
            ->findOrFail($transfer_id);

        $this->assertCanConfirmReceive($business_id, $transfer);

        if (! $transfer->isInTransit()) {
            return redirect()->back()->with('status', [
                'success' => false,
                'msg' => __('repair::lang.transfer_not_in_transit'),
            ]);
        }

        $rules = [
            'receive_note' => 'nullable|string|max:2000',
            'external_confirmed_by' => 'nullable|string|max:255',
        ];
        if ($transfer->to_type === DeviceTransfer::TYPE_EXTERNAL) {
            $rules['external_confirmed_by'] = 'nullable|string|max:255';
        }
        $validated = $request->validate($rules);

        try {
            DB::beginTransaction();

            $transfer->update([
                'status' => DeviceTransfer::STATUS_RECEIVED,
                'received_by' => auth()->id(),
                'received_at' => now(),
                'receive_note' => $validated['receive_note'] ?? null,
                'external_confirmed_by' => $transfer->to_type === DeviceTransfer::TYPE_EXTERNAL
                    ? ($validated['external_confirmed_by'] ?? null)
                    : null,
            ]);

            $job_sheet->applyCurrentPlace(
                $transfer->to_type,
                $transfer->to_location_id ? (int) $transfer->to_location_id : null,
                $transfer->to_external_location_id ? (int) $transfer->to_external_location_id : null
            );
            $job_sheet->save();

            activity()
                ->performedOn($job_sheet)
                ->causedBy(auth()->user())
                ->withProperties([
                    'transfer_id' => $transfer->id,
                    'to' => $transfer->toPlaceName(),
                    'external_confirmed_by' => $transfer->external_confirmed_by,
                    'update_note' => $validated['receive_note'] ?? null,
                    'updated_current_location' => $transfer->toPlaceName(),
                ])
                ->log('device_transfer_received');

            DB::commit();

            return redirect()
                ->action([JobSheetController::class, 'show'], [$job_sheet->id])
                ->with('status', ['success' => true, 'msg' => __('repair::lang.transfer_receive_confirmed')]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return redirect()->back()->with('status', [
                'success' => false,
                'msg' => __('messages.something_went_wrong'),
            ]);
        }
    }

    /**
     * Cancel an in-transit transfer (device stays at origin).
     */
    public function cancel(Request $request, int $job_sheet_id, int $transfer_id)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertJobSheetAccess($business_id);
        $this->assertCanMutate($business_id);

        $job_sheet = $this->findAccessibleJobSheet($business_id, $job_sheet_id);
        $transfer = DeviceTransfer::where('business_id', $business_id)
            ->where('job_sheet_id', $job_sheet->id)
            ->findOrFail($transfer_id);

        if (! $transfer->isInTransit()) {
            return redirect()->back()->with('status', [
                'success' => false,
                'msg' => __('repair::lang.transfer_not_in_transit'),
            ]);
        }

        try {
            $transfer->update([
                'status' => DeviceTransfer::STATUS_CANCELLED,
            ]);

            activity()
                ->performedOn($job_sheet)
                ->causedBy(auth()->user())
                ->withProperties([
                    'transfer_id' => $transfer->id,
                    'update_note' => $request->input('cancel_note'),
                ])
                ->log('device_transfer_cancelled');

            return redirect()
                ->action([JobSheetController::class, 'show'], [$job_sheet->id])
                ->with('status', ['success' => true, 'msg' => __('repair::lang.transfer_cancelled')]);
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return redirect()->back()->with('status', [
                'success' => false,
                'msg' => __('messages.something_went_wrong'),
            ]);
        }
    }
}
