<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Modules\Crm\Entities\Escalation;
use Modules\Crm\Support\EscalationCategory;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class KbEscalationApiTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET = 'kb-test-caller-secret';

    private int $businessId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Business::whereKey($this->businessId)->exists() || ! Schema::hasTable('crm_escalations')) {
            $this->markTestSkipped('Business 1 and CRM escalations are required.');
        }

        config([
            'services.kb.caller_secret' => self::SECRET,
            'auth_otp.totp_required' => true,
        ]);
        $this->usePassportTestKeys();
    }

    public function test_wrong_or_empty_secret_is_unauthorized(): void
    {
        $this->postJson('/api/kb/v1/auth/token', [
            'username' => 'anyone',
            'password' => 'secret-pass',
            'totp_code' => '123456',
        ], ['X-KB-Caller' => 'wrong'])->assertStatus(401);

        config(['services.kb.caller_secret' => '']);
        $this->postJson('/api/kb/v1/auth/token', [
            'username' => 'anyone',
            'password' => 'secret-pass',
            'totp_code' => '123456',
        ], ['X-KB-Caller' => self::SECRET])->assertStatus(401);
    }

    public function test_bad_password_or_totp_is_unauthorized(): void
    {
        $user = $this->staff(['password' => Hash::make('secret-pass')]);
        $this->confirmTotp($user);

        $this->issueToken($user, 'wrong-pass', $this->currentCode($user))->assertStatus(401);
        $this->issueToken($user, 'secret-pass', '000000')->assertStatus(401);
    }

    public function test_unconfirmed_authenticator_is_rejected(): void
    {
        $user = $this->staff(['password' => Hash::make('secret-pass')]);

        $this->issueToken($user, 'secret-pass', '123456')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Finish Google Authenticator setup on POS first']);
    }

    public function test_missing_create_permission_is_forbidden(): void
    {
        $user = $this->staff(['password' => Hash::make('secret-pass')], grantCreate: false);
        $this->confirmTotp($user);

        $this->issueToken($user, 'secret-pass', $this->currentCode($user))->assertStatus(403);
    }

    public function test_staff_token_cannot_call_accounts_scopes(): void
    {
        $this->requirePersonalAccessClient();
        $user = $this->staff(['password' => Hash::make('secret-pass')]);
        $this->confirmTotp($user);

        $token = $this->issueToken($user, 'secret-pass', $this->currentCode($user))
            ->assertOk()
            ->json('token');

        $this->withHeaders([
            'X-KB-Caller' => self::SECRET,
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/accounts/catalog/upsert/1', [
            'kind' => 'game',
            'items' => [['sku' => 'ACCOUNTS-GAME-1-PS5-PRIMARY', 'name' => 'X', 'price' => 1]],
        ])->assertStatus(403);

        $this->withHeaders([
            'X-KB-Caller' => self::SECRET,
            'Authorization' => 'Bearer '.$token,
        ])->getJson('/api/kb/v1/me')->assertOk();
    }

    public function test_contacts_search_matches_mobile_not_contact_id(): void
    {
        $user = $this->staff();
        $mobile = '0102679'.random_int(1000, 9999);
        $customer = Contact::create([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => 'Phone Search Customer',
            'mobile' => $mobile,
            'contact_status' => 'active',
            'contact_id' => 'CO-KB'.random_int(100000, 999999),
            'created_by' => $user->id,
        ]);

        Passport::actingAs($user, ['kb-escalations'], 'api');

        $this->withHeader('X-KB-Caller', self::SECRET)
            ->getJson('/api/kb/v1/contacts?phone='.$mobile.'&category=digital_accounts')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $customer->id,
                'mobile' => $mobile,
                'name' => 'Phone Search Customer',
            ]);

        $byIdAsPhone = $this->withHeader('X-KB-Caller', self::SECRET)
            ->getJson('/api/kb/v1/contacts?phone='.$customer->id.'&category=digital_accounts')
            ->assertOk();
        if (! str_contains($mobile, (string) $customer->id)) {
            $this->assertNull(collect($byIdAsPhone->json('data'))->firstWhere('id', $customer->id));
        }

        $this->withHeader('X-KB-Caller', self::SECRET)
            ->getJson('/api/kb/v1/contacts?id='.$customer->id.'&category=digital_accounts')
            ->assertOk()
            ->assertJsonFragment(['id' => $customer->id, 'mobile' => $mobile]);
    }

    public function test_accounting_rejects_a_customer(): void
    {
        [$user, $location, $customer] = $this->readyStaff();

        Passport::actingAs($user, ['kb-escalations'], 'api');

        $this->withHeader('X-KB-Caller', self::SECRET)
            ->postJson('/api/kb/v1/escalations', [
                'contact_id' => $customer->id,
                'phone' => $customer->mobile ?: '01000000000',
                'location_id' => $location->id,
                'category' => EscalationCategory::ACCOUNTING,
                'description' => 'Accounting customer reject from KB',
                'transaction_id' => 1,
            ])
            ->assertStatus(422);

        $this->assertSame(0, Escalation::where('description', 'Accounting customer reject from KB')->count());
    }

    public function test_successful_create_stores_category_kb_fields_and_token_user(): void
    {
        [$user, $location, $customer] = $this->readyStaff();

        Passport::actingAs($user, ['kb-escalations'], 'api');

        $response = $this->withHeader('X-KB-Caller', self::SECRET)
            ->postJson('/api/kb/v1/escalations', [
                'contact_id' => $customer->id,
                'phone' => $customer->mobile ?: '01000000000',
                'location_id' => $location->id,
                'category' => EscalationCategory::DIGITAL_ACCOUNTS,
                'description' => 'KB API digital account escalation',
                'kb_article_code' => 'GS-DIG-004',
                'kb_dept' => 'Accounts',
            ])
            ->assertCreated();

        $row = Escalation::where('description', 'KB API digital account escalation')->first();
        $this->assertNotNull($row);
        $this->assertSame(EscalationCategory::DIGITAL_ACCOUNTS, $row->category);
        $this->assertSame('GS-DIG-004', $row->kb_article_code);
        $this->assertSame('Accounts', $row->kb_dept);
        $this->assertSame((int) $user->id, (int) $row->created_by);
        $this->assertSame((int) $user->id, (int) $row->employee_id);
        $this->assertSame($row->reference_no, $response->json('reference_no'));
    }

    /**
     * @return array{0: User, 1: BusinessLocation, 2: Contact}
     */
    private function readyStaff(): array
    {
        $user = $this->staff();
        $location = BusinessLocation::where('business_id', $this->businessId)->orderBy('id')->first();
        $customer = Contact::where('business_id', $this->businessId)
            ->whereIn('type', ['customer', 'both'])
            ->first();
        if (! $location || ! $customer) {
            $this->markTestSkipped('Need a location and a customer contact.');
        }

        return [$user, $location, $customer];
    }

    private function staff(array $overrides = [], bool $grantCreate = true): User
    {
        $id = (int) User::withTrashed()->max('id') + 1;
        User::forceCreate(array_merge([
            'id' => $id,
            'user_type' => 'user',
            'surname' => '',
            'first_name' => 'Kb',
            'last_name' => 'Staff',
            'username' => 'kb_'.uniqid(),
            'email' => 'kb_'.uniqid().'@example.test',
            'password' => Hash::make('secret-pass'),
            'language' => 'en',
            'business_id' => $this->businessId,
            'status' => 'active',
            'allow_login' => 1,
        ], $overrides));

        $user = User::findOrFail($id);
        if ($grantCreate) {
            Permission::findOrCreate('crm.escalation.create', 'web');
            Permission::findOrCreate('access_all_locations', 'web');
            $user->givePermissionTo(['crm.escalation.create', 'access_all_locations']);
        }

        return $user->fresh();
    }

    private function confirmTotp(User $user): void
    {
        $user->forceFill([
            'totp_secret' => (new Google2FA)->generateSecretKey(),
            'totp_confirmed_at' => now(),
            'totp_last_timestamp' => null,
        ])->save();
    }

    private function currentCode(User $user): string
    {
        return (new Google2FA)->getCurrentOtp((string) $user->fresh()->totp_secret);
    }

    private function issueToken(User $user, string $password, string $totp)
    {
        return $this->postJson('/api/kb/v1/auth/token', [
            'username' => $user->username,
            'password' => $password,
            'totp_code' => $totp,
        ], ['X-KB-Caller' => self::SECRET]);
    }

    private function requirePersonalAccessClient(): void
    {
        if (! Client::where('personal_access_client', true)->exists()) {
            $this->markTestSkipped('Passport personal access client is required.');
        }
    }

    private function usePassportTestKeys(): void
    {
        $cnf = tempnam(sys_get_temp_dir(), 'ossl');
        file_put_contents($cnf, "[req]\ndistinguished_name=req_dn\n[req_dn]\n");
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf];
        $key = openssl_pkey_new($options);
        if ($key === false) {
            @unlink($cnf);
            $this->markTestSkipped('OpenSSL cannot generate a test key.');
        }
        openssl_pkey_export($key, $private, null, $options);
        @unlink($cnf);
        config([
            'passport.private_key' => $private,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
        ]);
    }
}
