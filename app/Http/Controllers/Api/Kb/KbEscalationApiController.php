<?php

namespace App\Http\Controllers\Api\Kb;

use App\BusinessLocation;
use App\Contact;
use App\Transaction;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Entities\Escalation;
use Modules\Crm\Entities\EscalationStatusLog;
use Modules\Crm\Support\EscalationCategory;
use Modules\Crm\Utils\EscalationUtil;

class KbEscalationApiController extends Controller
{
    public function __construct(
        private EscalationUtil $escalationUtil,
        private ModuleUtil $moduleUtil
    ) {
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->assertCrmEnabled($user);

        return response()->json([
            'user_id' => (int) $user->id,
            'username' => (string) $user->username,
            'locations' => $this->locationsFor($user),
        ]);
    }

    public function locations(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->assertCrmEnabled($user);

        return response()->json(['data' => $this->locationsFor($user)]);
    }

    public function contacts(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->assertCrmEnabled($user);

        $phone = trim((string) $request->query('phone', $request->query('q', '')));
        $contactId = (int) $request->query('id', 0);
        $category = EscalationCategory::normalize((string) $request->query('category', ''));

        if ($phone === '' && $contactId < 1) {
            return response()->json(['data' => []]);
        }

        $types = EscalationCategory::isAccounting($category)
            ? ['supplier', 'both']
            : ['customer', 'both'];

        $query = Contact::query()
            ->where('contacts.business_id', $user->business_id)
            ->active()
            ->whereIn('contacts.type', $types);

        if ($contactId > 0) {
            $query->where('contacts.id', $contactId);
        } else {
            $digits = preg_replace('/\D+/', '', $phone) ?? '';
            if (strlen($digits) < 3) {
                return response()->json(['data' => []]);
            }

            $escapedPhone = addcslashes($phone, '%_\\');
            $escapedDigits = addcslashes($digits, '%_\\');
            $query->where(function ($inner) use ($escapedPhone, $escapedDigits) {
                $inner->where('contacts.mobile', 'like', '%'.$escapedPhone.'%')
                    ->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(contacts.mobile, ' ', ''), '-', ''), '+', ''), '.', ''), '/', '') LIKE ?",
                        ['%'.$escapedDigits.'%']
                    );
            });
        }

        $rows = $query
            ->select(
                'contacts.id',
                'contacts.name',
                'contacts.mobile',
                'contacts.supplier_business_name',
                'contacts.contact_id',
                'contacts.type'
            )
            ->orderBy('contacts.name')
            ->limit(20)
            ->get()
            ->map(function (Contact $contact) {
                $name = (string) ($contact->supplier_business_name ?: $contact->name);
                $mobile = (string) ($contact->mobile ?? '');
                $label = $mobile !== '' ? $mobile.' - '.$name : $name;

                return [
                    'id' => (int) $contact->id,
                    'name' => (string) $contact->name,
                    'party_name' => $name,
                    'mobile' => $mobile,
                    'label' => $label,
                    'type' => (string) $contact->type,
                ];
            })
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function invoices(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->assertCrmEnabled($user);

        $contactId = (int) $request->query('contact_id', 0);
        if ($contactId < 1) {
            return response()->json(['message' => 'contact_id is required'], 422);
        }

        $category = EscalationCategory::normalize((string) $request->query('category', ''));
        $accounting = EscalationCategory::isAccounting($category);
        $term = trim((string) $request->query('q', ''));

        $query = Transaction::query()
            ->where('business_id', $user->business_id)
            ->where('contact_id', $contactId);

        if ($accounting) {
            $query->where('type', 'purchase');
        } else {
            $query->where('type', 'sell')->where('status', 'final');
        }

        $permitted = $user->permitted_locations($user->business_id);
        if ($permitted != 'all') {
            $query->whereIn('location_id', $permitted);
        }

        if ($term !== '') {
            if ($accounting) {
                $query->where('ref_no', 'like', '%'.$term.'%');
            } else {
                $query->where('invoice_no', 'like', '%'.$term.'%');
            }
        }

        $rows = $query
            ->with(['contact' => function ($contact) {
                $contact->select('id', 'name', 'supplier_business_name');
            }])
            ->select('id', 'invoice_no', 'ref_no', 'contact_id', 'final_total', 'transaction_date')
            ->orderByDesc('transaction_date')
            ->limit(20)
            ->get()
            ->map(function (Transaction $row) use ($accounting) {
                $contactLabel = $row->contact?->supplier_business_name ?: ($row->contact?->name ?? '');
                $number = $accounting ? ($row->ref_no ?: $row->invoice_no) : $row->invoice_no;

                return [
                    'id' => (int) $row->id,
                    'label' => trim($number.' - '.$contactLabel, ' -'),
                    'number' => (string) $number,
                ];
            })
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->assertCrmEnabled($user);

        $input = $request->validate([
            'contact_id' => 'required|integer',
            'phone' => 'required|string|max:50',
            'location_id' => 'required|integer',
            'category' => 'required|string',
            'description' => 'required|string',
            'transaction_id' => 'nullable|integer',
            'kb_article_code' => 'nullable|string|max:40',
            'kb_dept' => 'nullable|string|max:100',
        ]);

        if (! EscalationCategory::isValid($input['category'])) {
            return response()->json(['message' => __('crm::lang.escalation_category_required')], 422);
        }

        if (EscalationCategory::isAccounting($input['category']) && empty($input['transaction_id'])) {
            return response()->json(['message' => __('crm::lang.escalation_accounting_requires_purchase')], 422);
        }

        if (! $this->locationPermitted($user, (int) $input['location_id'])) {
            return response()->json(['message' => 'Location is not permitted'], 422);
        }

        $partyError = $this->escalationUtil->categoryPartyError(
            $user->business_id,
            $input['category'],
            $input['contact_id'],
            $input['transaction_id'] ?? null
        );
        if ($partyError) {
            return response()->json(['message' => $partyError], 422);
        }

        $kbFields = $this->escalationUtil->kbFieldsFromInput($input);
        $source = $this->escalationUtil->ensureKnowledgeBaseSource($user->business_id, $user->id);

        $escalation = DB::transaction(function () use ($user, $input, $kbFields, $source) {
            $row = Escalation::create([
                'business_id' => $user->business_id,
                'reference_no' => $this->escalationUtil->generateReferenceNo($user->business_id),
                'employee_id' => $user->id,
                'contact_id' => $input['contact_id'],
                'phone' => $input['phone'],
                'escalated_at' => now(config('app.timezone'))->format('Y-m-d H:i:s'),
                'description' => $input['description'],
                'source_id' => $source->id,
                'location_id' => $input['location_id'],
                'transaction_id' => $input['transaction_id'] ?? null,
                'category' => $input['category'],
                'kb_article_code' => $kbFields['kb_article_code'],
                'kb_dept' => $kbFields['kb_dept'],
                'status' => 'open',
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            EscalationStatusLog::create([
                'escalation_id' => $row->id,
                'user_id' => $user->id,
                'from_status' => null,
                'to_status' => 'open',
                'note' => __('crm::lang.escalation_created'),
            ]);

            return $row;
        });

        return response()->json([
            'id' => (int) $escalation->id,
            'reference_no' => (string) $escalation->reference_no,
            'url' => url('/crm/escalations/'.$escalation->id),
        ], 201);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function locationsFor(User $user): array
    {
        $query = BusinessLocation::query()
            ->where('business_id', $user->business_id)
            ->Active()
            ->select('id', 'name', 'location_id')
            ->orderBy('name');

        $permitted = $user->permitted_locations($user->business_id);
        if ($permitted != 'all') {
            $query->whereIn('id', $permitted);
        }

        return $query->get()->map(function (BusinessLocation $location) {
            $name = $location->name;
            if (filled($location->location_id)) {
                $name .= ' ('.$location->location_id.')';
            }

            return [
                'id' => (int) $location->id,
                'name' => (string) $name,
            ];
        })->values()->all();
    }

    private function locationPermitted(User $user, int $locationId): bool
    {
        $exists = BusinessLocation::query()
            ->where('business_id', $user->business_id)
            ->whereKey($locationId)
            ->Active()
            ->exists();

        if (! $exists) {
            return false;
        }

        $permitted = $user->permitted_locations($user->business_id);

        return $permitted == 'all' || in_array($locationId, $permitted, true);
    }

    private function assertCrmEnabled(User $user): void
    {
        if (! $user->can('superadmin')
            && ! $this->moduleUtil->hasThePermissionInSubscription($user->business_id, 'crm_module')) {
            abort(response()->json(['message' => 'CRM is not enabled'], 403));
        }
    }
}
