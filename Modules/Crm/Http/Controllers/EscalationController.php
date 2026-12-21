<?php

namespace Modules\Crm\Http\Controllers;

use App\BusinessLocation;
use App\Contact;
use App\Transaction;
use App\User;
use App\Utils\ModuleUtil;
use App\Utils\Util;
use DB;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Crm\Entities\Escalation;
use Modules\Crm\Entities\EscalationSource;
use Modules\Crm\Entities\EscalationStatusLog;
use Modules\Crm\Support\EscalationCategory;
use Modules\Crm\Utils\EscalationUtil;
use Yajra\DataTables\Facades\DataTables;

class EscalationController extends Controller
{
    protected $commonUtil;

    protected $moduleUtil;

    protected $escalationUtil;

    public function __construct(Util $commonUtil, ModuleUtil $moduleUtil, EscalationUtil $escalationUtil)
    {
        $this->commonUtil = $commonUtil;
        $this->moduleUtil = $moduleUtil;
        $this->escalationUtil = $escalationUtil;
    }

    /**
     * Check CRM module and view permissions.
     */
    protected function authorizeView()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin')
            || $this->moduleUtil->hasThePermissionInSubscription($business_id, 'crm_module'))) {
            abort(403, 'Unauthorized action.');
        }

        if (! auth()->user()->can('crm.escalation.view_all')
            && ! auth()->user()->can('crm.escalation.view_own')) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * Check create permission.
     */
    protected function authorizeCreate()
    {
        $this->authorizeView();

        if (! auth()->user()->can('crm.escalation.create')) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * Check update permission for a specific escalation.
     */
    protected function authorizeUpdate(Escalation $escalation)
    {
        $this->authorizeView();

        if ($escalation->isClosed() && ! auth()->user()->can('crm.escalation.update_all')) {
            abort(403, 'Unauthorized action.');
        }

        if (! $this->escalationUtil->canUserUpdate($escalation)) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * Display a listing of escalations.
     */
    public function index()
    {
        $this->authorizeView();

        $business_id = request()->session()->get('user.business_id');
        $user_id = auth()->user()->id;

        if (request()->ajax()) {
            $query = Escalation::where('crm_escalations.business_id', $business_id)
                ->leftJoin('contacts as c', 'crm_escalations.contact_id', '=', 'c.id')
                ->leftJoin('crm_escalation_sources as src', 'crm_escalations.source_id', '=', 'src.id')
                ->leftJoin('business_locations as bl', 'crm_escalations.location_id', '=', 'bl.id')
                ->leftJoin('transactions as t', 'crm_escalations.transaction_id', '=', 't.id')
                ->leftJoin('users as emp', 'crm_escalations.employee_id', '=', 'emp.id')
                ->leftJoin('users as obs', 'crm_escalations.observer_id', '=', 'obs.id')
                ->leftJoin('users as aud', 'crm_escalations.auditor_id', '=', 'aud.id')
                ->select(
                    'crm_escalations.*',
                    'c.name as customer_name',
                    'c.supplier_business_name',
                    'src.name as source_name',
                    'bl.name as location_name',
                    't.invoice_no',
                    't.ref_no',
                    DB::raw("CONCAT(COALESCE(emp.surname, ''), ' ', COALESCE(emp.first_name, ''), ' ', COALESCE(emp.last_name, '')) as employee_name"),
                    DB::raw("CONCAT(COALESCE(obs.surname, ''), ' ', COALESCE(obs.first_name, ''), ' ', COALESCE(obs.last_name, '')) as observer_name"),
                    DB::raw("CONCAT(COALESCE(aud.surname, ''), ' ', COALESCE(aud.first_name, ''), ' ', COALESCE(aud.last_name, '')) as auditor_name")
                );

            if (! auth()->user()->can('superadmin') && ! auth()->user()->can('crm.escalation.view_all')) {
                $query->where(function ($q) use ($user_id) {
                    $q->where('crm_escalations.employee_id', $user_id)
                        ->orWhere('crm_escalations.observer_id', $user_id)
                        ->orWhere('crm_escalations.auditor_id', $user_id)
                        ->orWhere('crm_escalations.created_by', $user_id);
                });
            }

            if (! empty(request()->input('contact_id'))) {
                $query->where('crm_escalations.contact_id', request()->input('contact_id'));
            }

            if (! empty(request()->input('employee_id'))) {
                $query->where('crm_escalations.employee_id', request()->input('employee_id'));
            }

            if (! empty(request()->input('observer_id'))) {
                $query->where('crm_escalations.observer_id', request()->input('observer_id'));
            }

            if (! empty(request()->input('auditor_id'))) {
                $query->where('crm_escalations.auditor_id', request()->input('auditor_id'));
            }

            if (! empty(request()->input('location_id'))) {
                $query->where('crm_escalations.location_id', request()->input('location_id'));
            }

            if (! empty(request()->input('source_id'))) {
                $query->where('crm_escalations.source_id', request()->input('source_id'));
            }

            if (! empty(request()->input('category')) && EscalationCategory::isValid(request()->input('category'))) {
                $query->where('crm_escalations.category', request()->input('category'));
            }

            if (! empty(request()->input('status'))) {
                $query->where('crm_escalations.status', request()->input('status'));
            }

            if (! empty(request()->input('callbacks_due'))) {
                $query->whereNotNull('crm_escalations.callback_at')
                    ->where('crm_escalations.callback_at', '<=', now())
                    ->whereNotIn('crm_escalations.status', ['closed', 'cancelled']);
            }

            if (! empty(request()->input('start_date')) && ! empty(request()->input('end_date'))) {
                $query->whereDate('crm_escalations.escalated_at', '>=', request()->input('start_date'))
                    ->whereDate('crm_escalations.escalated_at', '<=', request()->input('end_date'));
            }

            return Datatables::of($query)
                ->addColumn('customer', function ($row) {
                    $name = $row->customer_name;
                    if (! empty($row->supplier_business_name)) {
                        $name = $row->supplier_business_name.'<br>'.$name;
                    }

                    return $name;
                })
                ->editColumn('escalated_at', function ($row) {
                    return $this->commonUtil->format_date($row->escalated_at, true);
                })
                ->editColumn('callback_at', function ($row) {
                    return ! empty($row->callback_at)
                        ? $this->commonUtil->format_date($row->callback_at, true)
                        : '';
                })
                ->editColumn('status', function ($row) {
                    $statuses = Escalation::statusDropdown();

                    return $statuses[$row->status] ?? $row->status;
                })
                ->editColumn('category', function ($row) {
                    return EscalationCategory::label($row->category);
                })
                ->addColumn('action', function ($row) {
                    $html = '<div class="btn-group">';
                    $html .= '<a href="'.action([self::class, 'show'], [$row->id]).'" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-info"><i class="fa fa-eye"></i></a>';

                    if ($this->escalationUtil->canUserUpdate($row)) {
                        $html .= ' <a href="'.action([self::class, 'edit'], [$row->id]).'" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary"><i class="fa fa-edit"></i></a>';
                    }

                    if (auth()->user()->can('crm.escalation.delete')) {
                        $html .= ' <button data-href="'.action([self::class, 'destroy'], [$row->id]).'" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-error delete_escalation_button"><i class="fa fa-trash"></i></button>';
                    }

                    $html .= '</div>';

                    return $html;
                })
                ->rawColumns(['customer', 'action', 'callback_at'])
                ->filterColumn('employee_name', function ($query, $keyword) {
                    $query->whereRaw("CONCAT(COALESCE(emp.surname, ''), ' ', COALESCE(emp.first_name, ''), ' ', COALESCE(emp.last_name, '')) like ?", ["%{$keyword}%"]);
                })
                ->filterColumn('observer_name', function ($query, $keyword) {
                    $query->whereRaw("CONCAT(COALESCE(obs.surname, ''), ' ', COALESCE(obs.first_name, ''), ' ', COALESCE(obs.last_name, '')) like ?", ["%{$keyword}%"]);
                })
                ->filterColumn('auditor_name', function ($query, $keyword) {
                    $query->whereRaw("CONCAT(COALESCE(aud.surname, ''), ' ', COALESCE(aud.first_name, ''), ' ', COALESCE(aud.last_name, '')) like ?", ["%{$keyword}%"]);
                })
                ->filterColumn('customer', function ($query, $keyword) {
                    $query->where(function ($q) use ($keyword) {
                        $q->where('c.name', 'like', "%{$keyword}%")
                            ->orWhere('c.supplier_business_name', 'like', "%{$keyword}%");
                    });
                })
                ->filterColumn('source_name', function ($query, $keyword) {
                    $query->where('src.name', 'like', "%{$keyword}%");
                })
                ->filterColumn('location_name', function ($query, $keyword) {
                    $query->where('bl.name', 'like', "%{$keyword}%");
                })
                ->editColumn('invoice_no', function ($row) {
                    return $row->invoice_no ?: ($row->ref_no ?: '');
                })
                ->filterColumn('invoice_no', function ($query, $keyword) {
                    $query->where(function ($q) use ($keyword) {
                        $q->where('t.invoice_no', 'like', "%{$keyword}%")
                            ->orWhere('t.ref_no', 'like', "%{$keyword}%");
                    });
                })
                ->make(true);
        }

        $this->escalationUtil->seedDefaultSources($business_id);

        $locations = BusinessLocation::forDropdown($business_id, true);
        $sources = EscalationSource::forDropdown($business_id, false);
        $statuses = Escalation::statusDropdown(true);
        $users = User::forDropdown($business_id, false);
        $categories = EscalationCategory::dropdown(true);

        return view('crm::escalation.index')
            ->with(compact('locations', 'sources', 'statuses', 'users', 'categories'));
    }

    /**
     * Show the form for creating a new escalation.
     */
    public function create()
    {
        $this->authorizeCreate();

        $business_id = request()->session()->get('user.business_id');
        $this->escalationUtil->seedDefaultSources($business_id);

        $kb_handoff = $this->escalationUtil->kbHandoffFromRequest($business_id);

        $locations = BusinessLocation::forDropdown($business_id);
        $sources = EscalationSource::forDropdown($business_id);
        $categories = EscalationCategory::dropdown();
        $default_employee_id = auth()->user()->id;
        $default_escalated_at = $this->commonUtil->format_date(
            \Carbon\Carbon::now(config('app.timezone')),
            true
        );
        $default_category = $kb_handoff['category'] ?? EscalationCategory::GENERAL;
        $default_source_id = $kb_handoff['source_id'];
        $default_description = $kb_handoff['description'];
        $kb_article_code = $kb_handoff['kb_article_code'];
        $kb_dept = $kb_handoff['kb_dept'];

        return view('crm::escalation.create')
            ->with(compact(
                'locations',
                'sources',
                'categories',
                'default_employee_id',
                'default_escalated_at',
                'default_category',
                'default_source_id',
                'default_description',
                'kb_article_code',
                'kb_dept'
            ));
    }

    /**
     * Store a newly created escalation.
     */
    public function store(Request $request)
    {
        $this->authorizeCreate();

        $business_id = request()->session()->get('user.business_id');

        try {
            $input = $request->only([
                'employee_id', 'contact_id', 'phone', 'escalated_at', 'description',
                'source_id', 'location_id', 'callback_at', 'transaction_id',
                'comment', 'observer_id', 'observer_comment', 'auditor_id',
                'category', 'kb_article_code', 'kb_dept',
            ]);

            if (! EscalationCategory::isValid($input['category'] ?? null)) {
                $output = ['success' => false, 'msg' => __('crm::lang.escalation_category_required')];

                return redirect()->back()->withInput()->with('status', $output);
            }

            $partyError = $this->escalationUtil->categoryPartyError(
                $business_id,
                $input['category'],
                $input['contact_id'] ?? null,
                $input['transaction_id'] ?? null
            );
            if ($partyError) {
                return redirect()->back()->withInput()->with('status', ['success' => false, 'msg' => $partyError]);
            }

            $input = array_merge($input, $this->escalationUtil->kbFieldsFromInput($input));
            $input['business_id'] = $business_id;
            $input['reference_no'] = $this->escalationUtil->generateReferenceNo($business_id);
            $input['created_by'] = auth()->user()->id;
            $input['updated_by'] = auth()->user()->id;
            $input['status'] = 'open';

            if (! empty($input['callback_at'])) {
                $input['status'] = 'callback_scheduled';
            } elseif (! empty($input['observer_id'])) {
                $input['status'] = 'in_review';
            }

            if (empty($input['escalated_at'])) {
                $input['escalated_at'] = \Carbon\Carbon::now(config('app.timezone'))->format('Y-m-d H:i:s');
            } else {
                $input['escalated_at'] = $this->commonUtil->uf_date($input['escalated_at'], true);
            }

            if (! empty($input['callback_at'])) {
                $input['callback_at'] = $this->commonUtil->uf_date($input['callback_at'], true);
            } else {
                $input['callback_at'] = null;
            }

            $input['observer_id'] = ! empty($input['observer_id']) ? $input['observer_id'] : null;
            $input['auditor_id'] = ! empty($input['auditor_id']) ? $input['auditor_id'] : null;
            $input['transaction_id'] = ! empty($input['transaction_id']) ? $input['transaction_id'] : null;

            $escalation = Escalation::create($input);

            EscalationStatusLog::create([
                'escalation_id' => $escalation->id,
                'user_id' => auth()->user()->id,
                'from_status' => null,
                'to_status' => $input['status'],
                'note' => __('crm::lang.escalation_created'),
            ]);

            $output = ['success' => true, 'msg' => __('crm::lang.escalation_added_success')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return redirect()->action([self::class, 'index'])->with('status', $output);
    }

    /**
     * Display the specified escalation.
     */
    public function show($id)
    {
        $this->authorizeView();

        $business_id = request()->session()->get('user.business_id');

        $escalation = Escalation::with([
            'contact', 'employee', 'source', 'location', 'transaction',
            'observer', 'auditor', 'createdBy', 'statusLogs.user',
        ])
            ->where('business_id', $business_id)
            ->findOrFail($id);

        if (! $this->escalationUtil->canUserView($escalation)) {
            abort(403, 'Unauthorized action.');
        }

        $statuses = Escalation::statusDropdown();
        $can_update = $this->escalationUtil->canUserUpdate($escalation);

        return view('crm::escalation.show')
            ->with(compact('escalation', 'statuses', 'can_update'));
    }

    /**
     * Show the form for editing the specified escalation.
     */
    public function edit($id)
    {
        $this->authorizeView();

        $business_id = request()->session()->get('user.business_id');
        $this->escalationUtil->seedDefaultSources($business_id);

        $escalation = Escalation::where('business_id', $business_id)->findOrFail($id);
        $this->authorizeUpdate($escalation);

        $locations = BusinessLocation::forDropdown($business_id);
        $sources = EscalationSource::forDropdown($business_id);
        $categories = EscalationCategory::dropdown();
        $escalated_at_formatted = $this->commonUtil->format_date($escalation->escalated_at, true);
        $callback_at_formatted = ! empty($escalation->callback_at)
            ? $this->commonUtil->format_date($escalation->callback_at, true)
            : null;

        return view('crm::escalation.edit')
            ->with(compact('escalation', 'locations', 'sources', 'categories', 'escalated_at_formatted', 'callback_at_formatted'));
    }

    /**
     * Update the specified escalation.
     */
    public function update(Request $request, $id)
    {
        $this->authorizeView();

        $business_id = request()->session()->get('user.business_id');

        $escalation = Escalation::where('business_id', $business_id)->findOrFail($id);
        $this->authorizeUpdate($escalation);

        try {
            $input = $request->only([
                'employee_id', 'contact_id', 'phone', 'escalated_at', 'description',
                'source_id', 'location_id', 'callback_at', 'transaction_id',
                'comment', 'observer_id', 'observer_comment', 'auditor_id',
                'category',
            ]);

            if (! EscalationCategory::isValid($input['category'] ?? null)) {
                $output = ['success' => false, 'msg' => __('crm::lang.escalation_category_required')];

                return redirect()->back()->withInput()->with('status', $output);
            }

            $partyError = $this->escalationUtil->categoryPartyError(
                $business_id,
                $input['category'],
                $input['contact_id'] ?? null,
                $input['transaction_id'] ?? null
            );
            if ($partyError) {
                return redirect()->back()->withInput()->with('status', ['success' => false, 'msg' => $partyError]);
            }

            if (! auth()->user()->can('crm.escalation.assign_observer')) {
                unset($input['observer_id']);
            }

            if (! auth()->user()->can('crm.escalation.assign_auditor')) {
                unset($input['auditor_id']);
            }

            if (! empty($input['escalated_at'])) {
                $input['escalated_at'] = $this->commonUtil->uf_date($input['escalated_at'], true);
            }

            if (! empty($input['callback_at'])) {
                $input['callback_at'] = $this->commonUtil->uf_date($input['callback_at'], true);
            } else {
                $input['callback_at'] = null;
            }

            $input['observer_id'] = ! empty($input['observer_id']) ? $input['observer_id'] : null;
            $input['auditor_id'] = ! empty($input['auditor_id']) ? $input['auditor_id'] : null;
            $input['transaction_id'] = ! empty($input['transaction_id']) ? $input['transaction_id'] : null;

            $input['updated_by'] = auth()->user()->id;

            $old_status = $escalation->status;
            $escalation->update($input);

            if (! empty($input['callback_at']) && ! in_array($old_status, ['closed', 'cancelled', 'resolved'])) {
                $this->escalationUtil->changeStatus($escalation, 'callback_scheduled');
            } elseif (! empty($input['observer_id']) && $old_status === 'open') {
                $this->escalationUtil->changeStatus($escalation, 'in_review');
            }

            $output = ['success' => true, 'msg' => __('crm::lang.escalation_updated_success')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return redirect()->action([self::class, 'show'], [$id])->with('status', $output);
    }

    /**
     * Remove the specified escalation.
     */
    public function destroy($id)
    {
        if (! auth()->user()->can('crm.escalation.delete')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        try {
            $escalation = Escalation::where('business_id', $business_id)->findOrFail($id);
            $escalation->delete();

            $output = ['success' => true, 'msg' => __('crm::lang.escalation_deleted_success')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }

    /**
     * Update escalation status.
     */
    public function updateStatus(Request $request, $id)
    {
        $this->authorizeView();

        $business_id = request()->session()->get('user.business_id');
        $escalation = Escalation::where('business_id', $business_id)->findOrFail($id);

        if (! $this->escalationUtil->canUserView($escalation)) {
            abort(403, 'Unauthorized action.');
        }

        $to_status = $request->input('status');
        $note = $request->input('note');

        if ($to_status === 'closed' && ! auth()->user()->can('crm.escalation.close')) {
            abort(403, 'Unauthorized action.');
        }

        if ($to_status !== 'closed' && ! $this->escalationUtil->canUserUpdate($escalation)) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $this->escalationUtil->changeStatus($escalation, $to_status, $note);

            $output = ['success' => true, 'msg' => __('crm::lang.escalation_status_updated')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        if ($request->ajax()) {
            return $output;
        }

        return redirect()->action([self::class, 'show'], [$id])->with('status', $output);
    }

    /**
     * AJAX search users for Select2.
     */
    public function searchUsers()
    {
        $this->authorizeView();

        if (! request()->ajax()) {
            abort(404);
        }

        $term = request()->input('q', '');
        if (empty($term)) {
            return json_encode([]);
        }

        $business_id = request()->session()->get('user.business_id');

        $users = User::where('business_id', $business_id)
            ->user()
            ->where('is_cmmsn_agnt', 0)
            ->where(function ($query) use ($term) {
                $query->where('first_name', 'like', '%'.$term.'%')
                    ->orWhere('last_name', 'like', '%'.$term.'%')
                    ->orWhere('surname', 'like', '%'.$term.'%')
                    ->orWhere('username', 'like', '%'.$term.'%');
            })
            ->select(
                'id',
                DB::raw("CONCAT(COALESCE(surname, ''), ' ', COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) as text")
            )
            ->limit(20)
            ->get();

        return response()->json($users);
    }

    /**
     * AJAX search suppliers for accounting escalations.
     */
    public function searchSuppliers()
    {
        $this->authorizeView();

        if (! request()->ajax()) {
            abort(404);
        }

        $term = request()->input('q', '');
        if ($term === '') {
            return response()->json([]);
        }

        $business_id = request()->session()->get('user.business_id');

        $suppliers = Contact::where('contacts.business_id', $business_id)
            ->active()
            ->whereIn('contacts.type', ['supplier', 'both'])
            ->where(function ($query) use ($term) {
                $query->where('contacts.name', 'like', '%'.$term.'%')
                    ->orWhere('supplier_business_name', 'like', '%'.$term.'%')
                    ->orWhere('mobile', 'like', '%'.$term.'%')
                    ->orWhere('contacts.contact_id', 'like', '%'.$term.'%');
            })
            ->select(
                'contacts.id',
                'contacts.name',
                'contacts.mobile',
                'contacts.supplier_business_name',
                DB::raw("IF(contacts.supplier_business_name IS NULL OR contacts.supplier_business_name = '', contacts.name, CONCAT(contacts.supplier_business_name, ' - ', contacts.name)) as text")
            )
            ->limit(20)
            ->get();

        return response()->json($suppliers);
    }

    /**
     * AJAX search invoices for Select2.
     */
    public function searchInvoices()
    {
        $this->authorizeView();

        if (! request()->ajax()) {
            abort(404);
        }

        $term = request()->input('q', '');
        $contact_id = request()->input('contact_id');

        $business_id = request()->session()->get('user.business_id');
        $accounting = EscalationCategory::isAccounting(request()->input('category'));

        $query = Transaction::where('business_id', $business_id);

        if ($accounting) {
            $query->where('type', 'purchase');
        } else {
            $query->where('type', 'sell')
                ->where('status', 'final');
        }

        $permitted_locations = auth()->user()->permitted_locations();
        if ($permitted_locations != 'all') {
            $query->whereIn('location_id', $permitted_locations);
        }

        if (! empty($contact_id)) {
            $query->where('contact_id', $contact_id);
        }

        if (! empty($term)) {
            if ($accounting) {
                $query->where('ref_no', 'like', '%'.$term.'%');
            } else {
                $query->where('invoice_no', 'like', '%'.$term.'%');
            }
        }

        $rows = $query->with('contact')
            ->select('id', 'invoice_no', 'ref_no', 'contact_id', 'final_total', 'transaction_date')
            ->orderBy('transaction_date', 'desc')
            ->limit(20)
            ->get();

        $results = [];
        foreach ($rows as $row) {
            $contact_label = $row->contact->supplier_business_name ?: ($row->contact->name ?? '');
            $number = $accounting ? ($row->ref_no ?: $row->invoice_no) : $row->invoice_no;
            $results[] = [
                'id' => $row->id,
                'text' => $number.' - '.$contact_label,
            ];
        }

        return response()->json($results);
    }
}
