<?php

namespace Tests\Feature;

use App\BusinessLocation;
use App\Contact;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use App\Services\Storefront\SupportEscalationService;
use App\StorefrontSupport\SupportConversation;
use Illuminate\Support\Str;
use Modules\Crm\Entities\Escalation;
use Modules\Crm\Entities\EscalationSource;
use Modules\Crm\Support\EscalationCategory;
use Tests\TestCase;

class CrmEscalationCategoryTest extends TestCase
{
    use DatabaseTransactions;

    private const BUSINESS_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('crm_escalations') || ! Schema::hasColumn('crm_escalations', 'category')) {
            $this->markTestSkipped('CRM escalation category migration is not applied yet.');
        }
    }

    public function test_kb_query_prefills_create_form(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)
            ->get('/crm/escalations/create?source=kb&article_code=GS-DIG-004&dept=Accounts&category=digital_accounts');

        $response->assertOk();
        $response->assertSee('GS-DIG-004', false);
        $response->assertSee('name="kb_article_code"', false);
        $response->assertSee('value="digital_accounts"', false);
        $response->assertSee("hasClass('select2-hidden-accessible')", false);
        $response->assertDontSee("$('#escalation_contact_id').select2('destroy');", false);
        $response->assertDontSee("$('#escalation_transaction_id').select2('destroy');", false);
        $this->assertTrue(
            EscalationSource::where('business_id', self::BUSINESS_ID)
                ->where('name', 'Knowledge Base')
                ->exists()
        );
    }

    public function test_store_requires_category(): void
    {
        [$admin, $location, $customer, $source] = $this->fixtures();

        $this->actingAs($admin)
            ->from('/crm/escalations/create')
            ->post('/crm/escalations', $this->payload($admin, $location, $customer, $source, [
                'category' => '',
            ]))
            ->assertRedirect('/crm/escalations/create');

        $this->assertSame(0, Escalation::where('description', 'Category required check')->count());
    }

    public function test_accounting_rejects_customer_contact(): void
    {
        [$admin, $location, $customer, $source] = $this->fixtures();

        $this->actingAs($admin)
            ->from('/crm/escalations/create')
            ->post('/crm/escalations', $this->payload($admin, $location, $customer, $source, [
                'category' => EscalationCategory::ACCOUNTING,
                'description' => 'Accounting customer reject',
            ]))
            ->assertRedirect('/crm/escalations/create')
            ->assertSessionHas('status.success', false);

        $this->assertSame(0, Escalation::where('description', 'Accounting customer reject')->count());
    }

    public function test_storefront_escalation_stores_general_category(): void
    {
        [$admin, $location, $customer] = $this->fixtures();

        config([
            'storefront.support_chat.escalation_employee_id' => $admin->id,
            'storefront.support_chat.escalation_location_id' => $location->id,
            'storefront.support_chat.escalation_created_by' => $admin->id,
        ]);

        $conversation = SupportConversation::create([
            'business_id' => self::BUSINESS_ID,
            'uuid' => (string) Str::uuid(),
            'contact_id' => $customer->id,
            'locale' => 'en',
            'status' => 'open',
        ]);

        $escalation = app(SupportEscalationService::class)->escalateFromConversation($conversation, $customer);

        $this->assertSame(EscalationCategory::GENERAL, $escalation->category);
    }

    public function test_store_persists_kb_fields_and_category(): void
    {
        [$admin, $location, $customer, $source] = $this->fixtures();

        $this->actingAs($admin)
            ->post('/crm/escalations', $this->payload($admin, $location, $customer, $source, [
                'category' => EscalationCategory::DIGITAL_ACCOUNTS,
                'description' => 'KB digital account escalation',
                'kb_article_code' => 'GS-DIG-004',
                'kb_dept' => 'Accounts',
            ]))
            ->assertRedirect();

        $row = Escalation::where('description', 'KB digital account escalation')->first();
        $this->assertNotNull($row);
        $this->assertSame(EscalationCategory::DIGITAL_ACCOUNTS, $row->category);
        $this->assertSame('GS-DIG-004', $row->kb_article_code);
        $this->assertSame('Accounts', $row->kb_dept);
    }

    private function admin(): User
    {
        $user = User::where('business_id', self::BUSINESS_ID)
            ->where('allow_login', 1)
            ->whereNotNull('username')
            ->first();
        if (! $user) {
            $this->markTestSkipped('No login user for business 1.');
        }
        config(['constants.administrator_usernames' => $user->username]);

        return $user;
    }

    /**
     * @return array{0: User, 1: BusinessLocation, 2: Contact, 3: EscalationSource}
     */
    private function fixtures(): array
    {
        $admin = $this->admin();
        $location = BusinessLocation::where('business_id', self::BUSINESS_ID)->orderBy('id')->first();
        $customer = Contact::where('business_id', self::BUSINESS_ID)
            ->whereIn('type', ['customer', 'both'])
            ->first();
        if (! $location || ! $customer) {
            $this->markTestSkipped('Need a location and a customer contact.');
        }

        $source = EscalationSource::firstOrCreate(
            [
                'business_id' => self::BUSINESS_ID,
                'name' => 'Phone',
            ],
            [
                'is_active' => 1,
                'created_by' => $admin->id,
            ]
        );

        return [$admin, $location, $customer, $source];
    }

    private function payload(User $admin, BusinessLocation $location, Contact $contact, EscalationSource $source, array $overrides = []): array
    {
        return array_merge([
            'employee_id' => $admin->id,
            'contact_id' => $contact->id,
            'phone' => $contact->mobile,
            'escalated_at' => '',
            'description' => 'Category required check',
            'category' => EscalationCategory::GENERAL,
            'source_id' => $source->id,
            'location_id' => $location->id,
        ], $overrides);
    }
}
