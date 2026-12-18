<?php

namespace Modules\Repair\Http\Controllers;

use App\Utils\ModuleUtil;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Repair\Entities\ExternalLocation;
use Yajra\DataTables\Facades\DataTables;

class ExternalLocationController extends Controller
{
    /**
     * @var ModuleUtil
     */
    protected $moduleUtil;

    public function __construct(ModuleUtil $moduleUtil)
    {
        $this->moduleUtil = $moduleUtil;
    }

    private function assertModuleAccess(int $business_id): void
    {
        if (! (auth()->user()->can('superadmin') || $this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module'))) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * Display a listing of the resource (AJAX DataTables).
     *
     * @return Response
     */
    public function index(Request $request)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertModuleAccess($business_id);

        if ($request->ajax()) {
            $locations = ExternalLocation::forBusiness($business_id)->select('*');

            if ($request->filled('is_active')) {
                $locations->where('is_active', (int) $request->get('is_active'));
            }

            return Datatables::of($locations)
                ->addColumn('action', function ($row) {
                    $html = '<div class="btn-group">
                                <button class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-info tw-w-max dropdown-toggle" type="button" data-toggle="dropdown" aria-expanded="false">
                                    '.__('messages.action').'
                                    <span class="caret"></span>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-left" role="menu">
                                    <li>
                                        <a data-href="'.action([ExternalLocationController::class, 'edit'], [$row->id]).'" class="cursor-pointer edit_external_location">
                                            <i class="fa fa-edit"></i> '.__('messages.edit').'
                                        </a>
                                    </li>
                                    <li>
                                        <a data-href="'.action([ExternalLocationController::class, 'destroy'], [$row->id]).'" class="cursor-pointer delete_external_location">
                                            <i class="fas fa-trash"></i> '.__('messages.delete').'
                                        </a>
                                    </li>
                                </ul>
                            </div>';

                    return $html;
                })
                ->addColumn('contact', function ($row) {
                    $parts = array_filter([$row->contact_name, $row->contact_phone]);

                    return e(implode(' / ', $parts));
                })
                ->editColumn('is_active', function ($row) {
                    return $row->is_active
                        ? '<span class="label label-success">'.__('repair::lang.active').'</span>'
                        : '<span class="label label-default">'.__('repair::lang.inactive').'</span>';
                })
                ->rawColumns(['action', 'is_active'])
                ->make(true);
        }
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create()
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertModuleAccess($business_id);

        return view('repair::external_location.create');
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return Response
     */
    public function store(Request $request)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertModuleAccess($business_id);

        try {
            $input = $request->only(
                'name',
                'landmark',
                'city',
                'state',
                'country',
                'zip_code',
                'contact_name',
                'contact_phone',
                'notes'
            );
            $input['business_id'] = $business_id;
            $input['created_by'] = $request->user()->id;
            $input['is_active'] = $request->boolean('is_active', true);
            $input['name'] = trim((string) ($input['name'] ?? ''));

            if ($input['name'] === '') {
                return [
                    'success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            ExternalLocation::create($input);

            return [
                'success' => true,
                'msg' => __('lang_v1.success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return [
                'success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function edit($id)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertModuleAccess($business_id);

        $location = ExternalLocation::forBusiness($business_id)->findOrFail($id);

        return view('repair::external_location.edit')->with(compact('location'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function update(Request $request, $id)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertModuleAccess($business_id);

        try {
            $location = ExternalLocation::forBusiness($business_id)->findOrFail($id);
            $input = $request->only(
                'name',
                'landmark',
                'city',
                'state',
                'country',
                'zip_code',
                'contact_name',
                'contact_phone',
                'notes'
            );
            $input['is_active'] = $request->boolean('is_active', false);
            $input['name'] = trim((string) ($input['name'] ?? ''));

            if ($input['name'] === '') {
                return [
                    'success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            $location->update($input);

            return [
                'success' => true,
                'msg' => __('lang_v1.success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return [
                'success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }
    }

    /**
     * Remove the specified resource from storage (deactivate preferred; hard delete if unused).
     *
     * @param  int  $id
     * @return Response
     */
    public function destroy($id)
    {
        $business_id = (int) request()->session()->get('user.business_id');
        $this->assertModuleAccess($business_id);

        if (! request()->ajax()) {
            abort(404);
        }

        try {
            $location = ExternalLocation::forBusiness($business_id)->findOrFail($id);
            // Soft-deactivate rather than hard-delete so history stays readable.
            $location->update(['is_active' => false]);

            return [
                'success' => true,
                'msg' => __('lang_v1.success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return [
                'success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }
    }
}
