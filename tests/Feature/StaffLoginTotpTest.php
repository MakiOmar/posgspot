<?php

namespace Tests\Feature;

use App\Business;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Google Authenticator step after staff email OTP or username/password.
 */
class StaffLoginTotpTest extends TestCase
{
    use DatabaseTransactions;

    private int $businessId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'auth_otp.login_method' => 'otp',
            'auth_otp.totp_required' => true,
            'auth_otp.totp_issuer' => 'Games Spot POS',
            'auth_otp.totp_max_attempts' => 5,
        ]);

        if (! Business::whereKey($this->businessId)->exists()) {
            $this->markTestSkipped('No business in database.');
        }
    }

    private function staff(array $overrides = []): User
    {
        $id = (int) User::withTrashed()->max('id') + 1;
        User::forceCreate(array_merge([
            'id' => $id,
            'user_type' => 'user',
            'surname' => '',
            'first_name' => 'Totp',
            'last_name' => 'Staff',
            'username' => 'totp_'.uniqid(),
            'email' => 'totp_'.uniqid().'@example.test',
            'password' => Hash::make('secret-pass'),
            'language' => 'en',
            'business_id' => $this->businessId,
            'status' => 'active',
            'allow_login' => 1,
        ], $overrides));

        return User::findOrFail($id);
    }

    private function issueOtp(User $user, string $code = '123456'): void
    {
        $user->login_otp_hash = Hash::make($code);
        $user->login_otp_expires_at = now()->addMinutes(10);
        $user->save();
    }

    private function passOtp(User $user, string $code = '123456')
    {
        return $this->post(route('login.otp.verify'), [
            'email' => $user->email,
            'code' => $code,
        ]);
    }

    private function currentCode(User $user): string
    {
        return (new Google2FA)->getCurrentOtp((string) $user->fresh()->totp_secret);
    }

    public function test_otp_verify_stops_for_authenticator_setup(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);

        $this->passOtp($user)->assertRedirect(route('login.totp'));

        $this->assertGuest();
        $this->get(route('login.totp'))
            ->assertOk()
            ->assertSee(__('lang_v1.authenticator_scan_hint'), false)
            ->assertSee('data:image/svg+xml;base64,', false);

        $user->refresh();
        $this->assertNotEmpty($user->totp_secret);
        $this->assertNull($user->totp_confirmed_at);
    }

    public function test_valid_code_enrolls_and_starts_the_session(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);
        $this->passOtp($user);
        $this->get(route('login.totp'));

        $this->post(route('login.totp.verify'), ['code' => $this->currentCode($user)])
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertNotNull($user->totp_confirmed_at);
        $this->assertNotNull($user->totp_last_timestamp);
        $this->assertNotNull(session('staff_auth_at'));
    }

    public function test_spaced_code_is_accepted(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);
        $this->passOtp($user);
        $this->get(route('login.totp'));
        $code = $this->currentCode($user);
        $spaced = substr($code, 0, 3).' '.substr($code, 3);

        $this->post(route('login.totp.verify'), ['code' => $spaced])
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_later_login_asks_for_a_code_without_a_qr(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);
        $this->passOtp($user);
        $this->get(route('login.totp'));
        $first = $this->currentCode($user);
        $this->post(route('login.totp.verify'), ['code' => $first])->assertRedirect();

        $this->post(route('logout'));
        $this->assertGuest();

        $user->refresh();
        $this->issueOtp($user, '654321');
        $this->passOtp($user, '654321')->assertRedirect(route('login.totp'));

        $this->get(route('login.totp'))
            ->assertOk()
            ->assertSee(__('lang_v1.authenticator_enter_hint'), false)
            ->assertDontSee(__('lang_v1.authenticator_scan_hint'), false);

        $this->post(route('login.totp.verify'), ['code' => $first])
            ->assertRedirect(route('login.totp'))
            ->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_wrong_code_does_not_confirm_or_sign_in(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);
        $this->passOtp($user);

        $this->post(route('login.totp.verify'), ['code' => '000000'])
            ->assertRedirect(route('login.totp'))
            ->assertSessionHasErrors('code');

        $this->assertGuest();
        $this->assertNull($user->fresh()->totp_confirmed_at);
    }

    public function test_too_many_wrong_codes_require_signing_in_again(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);
        $this->passOtp($user);

        for ($i = 0; $i < 4; $i++) {
            $this->post(route('login.totp.verify'), ['code' => '000000'])
                ->assertRedirect(route('login.totp'));
        }

        $this->post(route('login.totp.verify'), ['code' => '000000'])
            ->assertRedirect('/login');

        $this->get(route('login.totp'))
            ->assertRedirect('/login');
        $this->assertNull($user->fresh()->totp_confirmed_at);
    }

    public function test_password_login_also_requires_authenticator(): void
    {
        config(['auth_otp.login_method' => 'both']);
        $user = $this->staff();

        $this->post(route('login.submit'), [
            'username' => $user->username,
            'password' => 'secret-pass',
        ])->assertRedirect(route('login.totp'));

        $this->assertGuest();
        $this->get(route('login.totp'))
            ->assertOk()
            ->assertSee(__('lang_v1.authenticator_scan_hint'), false);
        $this->assertNotEmpty($user->fresh()->totp_secret);
    }

    public function test_inactive_user_never_reaches_the_authenticator_step(): void
    {
        config(['auth_otp.login_method' => 'both']);
        $user = $this->staff(['status' => 'inactive']);

        $this->post(route('login.submit'), [
            'username' => $user->username,
            'password' => 'secret-pass',
        ])->assertRedirect('/login')
            ->assertSessionHas('status.success', 0);

        $this->assertGuest();
        $this->assertNull($user->fresh()->totp_secret);
    }

    public function test_authenticator_without_a_pending_sign_in_returns_to_login(): void
    {
        $this->get(route('login.totp'))
            ->assertRedirect('/login');

        $this->post(route('login.totp.verify'), ['code' => '123456'])
            ->assertRedirect('/login');
    }

    public function test_regenerate_replaces_an_unconfirmed_secret(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);
        $this->passOtp($user);
        $this->get(route('login.totp'));
        $old = $this->currentCode($user);

        $this->post(route('login.totp.regenerate'))
            ->assertRedirect(route('login.totp'));

        $this->post(route('login.totp.verify'), ['code' => $old])
            ->assertSessionHasErrors('code');

        $this->post(route('login.totp.verify'), ['code' => $this->currentCode($user)])
            ->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_user_update_can_reset_authenticator_and_force_a_new_qr(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);
        $this->passOtp($user);
        $this->get(route('login.totp'));
        $this->post(route('login.totp.verify'), ['code' => $this->currentCode($user)]);
        $this->post(route('logout'));

        $admin = $this->staff();
        Permission::firstOrCreate(['name' => 'user.update', 'guard_name' => 'web']);
        $admin->givePermissionTo('user.update');

        $this->actingAs($admin)
            ->post(route('users.reset-authenticator', $user->id))
            ->assertRedirect();

        $this->assertNull($user->fresh()->totp_secret);
        $this->assertNull($user->fresh()->totp_confirmed_at);
        $this->assertNotNull($user->fresh()->auth_revoked_at);

        auth()->logout();
        $user->refresh();
        $this->issueOtp($user, '222333');
        $this->passOtp($user, '222333')->assertRedirect(route('login.totp'));
        $this->get(route('login.totp'))
            ->assertOk()
            ->assertSee(__('lang_v1.authenticator_scan_hint'), false);
    }

    public function test_user_without_update_permission_cannot_reset_authenticator(): void
    {
        $user = $this->staff();
        $actor = $this->staff();

        $this->actingAs($actor)
            ->post(route('users.reset-authenticator', $user->id))
            ->assertForbidden();
    }

    public function test_reset_ends_an_open_web_session(): void
    {
        $user = $this->staff();
        $this->issueOtp($user);
        $this->passOtp($user);
        $this->get(route('login.totp'));
        $this->post(route('login.totp.verify'), ['code' => $this->currentCode($user)]);
        $this->assertAuthenticatedAs($user);

        $user->forceFill(['auth_revoked_at' => now()->addMinute()])->save();

        // The test process keeps the guard's user instance. A real request loads it again.
        $this->app['auth']->forgetGuards();

        $this->get(route('home'))
            ->assertRedirect('/login');
        $this->assertGuest();
    }
}
