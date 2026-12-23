<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Call center agents open customer records from sales, orders and escalations,
 * but the role was created without customer.view, so /contacts/{id} returned 403.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'customer.view', 'guard_name' => 'web']);
        $ownPermission = Permission::where('name', 'customer.view_own')->where('guard_name', 'web')->first();

        foreach ($this->callCenterRoles() as $role) {
            if ($role->hasPermissionTo($permission) || ($ownPermission && $role->hasPermissionTo($ownPermission))) {
                continue;
            }

            $role->givePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permission = Permission::where('name', 'customer.view')->where('guard_name', 'web')->first();
        if (! $permission) {
            return;
        }

        foreach ($this->callCenterRoles() as $role) {
            $role->revokePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function callCenterRoles(): Collection
    {
        return Role::where('guard_name', 'web')->get()->filter(function (Role $role) {
            $name = strtolower(trim((string) $role->name));

            return $name === 'call center' || str_starts_with($name, 'call center#');
        });
    }
};
