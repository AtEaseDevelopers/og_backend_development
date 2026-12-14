<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * The client's role list (14 Dec 2026): Super Admin, Branch Manager, Accounts Team, Accounts Clerk, Sales Team,
 * Logistics Coordinator, Logistics Admin, Logistics Clerk, Warehouse. The ones that were missing are created here, each
 * starting with the permissions of a role that is already there; the client edits them on Roles & Permission.
 */
return new class extends Migration
{
    /** new role => the role its first permissions are copied from */
    private const ROLES = [
        'accounts_team' => 'finance',
        'accounts_clerk' => 'finance',
        'sales_team' => 'salesperson',
        'logistics_coordinator' => 'dispatcher',
        'logistics_admin' => 'counter',
        'logistics_clerk' => 'counter',
        'warehouse' => 'storekeeper',
    ];

    public function up(): void
    {
        foreach (self::ROLES as $name => $from) {
            if (Role::query()->where('guard_name', 'web')->where('name', $name)->exists()) {
                continue;
            }

            $role = Role::create(['name' => $name, 'guard_name' => 'web']);
            $source = Role::query()->where('guard_name', 'web')->where('name', $from)->first();

            if ($source) {
                $role->syncPermissions($source->permissions);
            }
        }

        Permissions::flush();
    }

    public function down(): void
    {
        // a role somebody holds stays
        Role::query()->where('guard_name', 'web')->whereIn('name', array_keys(self::ROLES))->doesntHave('users')->get()->each->delete();
        Permissions::flush();
    }
};
