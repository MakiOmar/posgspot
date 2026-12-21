<?php

namespace Modules\Crm\Utils;

use App\Contact;
use App\Transaction;
use Modules\Crm\Entities\Escalation;
use Modules\Crm\Entities\EscalationSource;
use Modules\Crm\Entities\EscalationStatusLog;
use Modules\Crm\Support\EscalationCategory;

class EscalationUtil extends CrmUtil
{
    /**
     * Default escalation source channel names.
     */
    protected $default_sources = [
        'Instagram',
        'Facebook',
        'WhatsApp',
        'Phone',
        'Email',
        'In-store',
        'Website',
    ];

    /**
     * Generate a unique escalation reference number.
     */
    public function generateReferenceNo($business_id)
    {
        $ref_count = $this->setAndGetReferenceCount('crm_escalation', $business_id);

        return $this->generateReferenceNumber('crm_escalation', $ref_count, $business_id, 'ESC-');
    }

    public const KNOWLEDGE_BASE_SOURCE = 'Knowledge Base';

    /**
     * Seed default escalation sources for a business if none exist.
     */
    public function seedDefaultSources($business_id, $created_by = null)
    {
        $exists = EscalationSource::where('business_id', $business_id)->exists();

        if ($exists) {
            return;
        }

        $created_by = $created_by ?? auth()->user()->id ?? 1;

        foreach ($this->default_sources as $name) {
            EscalationSource::create([
                'business_id' => $business_id,
                'name' => $name,
                'is_active' => 1,
                'created_by' => $created_by,
            ]);
        }
    }

    /**
     * Ensure the Knowledge Base channel exists for KB deep-link handoff.
     */
    public function ensureKnowledgeBaseSource($business_id, $created_by = null)
    {
        $created_by = $created_by ?? auth()->user()->id ?? 1;

        return EscalationSource::firstOrCreate(
            [
                'business_id' => $business_id,
                'name' => self::KNOWLEDGE_BASE_SOURCE,
            ],
            [
                'is_active' => 1,
                'created_by' => $created_by,
            ]
        );
    }

    /**
     * Query values accepted from the knowledge-base escalate link.
     *
     * @return array{from_kb: bool, category: string|null, kb_article_code: string|null, kb_dept: string|null, source_id: int|null, description: string|null}
     */
    public function kbHandoffFromRequest($business_id): array
    {
        $fromKb = request()->query('source') === 'kb';
        $category = request()->query('category');
        $articleCode = $this->sanitizeKbValue(request()->query('article_code'), 40, '/^[A-Za-z0-9._-]+$/');
        $dept = $this->sanitizeKbValue(request()->query('dept'), 100);

        $handoff = [
            'from_kb' => $fromKb,
            'category' => null,
            'kb_article_code' => $fromKb ? $articleCode : null,
            'kb_dept' => $fromKb ? $dept : null,
            'source_id' => null,
            'description' => null,
        ];

        if (! $fromKb) {
            return $handoff;
        }

        $handoff['category'] = EscalationCategory::normalize(is_string($category) ? $category : null);
        $source = $this->ensureKnowledgeBaseSource($business_id);
        $handoff['source_id'] = $source->id;

        $lines = [];
        if ($articleCode) {
            $lines[] = 'Knowledge base article: '.$articleCode;
        }
        if ($dept) {
            $lines[] = 'Department: '.$dept;
        }
        $handoff['description'] = $lines === [] ? null : implode("\n", $lines);

        return $handoff;
    }

    /**
     * Persistable KB reference fields from the create/edit form.
     *
     * @return array{kb_article_code: string|null, kb_dept: string|null}
     */
    public function kbFieldsFromInput(array $input): array
    {
        return [
            'kb_article_code' => $this->sanitizeKbValue($input['kb_article_code'] ?? null, 40, '/^[A-Za-z0-9._-]+$/'),
            'kb_dept' => $this->sanitizeKbValue($input['kb_dept'] ?? null, 100),
        ];
    }

    /**
     * @return string|null Error message when the contact or invoice does not match the category.
     */
    public function categoryPartyError($business_id, string $category, $contact_id, $transaction_id): ?string
    {
        $contact = Contact::where('business_id', $business_id)->find($contact_id);
        if (! $contact) {
            return __('crm::lang.escalation_contact_invalid');
        }

        $accounting = EscalationCategory::isAccounting($category);
        $allowedTypes = $accounting ? ['supplier', 'both'] : ['customer', 'both'];
        if (! in_array($contact->type, $allowedTypes, true)) {
            return $accounting
                ? __('crm::lang.escalation_accounting_requires_supplier')
                : __('crm::lang.escalation_requires_customer');
        }

        if (empty($transaction_id)) {
            return null;
        }

        $transaction = Transaction::where('business_id', $business_id)
            ->where('contact_id', $contact->id)
            ->find($transaction_id);

        if (! $transaction) {
            return __('crm::lang.escalation_invoice_invalid');
        }

        if ($accounting) {
            if ($transaction->type !== 'purchase') {
                return __('crm::lang.escalation_accounting_requires_purchase');
            }
        } elseif ($transaction->type !== 'sell' || $transaction->status !== 'final') {
            return __('crm::lang.escalation_requires_sale');
        }

        return null;
    }

    private function sanitizeKbValue($value, int $max, ?string $pattern = null): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $max) {
            return null;
        }

        if ($pattern !== null && ! preg_match($pattern, $value)) {
            return null;
        }

        return $value;
    }

    /**
     * Change escalation status and log the transition.
     */
    public function changeStatus(Escalation $escalation, $to_status, $note = null)
    {
        $from_status = $escalation->status;

        if ($from_status === $to_status) {
            return $escalation;
        }

        $escalation->status = $to_status;
        $escalation->updated_by = auth()->user()->id;
        $escalation->save();

        EscalationStatusLog::create([
            'escalation_id' => $escalation->id,
            'user_id' => auth()->user()->id,
            'from_status' => $from_status,
            'to_status' => $to_status,
            'note' => $note,
        ]);

        return $escalation;
    }

    /**
     * Suggest status based on callback datetime.
     */
    public function suggestStatusFromCallback($callback_at, $current_status = 'open')
    {
        if (! empty($callback_at) && ! in_array($current_status, ['closed', 'cancelled', 'resolved'])) {
            return 'callback_scheduled';
        }

        return $current_status;
    }

    /**
     * Check if user can update the given escalation.
     */
    public function canUserUpdate(Escalation $escalation, $user = null)
    {
        $user = $user ?? auth()->user();

        if ($user->can('superadmin') || $user->can('crm.escalation.update_all')) {
            return true;
        }

        if ($user->can('crm.escalation.update_own')) {
            return $escalation->employee_id == $user->id || $escalation->created_by == $user->id;
        }

        return false;
    }

    /**
     * Check if user can view the given escalation.
     */
    public function canUserView(Escalation $escalation, $user = null)
    {
        $user = $user ?? auth()->user();

        if ($user->can('superadmin') || $user->can('crm.escalation.view_all')) {
            return true;
        }

        if ($user->can('crm.escalation.view_own')) {
            return in_array($user->id, array_filter([
                $escalation->employee_id,
                $escalation->observer_id,
                $escalation->auditor_id,
                $escalation->created_by,
            ]));
        }

        return false;
    }
}
