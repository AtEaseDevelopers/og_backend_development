<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * "Amend a confirmed order" (client, 26 Nov 2026): a new tick on Roles & Permission, given to Branch Admin (a Super
 * Admin may do everything); other roles get it by ticking it there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate('orders.amend', 'web');

        foreach (Role::query()->where('guard_name', 'web')->whereIn('name', ['branch_admin'])->get() as $role) {
            if (! $role->hasPermissionTo($permission)) {
                $role->givePermissionTo($permission);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // kept: a role may have been given it since
    }
};
