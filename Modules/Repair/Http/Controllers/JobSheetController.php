<?php

namespace Modules\Repair\Http\Controllers;

use App\Brands;
use App\Business;
use App\BusinessLocation;
use App\Category;
use App\Contact;
use App\CustomerGroup;
use App\Media;
use App\Utils\CashRegisterUtil;
use App\Utils\ContactUtil;
use App\Utils\ModuleUtil;
use App\Utils\ProductUtil;
use App\Utils\Util;
use DB;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Repair\Entities\DeviceModel;
use Modules\Repair\Entities\DeviceTransfer;
use Modules\Repair\Entities\ExternalLocation;
use Modules\Repair\Entities\JobSheet;
use Modules\Repair\Entities\RepairStatus;
use Modules\Repair\Utils\RepairUtil;
use Spatie\Activitylog\Models\Activity;
use Yajra\DataTables\Facades\DataTables;

class JobSheetController extends Controller
{
    /**
     * All Utils instance.
     */
    protected $repairUtil;

    protected $commonUtil;

    protected $cashRegisterUtil;

    protected $moduleUtil;

    protected $contactUtil;

    /**
     * Constructor
     *
     * @return void
     */
    public function __construct(RepairUtil $repairUtil, Util $commonUtil, CashRegisterUtil $cashRegisterUtil, ModuleUtil $moduleUtil,
        ContactUtil $contactUtil, ProductUtil $productUtil)
    {
        $this->repairUtil = $repairUtil;
        $this->commonUtil = $commonUtil;
        $this->cashRegisterUtil = $cashRegisterUtil;
        $this->moduleUtil = $moduleUtil;
        $this->contactUtil = $contactUtil;
        $this->productUtil = $productUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! $this->canAccessJobSheets($business_id)) {
            abort(403, 'Unauthorized action.');
        }

        $is_user_admin = $this->commonUtil->is_admin(auth()->user(), $business_id);

        if (request()->ajax()) {
            $job_sheets = JobSheet::with('invoices')
                    ->leftJoin('contacts', 'repair_job_sheets.contact_id', '=', 'contacts.id')
                    ->leftJoin(
                        'repair_statuses AS rs',
                        'repair_job_sheets.status_id',
                        '=',
                        'rs.id'
                    )
                    ->leftJoin('users as technecian', 'repair_job_sheets.service_staff', '=', 'technecian.id')
                    ->leftJoin(
                        'repair_device_models as rdm',
                        'rdm.id',
                        '=',
                        'repair_job_sheets.device_model_id'
                    )
                    ->leftJoin(
                        'brands AS b',
                        'repair_job_sheets.brand_id',
                        '=',
                        'b.id'
                    )
                    ->leftJoin(
                        'business_locations AS bl',
                        'repair_job_sheets.location_id',
                        '=',
                        'bl.id'
                    )
                    ->leftJoin(
                        'business_locations AS current_bl',
                        'repair_job_sheets.current_location_id',
                        '=',
                        'current_bl.id'
                    )
                    ->leftJoin(
                        'repair_external_locations AS current_ext',
                        'repair_job_sheets.current_external_location_id',
                        '=',
                        'current_ext.id'
                    )
                    ->leftJoin(
                        'categories as device',
                        'device.id',
                        '=',
                        'repair_job_sheets.device_id'
                    )
                    ->leftJoin('users', 'repair_job_sheets.created_by', '=', 'users.id')
                    ->where('repair_job_sheets.business_id', $business_id)
                    ->orderBy('repair_job_sheets.created_at', 'desc')
                    ->select(
                        'delivery_date',
                        'job_sheet_no',
                        DB::raw("CONCAT(COALESCE(technecian.surname, ''),' ',COALESCE(technecian.first_name, ''),' ',COALESCE(technecian.last_name,'')) as technecian"),
                        DB::raw("CONCAT(COALESCE(users.surname, ''),' ',COALESCE(users.first_name, ''),' ',COALESCE(users.last_name,'')) as added_by"),
                        'contacts.name as customer',
                        'contacts.contact_id',
                        'contacts.mobile as mobile',
                        'b.name as brand',
                        'rdm.name as device_model',
                        'serial_no',
                        'estimated_cost',
                        'rs.name as status',
                        'repair_job_sheets.id as id',
                        'repair_job_sheets.created_at as created_at',
                        'service_type',
                        'rs.color as status_color',
                        'bl.name as location',
                        DB::raw('CASE
                            WHEN repair_job_sheets.current_external_location_id IS NOT NULL THEN CONCAT(current_ext.name, \' [ext]\')
                            ELSE COALESCE(current_bl.name, bl.name)
                        END as current_location'),
                        'rs.is_completed_status',
                        'device.name as device',
                        'repair_job_sheets.custom_field_1',
                        'repair_job_sheets.custom_field_2',
                        'repair_job_sheets.custom_field_3',
                        'repair_job_sheets.custom_field_4',
                        'repair_job_sheets.custom_field_5'
                    );

            $this->restrictJobSheetsToUser($job_sheets, $business_id, $is_user_admin);

            // Received-at / intake location
            if (! empty(request()->get('location_id'))) {
                $job_sheets->where('repair_job_sheets.location_id', (int) request()->get('location_id'));
            }

            $this->filterJobSheetsByCurrentPlace($job_sheets, (int) $business_id);


            $start_date = request()->start_date;
            $end_date = request()->end_date;

            if (!empty($start_date) && !empty($end_date)) {
                $start_date = \Carbon::parse($start_date)->startOfDay();
                $end_date = \Carbon::parse($end_date)->endOfDay();
                
                $job_sheets->whereBetween('repair_job_sheets.created_at', [$start_date, $end_date]);
            }

            //filter by customer
            if (! empty(request()->contact_id)) {
                $job_sheets->where('repair_job_sheets.contact_id', request()->contact_id);
            }

            //filter by technecian
            if (! empty(request()->technician)) {
                $job_sheets->where('repair_job_sheets.service_staff', request()->technician);
            }

            // All statuses: dedicated "All" tab, or customer filter view
            $show_all_statuses = request()->boolean('all_statuses')
                || (request()->boolean('customer_all_statuses') && ! empty(request()->contact_id));

            //filter by status (skipped when listing every status)
            if (! $show_all_statuses && ! empty(request()->status_id)) {
                $job_sheets->where('repair_job_sheets.status_id', request()->status_id);
            }

            //filter out mark as completed status (tabs only; all-status views skip this)
            if (! $show_all_statuses) {
                if (request()->get('is_completed_status') === '1') {
                    $job_sheets->where('rs.is_completed_status', 1);
                } else {
                    $job_sheets->where(function ($q) {
                        $q->where('rs.is_completed_status', 0)
                            ->orWhereNull('rs.is_completed_status');
                    });
                }
            }

            return DataTables::of($job_sheets)
                ->addColumn('action', function ($row) {
                    $html = '<div class="btn-group">
                                <button class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline  tw-dw-btn-info tw-w-max dropdown-toggle" type="button"  data-toggle="dropdown" aria-expanded="false">
                                    '.__('messages.action').'
                                    <span class="caret"></span>
                                    <span class="sr-only">
                                    '.__('messages.action').'
                                    </span>
                                </button>';

                    $html .= '<ul class="dropdown-menu dropdown-menu-left" role="menu">';

                    if ($this->canAccessJobSheets((int) request()->session()->get('user.business_id'))) {
                        $html .= '<li>
                                <a href="'.action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'show'], [$row->id]).'" class="cursor-pointer"><i class="fa fa-eye"></i> '.__('messages.view').'
                                </a>
                                </li>';
                    }

                    if (auth()->user()->can('repair.create')) {
                        $html .= '<li>
                                    <a href="'.action([\App\Http\Controllers\SellPosController::class, 'create']).'?sub_type=repair&job_sheet_id='.$row->id.'" class="cursor-pointer"><i class="fas fa-plus-circle"></i> '.__('repair::lang.add_invoice').'
                                    </a>
                                </li>';
                    }

                    if (auth()->user()->can('job_sheet.edit')) {
                        $html .= '<li>
                                    <a href="'.action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'edit'], [$row->id]).'" class="cursor-pointer edit_job_sheet"><i class="fa fa-edit"></i> '.__('messages.edit').'
                                    </a>
                                </li>';

                        $html .= '<li>
                                    <a href="'.action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'addParts'], [$row->id]).'" class="cursor-pointer">
                                        <i class="fas fa-toolbox"></i>
                                        '.__('repair::lang.add_parts').'
                                    </a>
                                </li>';

                        $html .= '<li>
                                    <a href="'.action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'getUploadDocs'], [$row->id]).'" class="cursor-pointer">
                                        <i class="fas fa-file-alt"></i>
                                        '.__('repair::lang.upload_docs').'
                                    </a>
                                </li>';
                    }

                    $html .= '<li>
                                    <a href="'.action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'print'], [$row->id]).'" target="_blank"><i class="fa fa-print"></i> '.__('messages.print').'
                                    </a>
                                </li>';

                    if (auth()->user()->can('job_sheet.create') || auth()->user()->can('job_sheet.edit')) {
                        $html .= '<li>
                                    <a data-href="'.action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'editStatus'], [$row->id]).'" class="cursor-pointer edit_job_sheet_status">
                                        <i class="fa fa-edit"></i>
                                        '.__('repair::lang.change_status').'
                                    </a>
                                </li>';
                    }

                    if (auth()->user()->can('job_sheet.delete')) {
                        $html .= '<li>
                                    <a data-href="'.action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'destroy'], [$row->id]).'"  id="delete_job_sheet" class="cursor-pointer">
                                        <i class="fas fa-trash"></i>
                                        '.__('messages.delete').'
                                    </a>
                                </li>';
                    }

                    $html .= '</ul>
                            </div>';

                    return $html;
                })
                ->editColumn('delivery_date',
                    '
                        @if($delivery_date)
                            {{@format_datetime($delivery_date)}}
                        @endif
                    '
                )
                ->editColumn('created_at',
                    '
                    {{@format_datetime($created_at)}}
                    '
                )
                ->editColumn('service_type', function ($row) {
                    return __('repair::lang.'.$row->service_type);
                })
                ->editColumn('estimated_cost', function ($row) {
                    $cost = '<span class="display_currency total-discount" data-currency_symbol="true" data-orig-value="'.$row->estimated_cost.'">'.$row->estimated_cost.'</span>';

                    return $cost;
                })
                ->editColumn('repair_no', function ($row) {
                    $invoice_no = [];
                    if ($row->invoices->count() > 0) {
                        foreach ($row->invoices as $key => $invoice) {
                            $invoice_no[] = $invoice->invoice_no;
                        }
                    }

                    $add_invoice = '';
                    if (auth()->user()->can('repair.create')) {
                        $add_invoice = '<br><a href="'.action([\App\Http\Controllers\SellPosController::class, 'create']).'?sub_type=repair&job_sheet_id='.$row->id.'" class="cursor-pointer" data-toggle="tooltip" title="'.__('repair::lang.add_invoice').'">
                                <i class="fas fa-plus-circle"></i>
                            </a>';
                    }

                    return implode(', ', $invoice_no).$add_invoice;
                })
                ->editColumn('status', function ($row) {
                    $status_name = $row->status ?? '';
                    $bg = ! empty($row->status_color) ? $row->status_color : '#6c757d';
                    $label_text = $status_name !== '' ? e($status_name) : e(__('product.not_applicable'));

                    $html = '<a data-href="'.action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'editStatus'], [$row->id]).'" class="edit_job_sheet_status cursor-pointer" data-orig-value="'.e($status_name).'" data-status-name="'.e($status_name).'">
                                <span class="label" style="background-color:'.$bg.';">
                                    '.$label_text.'
                                </span>
                            </a>
                        ';

                    return $html;
                })
                ->removeColumn('id')
                ->rawColumns(['action', 'service_type', 'delivery_date', 'repair_no', 'status', 'estimated_cost', 'created_at'])
                ->make(true);
        }

        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $external_locations = ExternalLocation::forDropdown($business_id, false);
        $customers = Contact::customersDropdown($business_id, false);
        $status_dropdown = RepairStatus::forDropdown($business_id);
        $job_sheet_statuses = RepairStatus::where('business_id', $business_id)
            ->orderBy('sort_order', 'asc')
            ->get();
        $service_staffs = $this->commonUtil->serviceStaffDropdown($business_id);

        $user_role_as_service_staff = auth()->user()->roles()
                            ->where('is_service_staff', 1)
                            ->get()
                            ->toArray();
        $is_user_service_staff = false;
        if (! empty($user_role_as_service_staff) && ! $is_user_admin) {
            $is_user_service_staff = true;
        }

        $repair_settings = $this->repairUtil->getRepairSettings($business_id);

        return view('repair::job_sheet.index')
            ->with(compact('business_locations', 'external_locations', 'customers', 'status_dropdown', 'service_staffs', 'is_user_service_staff', 'repair_settings', 'job_sheet_statuses'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && auth()->user()->can('job_sheet.create')))) {
            abort(403, 'Unauthorized action.');
        }

        $repair_statuses = RepairStatus::getRepairSatuses($business_id);
        $device_models = DeviceModel::forDropdown($business_id);
        $brands = Brands::forDropdown($business_id, false, true);
        $devices = Category::forDropdown($business_id, 'device');
        $repair_settings = $this->repairUtil->getRepairSettings($business_id);
        $business_locations = BusinessLocation::forDropdown($business_id);
        $types = Contact::getContactTypes();
        $customer_groups = CustomerGroup::forDropdown($business_id);
        $walk_in_customer = $this->contactUtil->getWalkInCustomer($business_id);
        $default_status = '';
        if (! empty($repair_settings['default_status'])) {
            $default_status = $repair_settings['default_status'];
        }

        //get service staff(technecians)
        $technecians = [];
        if ($this->commonUtil->isModuleEnabled('service_staff')) {
            $technecians = $this->commonUtil->serviceStaffDropdown($business_id);
        }

        return view('repair::job_sheet.create')
            ->with(compact('repair_statuses', 'device_models', 'brands', 'devices', 'default_status', 'technecians', 'business_locations', 'types', 'customer_groups', 'walk_in_customer', 'repair_settings'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  Request  $request
     * @return Response
     */
    public function store(Request $request)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && auth()->user()->can('job_sheet.create')))) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $input = $request->only('contact_id', 'service_type', 'brand_id', 'device_id', 'device_model_id', 'security_pwd', 'security_pattern', 'serial_no', 'status_id', 'delivery_date', 'estimated_cost', 'product_configuration', 'defects', 'product_condition', 'service_staff', 'location_id', 'current_location_id', 'pick_up_on_site_addr', 'comment_by_ss', 'custom_field_1', 'custom_field_2', 'custom_field_3', 'custom_field_4', 'custom_field_5');

            if (! empty($input['delivery_date'])) {
                $input['delivery_date'] = $this->commonUtil->uf_date($input['delivery_date'], true);
            }

            if (! empty($input['estimated_cost'])) {
                $input['estimated_cost'] = $this->commonUtil->num_uf($input['estimated_cost']);
            }

            if (! empty($request->input('repair_checklist'))) {
                $input['checklist'] = $request->input('repair_checklist');
            }

            $input['current_location_id'] = $this->resolveJobSheetCurrentLocationId(
                $business_id,
                $input['current_location_id'] ?? null,
                $input['location_id'] ?? null
            );
            $input['current_external_location_id'] = null;

            DB::beginTransaction();

            //Generate reference number
            $ref_count = $this->commonUtil->setAndGetReferenceCount('job_sheet', $business_id);
            $business = Business::find($business_id);
            $repair_settings = json_decode($business->repair_settings, true);

            $job_sheet_prefix = '';
            if (isset($repair_settings['job_sheet_prefix'])) {
                $job_sheet_prefix = $repair_settings['job_sheet_prefix'];
            }

            $input['job_sheet_no'] = $this->commonUtil->generateReferenceNumber('job_sheet', $ref_count, null, $job_sheet_prefix);

            $input['created_by'] = $request->user()->id;
            $input['business_id'] = $business_id;

            $job_sheet = JobSheet::create($input);

            //upload media
            Media::uploadMedia($business_id, $job_sheet, $request, 'images');

            if (! empty($request->input('send_notification')) && in_array('sms', $request->input('send_notification'))) {
                $status = RepairStatus::where('business_id', $business_id)
                            ->find($job_sheet->status_id);
                if (! empty($status->sms_template)) {
                    $this->repairUtil->sendJobSheetUpdateSmsNotification($status->sms_template, $job_sheet);
                }
            }

            if (! empty($request->input('send_notification')) && in_array('email', $request->input('send_notification'))) {
                $status = RepairStatus::where('business_id', $business_id)
                            ->find($job_sheet->status_id);
                $notification = [
                    'subject' => $status->email_subject,
                    'body' => $status->email_body,
                ];

                //Set email configuration
                $notificationUtil = new \App\Utils\NotificationUtil();
                $notificationUtil->configureEmail();

                if (! empty($status->email_subject) && ! empty($status->email_body)) {
                    $this->repairUtil->sendJobSheetUpdateEmailNotification($notification, $job_sheet);
                }
            }

            DB::commit();

            if (! empty($request->input('submit_type')) && $request->input('submit_type') == 'save_and_add_parts') {
                return redirect()
                ->action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'addParts'], [$job_sheet->id])
                ->with('status', ['success' => true,
                    'msg' => __('lang_v1.success'), ]);
            } elseif (! empty($request->input('submit_type')) && $request->input('submit_type') == 'save_and_upload_docs') {
                return redirect()
                    ->action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'getUploadDocs'], [$job_sheet->id])
                    ->with('status', ['success' => true, 'msg' => __('lang_v1.success')]);
            }

            return redirect()
                ->action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'show'], [$job_sheet->id])
                ->with('status', ['success' => true,
                    'msg' => __('lang_v1.success'), ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return redirect()->back()
                ->with('status', ['success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ]);
        }
    }

    /**
     * Show the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function show($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! $this->canAccessJobSheets($business_id)) {
            abort(403, 'Unauthorized action.');
        }

        $query = JobSheet::with('customer',
                        'customer.business', 'technician',
                        'status', 'Brand', 'Device', 'deviceModel', 'businessLocation', 'currentLocation',
                        'currentExternalLocation', 'openTransfer', 'openTransfer.sentBy',
                        'openTransfer.toLocation', 'openTransfer.toExternalLocation',
                        'openTransfer.fromLocation', 'openTransfer.fromExternalLocation',
                        'invoices', 'media')
                        ->where('business_id', $business_id);

        $this->restrictJobSheetsToUser($query, $business_id, $this->commonUtil->is_admin(auth()->user(), $business_id));

        $job_sheet = $query->findOrFail($id);

        $parts = $job_sheet->getPartsUsed();

        $business = Business::find($business_id);
        $repair_settings = json_decode($business->repair_settings, true);
        $jobsheet_settings = ! empty($business->repair_jobsheet_settings) ?
        json_decode($business->repair_jobsheet_settings, true) : [];

        $activities = Activity::forSubject($job_sheet)
           ->with(['causer', 'subject'])
           ->latest()
           ->get();

        $transfers = $job_sheet->transfers()
            ->with(['sentBy', 'receivedBy', 'fromLocation', 'fromExternalLocation', 'toLocation', 'toExternalLocation'])
            ->orderByDesc('id')
            ->get();

        $comments = $job_sheet->comments()
            ->with('author')
            ->orderBy('created_at')
            ->get();

        $is_admin = $this->commonUtil->is_admin(auth()->user(), $business_id);
        $current_place = $job_sheet->effectiveCurrentPlace();

        return view('repair::job_sheet.show')
            ->with(compact(
                'job_sheet',
                'repair_settings',
                'parts',
                'activities',
                'jobsheet_settings',
                'transfers',
                'comments',
                'is_admin',
                'current_place'
            ));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function edit($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && auth()->user()->can('job_sheet.edit')))) {
            abort(403, 'Unauthorized action.');
        }

        $job_sheet = JobSheet::where('business_id', $business_id)
                    ->with(['businessLocation', 'customer', 'currentLocation', 'currentExternalLocation'])
                    ->findOrFail($id);

        $repair_statuses = RepairStatus::getRepairSatuses($business_id);
        $device_models = DeviceModel::forDropdown($business_id);
        $brands = Brands::forDropdown($business_id, false, true);
        $devices = Category::forDropdown($business_id, 'device');
        $repair_settings = $this->repairUtil->getRepairSettings($business_id);
        $types = Contact::getContactTypes();
        $customer_groups = CustomerGroup::forDropdown($business_id);
        $default_status = '';
        if (! empty($repair_settings['default_status'])) {
            $default_status = $repair_settings['default_status'];
        }

        //get service staff(technecians)
        $technecians = [];
        if ($this->commonUtil->isModuleEnabled('service_staff')) {
            $technecians = $this->commonUtil->serviceStaffDropdown($business_id);
        }

        $business_locations = BusinessLocation::forDropdown($business_id, false);

        return view('repair::job_sheet.edit')
            ->with(compact('job_sheet', 'repair_statuses', 'device_models', 'brands', 'devices', 'default_status', 'technecians', 'types', 'customer_groups', 'repair_settings', 'business_locations'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return Response
     */
    public function update(Request $request, $id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && auth()->user()->can('job_sheet.edit')))) {
            abort(403, 'Unauthorized action.');
        }

        try {
            // current_location_id / current_external_location_id are updated only via device transfers.
            $input = $request->only('contact_id', 'service_type', 'brand_id', 'device_id', 'device_model_id', 'security_pwd', 'security_pattern', 'serial_no', 'status_id', 'delivery_date', 'estimated_cost', 'product_configuration', 'defects', 'product_condition', 'service_staff', 'pick_up_on_site_addr', 'comment_by_ss', 'custom_field_1', 'custom_field_2', 'custom_field_3', 'custom_field_4', 'custom_field_5');

            if (! empty($input['delivery_date'])) {
                $input['delivery_date'] = $this->commonUtil->uf_date($input['delivery_date'], true);
            }

            if (! empty($input['estimated_cost'])) {
                $input['estimated_cost'] = $this->commonUtil->num_uf($input['estimated_cost']);
            }

            if (! empty($request->input('repair_checklist'))) {
                $input['checklist'] = $request->input('repair_checklist');
            } else {
                $input['checklist'] = [];
            }

            DB::beginTransaction();

            $job_sheet = JobSheet::where('business_id', $business_id)
                            ->findOrFail($id);

            $job_sheet->update($input);

            //upload media
            Media::uploadMedia($business_id, $job_sheet, $request, 'images');

            if (! empty($request->input('send_notification')) && in_array('sms', $request->input('send_notification'))) {
                $status = RepairStatus::where('business_id', $business_id)
                            ->find($job_sheet->status_id);
                if (! empty($status->sms_template)) {
                    $this->repairUtil->sendJobSheetUpdateSmsNotification($status->sms_template, $job_sheet);
                }
            }

            if (! empty($request->input('send_notification')) && in_array('email', $request->input('send_notification'))) {
                $status = RepairStatus::where('business_id', $business_id)
                            ->find($job_sheet->status_id);
                $notification = [
                    'subject' => $status->email_subject,
                    'body' => $status->email_body,
                ];

                //Set email configuration
                $notificationUtil = new \App\Utils\NotificationUtil();
                $notificationUtil->configureEmail();

                if (! empty($status->email_subject) && ! empty($status->email_body)) {
                    $this->repairUtil->sendJobSheetUpdateEmailNotification($notification, $job_sheet);
                }
            }

            DB::commit();

            if (! empty($request->input('submit_type')) && $request->input('submit_type') == 'save_and_add_parts') {
                return redirect()
                ->action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'addParts'], [$job_sheet->id])
                ->with('status', ['success' => true,
                    'msg' => __('lang_v1.success'), ]);
            } elseif (! empty($request->input('submit_type')) && $request->input('submit_type') == 'save_and_upload_docs') {
                return redirect()
                    ->action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'getUploadDocs'], [$job_sheet->id])
                    ->with('status', ['success' => true, 'msg' => __('lang_v1.success')]);
            }

            return redirect()
                ->action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'show'], [$job_sheet->id])
                ->with('status', ['success' => true,
                    'msg' => __('lang_v1.success'), ]);
        } catch (\Exception $e) {
            DB::rollBack();

            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return redirect()->back()
                ->with('status', ['success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ]);
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function destroy($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && auth()->user()->can('job_sheet.delete')))) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            try {
                $job_sheet = JobSheet::where('business_id', $business_id)
                    ->findOrFail($id);

                $job_sheet->delete();
                $job_sheet->media()->delete();

                $output = ['success' => true,
                    'msg' => __('lang_v1.success'),
                ];
            } catch (\Exception $e) {
                $output = ['success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }

    /**
     * Show the form for editing the status
     *
     * @param  int  $id
     * @return Response
     */
    public function editStatus($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.create') || auth()->user()->can('job_sheet.edit'))))) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            $job_sheet = JobSheet::where('business_id', $business_id)->with(['status'])->findOrFail($id);

            $status_dropdown = RepairStatus::forDropdown($business_id, true);
            $status_template_tags = $this->repairUtil->getRepairStatusTemplateTags();
            $business_locations = BusinessLocation::forDropdown($business_id, false);

            return view('repair::job_sheet.partials.edit_status')
                ->with(compact('job_sheet', 'status_dropdown', 'status_template_tags', 'business_locations'));
        }
    }

    private function updateJobsheetStatus($input, $jobsheet_id)
    {
        $job_sheet = JobSheet::where('business_id', $input['business_id'])->findOrFail($jobsheet_id);
        $job_sheet->status_id = $input['status_id'];
        $job_sheet->save();

        $status = RepairStatus::where('business_id', $input['business_id'])->findOrFail($input['status_id']);

        //send job sheet updates
        if (! empty($input['send_sms'])) {
            $sms_body = $input['sms_body'];
            $response = $this->repairUtil->sendJobSheetUpdateSmsNotification($sms_body, $job_sheet);
        }

        if (! empty($input['send_email'])) {
            $subject = $input['email_subject'];
            $body = $input['email_body'];
            $notification = [
                'subject' => $subject,
                'body' => $body,
            ];

            //Set email configuration
            $notificationUtil = new \App\Utils\NotificationUtil();
            $notificationUtil->configureEmail();

            if (! empty($subject) && ! empty($body)) {
                $this->repairUtil->sendJobSheetUpdateEmailNotification($notification, $job_sheet);
            }
        }

        activity()
            ->performedOn($job_sheet)
            ->withProperties([
                'update_note' => $input['update_note'] ?? null,
                'updated_status' => $status->name,
            ])
            ->log('status_changed');
    }

    /**
     * Validate current location belongs to business; default to intake location.
     */
    private function resolveJobSheetCurrentLocationId(int $business_id, $current_location_id, $fallback_location_id): ?int
    {
        $candidate = ! empty($current_location_id) ? (int) $current_location_id : null;
        if (empty($candidate) && ! empty($fallback_location_id)) {
            $candidate = (int) $fallback_location_id;
        }

        if (empty($candidate)) {
            return null;
        }

        $exists = BusinessLocation::where('business_id', $business_id)
            ->where('id', $candidate)
            ->exists();

        if (! $exists) {
            return ! empty($fallback_location_id) ? (int) $fallback_location_id : null;
        }

        return $candidate;
    }

    public function updateStatus(Request $request, $id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.create') || auth()->user()->can('job_sheet.edit'))))) {
            abort(403, 'Unauthorized action.');
        }

        if ($request->ajax()) {
            try {
                $input = $request->only([
                    'status_id',
                    'update_note',
                ]);

                $input['business_id'] = $business_id;

                if (! empty($request->input('send_sms'))) {
                    $input['send_sms'] = true;
                    $input['sms_body'] = $request->input('sms_body');
                }
                if (! empty($request->input('send_email'))) {
                    $input['send_email'] = true;
                    $input['email_body'] = $request->input('email_body');
                    $input['email_subject'] = $request->input('email_subject');
                }
                $status_id = $request->input('status_id');
                $status = RepairStatus::find($status_id);

                if (empty($status)) {
                    return [
                        'success' => false,
                        'msg' => __('messages.something_went_wrong'),
                    ];
                }

                // Completed statuses are deferred only when continuing to Add Parts.
                // Plain "Update" must persist immediately (previously returned success
                // after session stash only, so the modal closed with no DB change).
                $deferComplete = $status->is_completed_status == 1
                    && ! empty($request->input('defer_complete'));

                if ($deferComplete) {
                    $input['job_sheet_id'] = $id;
                    $request->session()->put('repair_status_update_data', $input);

                    return [
                        'success' => true,
                        'msg' => __('lang_v1.success'),
                    ];
                }

                $request->session()->forget('repair_status_update_data');
                $this->updateJobsheetStatus($input, $id);

                $output = [
                    'success' => true,
                    'msg' => __('lang_v1.success'),
                ];
            } catch (\Exception $e) {
                $output = [
                    'success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }

    public function deleteJobSheetImage(Request $request, $id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.view_assigned') || auth()->user()->can('job_sheet.view_all') || auth()->user()->can('job_sheet.create'))))) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            try {
                Media::deleteMedia($business_id, $id);

                $output = ['success' => true,
                    'msg' => __('lang_v1.success'),
                ];
            } catch (\Exception $e) {
                $output = ['success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }

    public function addParts($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.create') || auth()->user()->can('job_sheet.edit'))))) {
            abort(403, 'Unauthorized action.');
        }

        $status_update_data = request()->session()->get('repair_status_update_data');

        $job_sheet = JobSheet::where('business_id', $business_id)->findOrFail($id);

        $parts = $job_sheet->getPartsUsed();

        $status_dropdown = RepairStatus::forDropdown($business_id, true);
        $status_template_tags = $this->repairUtil->getRepairStatusTemplateTags();
        $business_locations = BusinessLocation::forDropdown($business_id, false);

        return view('repair::job_sheet.add_parts')
            ->with(compact('job_sheet', 'parts', 'status_update_data', 'status_dropdown', 'status_template_tags', 'business_locations'));
    }

    public function saveParts(Request $request, $id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.create') || auth()->user()->can('job_sheet.edit'))))) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $parts = $request->input('parts');
            $job_sheet = JobSheet::where('business_id', $business_id)->findOrFail($id);
            $job_sheet->parts = ! empty($parts) ? $parts : null;
            $job_sheet->save();

            if (! empty($request->session()->get('repair_status_update_data')) && ! empty($request->input('status_id'))) {
                $input = $request->only([
                    'status_id',
                    'update_note',
                ]);

                $input['business_id'] = $business_id;

                if (! empty($request->input('send_sms'))) {
                    $input['send_sms'] = true;
                    $input['sms_body'] = $request->input('sms_body');
                }
                if (! empty($request->input('send_email'))) {
                    $input['send_email'] = true;
                    $input['email_body'] = $request->input('email_body');
                    $input['email_subject'] = $request->input('email_subject');
                }

                $this->updateJobsheetStatus($input, $job_sheet->id);

                $request->session()->forget('repair_status_update_data');
            }

            $output = ['success' => true,
                'msg' => __('lang_v1.success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
        }

        return redirect()
                ->action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'show'], [$job_sheet->id])
                ->with('status', ['success' => true,
                    'msg' => __('lang_v1.success'), ]);
    }

    public function jobsheetPartRow(Request $request)
    {
        if (request()->ajax()) {
            $variation_id = $request->input('variation_id');

            $business_id = $request->session()->get('user.business_id');
            $product = $this->productUtil->getDetailsFromVariation($variation_id, $business_id);

            $variation_name = $product->product_name.' - '.$product->sub_sku;
            $variation_id = $product->variation_id;
            $quantity = 1;
            $unit = $product->unit;

            return view('repair::job_sheet.partials.job_sheet_part_row')
            ->with(compact('variation_name', 'variation_id', 'quantity', 'unit'));
        }
    }

    /**
     * Show the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function print($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.view_assigned') || auth()->user()->can('job_sheet.view_all') || auth()->user()->can('job_sheet.create'))))) {
            abort(403, 'Unauthorized action.');
        }

        $query = JobSheet::with('customer',
                        'customer.business', 'technician',
                        'status', 'Brand', 'Device', 'deviceModel', 'businessLocation', 'invoices', 'media')
                        ->where('business_id', $business_id);

        //if user is not admin or didn't have permission `job_sheet.view_all` get only assgined/created_by job sheet
        if (! ($this->commonUtil->is_admin(auth()->user(), $business_id) || auth()->user()->can('job_sheet.view_all'))) {
            $user_id = auth()->user()->id;
            $query->where(function ($q) use ($user_id) {
                $q->where('repair_job_sheets.service_staff', $user_id)
                    ->orWhere('repair_job_sheets.created_by', $user_id);
            });
        }

        $job_sheet = $query->findOrFail($id);

        $parts = $job_sheet->getPartsUsed();

        $business = Business::find($business_id);
        $repair_settings = json_decode($business->repair_settings, true);

        $jobsheet_settings = ! empty($business->repair_jobsheet_settings) ?
        json_decode($business->repair_jobsheet_settings, true) : [];

        $html = view('repair::job_sheet.print_pdf')
            ->with(compact('job_sheet', 'repair_settings', 'parts', 'jobsheet_settings'))->render();
        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'),
            'mode' => 'utf-8',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoVietnamese' => true,
            'autoArabic' => true,
            'margin_top' => 8,
            'margin_bottom' => 8,
        ]);
        $mpdf->useSubstitutions = true;
        $mpdf->SetTitle(__('repair::lang.job_sheet').' | '.$job_sheet->job_sheet_no);
        $mpdf->WriteHTML($html);
        $mpdf->Output('job_sheet.pdf', 'I');

        return view('repair::job_sheet.print_pdf')
            ->with(compact('job_sheet', 'repair_settings', 'parts'));
    }

    /**
     * Print label.
     *
     * @param  int  $id
     * @return Response
     */
    public function printLabel($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.view_assigned') || auth()->user()->can('job_sheet.view_all') || auth()->user()->can('job_sheet.create'))))) {
            abort(403, 'Unauthorized action.');
        }

        $query = JobSheet::with(
            'customer',
            'customer.business',
            'technician',
            'status',
            'Brand',
            'Device',
            'deviceModel',
            'businessLocation',
            'createdBy'
        )
            ->where('business_id', $business_id);

        //if user is not admin or didn't have permission `job_sheet.view_all` get only assgined/created_by job sheet
        if (! ($this->commonUtil->is_admin(auth()->user(), $business_id) || auth()->user()->can('job_sheet.view_all'))) {
            $user_id = auth()->user()->id;
            $query->where(function ($q) use ($user_id) {
                $q->where('repair_job_sheets.service_staff', $user_id)
                    ->orWhere('repair_job_sheets.created_by', $user_id);
            });
        }

        $job_sheet = $query->findOrFail($id);

        $business = Business::find($business_id);
        $repair_settings = json_decode($business->repair_settings, true);

        $jobsheet_settings = ! empty($business->repair_jobsheet_settings) ?
            json_decode($business->repair_jobsheet_settings, true) : [];

        $label_width = isset($jobsheet_settings['label_width']) ? $jobsheet_settings['label_width'] : 75;
        $label_height = isset($jobsheet_settings['label_height']) ? $jobsheet_settings['label_height'] : 50;

        $html = view('repair::job_sheet.print_label')
        ->with(compact('job_sheet', 'repair_settings', 'jobsheet_settings'))->render();
        $mpdf = new \Mpdf\Mpdf([
            'format' => [$label_width, $label_height],
            'tempDir' => public_path('uploads/temp'),
            'mode' => 'utf-8',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoVietnamese' => true,
            'autoArabic' => true,
            'margin_top' => 4,
            'margin_left' => 4,
            'margin_right' => 4,
            'margin_bottom' => 4,
        ]);
        $mpdf->useSubstitutions = true;
        $mpdf->SetTitle(__('repair::lang.job_sheet_label').' | '.$job_sheet->job_sheet_no);
        $mpdf->WriteHTML($html);
        $mpdf->Output('job_sheet_label.pdf', 'I');
    }

    public function getUploadDocs($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.create') || auth()->user()->can('job_sheet.edit'))))) {
            abort(403, 'Unauthorized action.');
        }

        $job_sheet = JobSheet::with(['media'])
                        ->where('business_id', $business_id)
                        ->findOrFail($id);

        return view('repair::job_sheet.upload_doc', compact('job_sheet'));
    }

    public function postUploadDocs(Request $request)
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && (auth()->user()->can('job_sheet.create') || auth()->user()->can('job_sheet.edit'))))) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $images = json_decode($request->input('images'), true);

            $job_sheet = JobSheet::where('business_id', $business_id)
                        ->findOrFail($request->input('job_sheet_id'));

            if (! empty($images) && ! empty($job_sheet)) {
                Media::attachMediaToModel($job_sheet, $business_id, $images);
            }

            $output = ['success' => true,
                'msg' => __('lang_v1.success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return redirect()
            ->action([\Modules\Repair\Http\Controllers\JobSheetController::class, 'show'], [$job_sheet->id])
            ->with('status', ['success' => true,
                'msg' => __('lang_v1.success'), ]);
    }

    private function canAccessJobSheets(int $business_id): bool
    {
        $user = auth()->user();
        if ($user->can('superadmin')) {
            return true;
        }

        if (! $this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module')) {
            return false;
        }

        if ($user->can('job_sheet.view_assigned')
            || $user->can('job_sheet.view_all')
            || $user->can('job_sheet.create')
            || $user->can('job_sheet.edit')
            || $this->commonUtil->is_admin($user, $business_id)) {
            return true;
        }

        $permitted = $user->permitted_locations();

        return $permitted === 'all' || ! empty($permitted);
    }

    /**
     * Filter the job-sheet list by where the device currently is (internal or external).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     */
    private function filterJobSheetsByCurrentPlace($query, int $business_id): void
    {
        $place = (string) request()->get('current_place', '');
        if ($place === '' || ! preg_match('/^(internal|external):(\d+)$/', $place, $matches)) {
            return;
        }

        $place_id = (int) $matches[2];

        if ($matches[1] === 'external') {
            $exists = ExternalLocation::forBusiness($business_id)->where('id', $place_id)->exists();
            if (! $exists) {
                $query->whereRaw('1 = 0');

                return;
            }

            $query->where('repair_job_sheets.current_external_location_id', $place_id);

            return;
        }

        $exists = BusinessLocation::where('business_id', $business_id)->where('id', $place_id)->exists();
        if (! $exists) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereNull('repair_job_sheets.current_external_location_id')
            ->where(function ($current) use ($place_id) {
                $current->where('repair_job_sheets.current_location_id', $place_id)
                    ->orWhere(function ($fallback) use ($place_id) {
                        $fallback->whereNull('repair_job_sheets.current_location_id')
                            ->where('repair_job_sheets.location_id', $place_id);
                    });
            });
    }

    /**
     * Limit job sheets to assigned/created rows, plus sheets transferred to a permitted branch.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     */
    private function restrictJobSheetsToUser($query, int $business_id, bool $is_user_admin): void
    {
        $user = auth()->user();

        if (! ($is_user_admin || $user->can('superadmin') || $user->can('job_sheet.view_all'))) {
            $user_id = $user->id;
            $permitted = $user->permitted_locations();
            $query->where(function ($q) use ($user_id, $permitted, $user) {
                $q->where('repair_job_sheets.service_staff', $user_id)
                    ->orWhere('repair_job_sheets.created_by', $user_id)
                    ->orWhereHas('transfers', function ($tq) use ($user, $permitted) {
                        $this->constrainTransfersVisibleToDestination($tq, $user, $permitted);
                    });
            });
        }

        $permitted_locations = $user->permitted_locations();
        if ($permitted_locations != 'all') {
            $query->where(function ($q) use ($permitted_locations) {
                $ids = ! empty($permitted_locations) ? $permitted_locations : [0];
                $q->whereIn('repair_job_sheets.location_id', $ids)
                    ->orWhereIn('repair_job_sheets.current_location_id', $ids)
                    ->orWhereHas('transfers', function ($tq) use ($ids) {
                        $tq->where('to_type', DeviceTransfer::TYPE_INTERNAL)
                            ->whereIn('to_location_id', $ids)
                            ->where('status', DeviceTransfer::STATUS_IN_TRANSIT);
                    });
            });
        }
    }

    /**
     * Destination staff may open a sheet only when it was transferred to their branch.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string|array<int, int>  $permitted
     */
    private function constrainTransfersVisibleToDestination($query, $user, $permitted): void
    {
        $query->where(function ($open) use ($user, $permitted) {
            $open->where(function ($external) use ($user) {
                $external->where('to_type', DeviceTransfer::TYPE_EXTERNAL)
                    ->where('sent_by', $user->id)
                    ->where('status', DeviceTransfer::STATUS_IN_TRANSIT);
            })->orWhere(function ($internal) use ($permitted) {
                $internal->where('to_type', DeviceTransfer::TYPE_INTERNAL)
                    ->where(function ($status) {
                        $status->where('status', DeviceTransfer::STATUS_IN_TRANSIT)
                            ->orWhere(function ($received) {
                                $received->where('status', DeviceTransfer::STATUS_RECEIVED)
                                    ->whereHas('jobSheet', function ($jobSheet) {
                                        $jobSheet->whereColumn(
                                            'repair_job_sheets.current_location_id',
                                            'repair_device_transfers.to_location_id'
                                        );
                                    });
                            });
                    });
                if ($permitted !== 'all') {
                    $internal->whereIn('to_location_id', ! empty($permitted) ? $permitted : [0]);
                }
            });
        });
    }
}
