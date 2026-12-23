<?php

use App\Business;
use App\Contact;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CallCenterContactViewTest extends TestCase
{
    use DatabaseTransactions;

    private const BUSINESS_ID = 1;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_23_150000_grant_customer_view_to_call_center_roles.php');
    }

    private function callCenterUser(): array
    {
        $business = Business::find(self::BUSINESS_ID);
        if (! $business) {
            $this->markTestSkipped('Business 1 is required.');
        }

        $user = User::where('business_id', self::BUSINESS_ID)
            ->where('allow_login', 1)
            ->whereNotNull('username')
            ->get()
            ->first(fn (User $candidate) => ! $candidate->hasRole('Admin#'.self::BUSINESS_ID));

        if (! $user) {
            $this->markTestSkipped('A non-admin user for business 1 is required.');
        }

        $role = Role::where('name', 'call center#'.self::BUSINESS_ID)->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role();
            $role->name = 'call center#'.self::BUSINESS_ID;
            $role->guard_name = 'web';
            $role->business_id = self::BUSINESS_ID;
            $role->save();
        }

        $contactPermissions = Permission::whereIn('name', [
            'customer.view', 'customer.view_own', 'supplier.view', 'supplier.view_own',
        ])->where('guard_name', 'web')->get();
        $role->revokePermissionTo($contactPermissions);
        $user->revokePermissionTo($contactPermissions);
        $user->syncRoles([$role]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = $user->fresh();
        config(['constants.administrator_usernames' => '']);

        return [$user, $role];
    }

    private function customer(): Contact
    {
        return Contact::create([
            'business_id' => self::BUSINESS_ID,
            'type' => 'customer',
            'name' => 'Call Center Buyer',
            'mobile' => '0100'.random_int(1000000, 9999999),
            'contact_id' => 'CO-C'.random_int(100000, 999999),
            'created_by' => 1,
        ]);
    }

    private function openContact(User $user, Contact $contact)
    {
        return $this->actingAs($user)->get('/contacts/'.$contact->id);
    }

    public function test_call_center_role_can_open_a_customer_after_the_grant(): void
    {
        [$user, $role] = $this->callCenterUser();
        $contact = $this->customer();

        $this->openContact($user, $contact)->assertForbidden();

        $this->migration()->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = $user->fresh();
        $this->assertTrue($user->can('customer.view'));
        $this->assertTrue($role->fresh()->hasPermissionTo('customer.view'));
        $this->openContact($user, $contact)->assertOk();
    }

    public function test_grant_does_not_override_view_own_or_touch_other_roles(): void
    {
        [$user, $role] = $this->callCenterUser();
        $own = Permission::firstOrCreate(['name' => 'customer.view_own', 'guard_name' => 'web']);
        $role->givePermissionTo($own);

        $other = Role::where('name', 'like', 'quality calls#%')->where('guard_name', 'web')->first();
        if (! $other) {
            $other = new Role();
            $other->name = 'quality calls#'.self::BUSINESS_ID;
            $other->guard_name = 'web';
            $other->business_id = self::BUSINESS_ID;
            $other->save();
        }
        $other->revokePermissionTo(Permission::whereIn('name', ['customer.view', 'customer.view_own'])->get());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->migration()->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = $role->fresh();
        $this->assertFalse($role->hasPermissionTo('customer.view'));
        $this->assertTrue($role->hasPermissionTo('customer.view_own'));
        $this->assertFalse($other->fresh()->hasPermissionTo('customer.view'));
        $this->assertFalse($user->fresh()->can('customer.view'));
    }
}
