<?php

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * The client's role list is the only one (client, 30 Dec 2026: "the permission role is too many, can remove those
 * roles, remain above only"): Super Admin, Branch Manager, Accounts Team, Accounts Clerk, Sales Team, Logistics
 * Coordinator, Logistics Admin, Logistics Clerk, Warehouse. The roles made from the Organisation Chart positions
 * (16 Dec 2026) go.
 *
 * 1. The seven roles that are not built in are made (Permissions::CLIENT_ROLES), each acting as a built-in role
 *    (`roles.base_role`) so the rules written for that role by name still apply to its holders.
 * 2. Staff on another role move to the list's role of the same kind; a clerk's role to the clerk one. The ticks of a
 *    new role are those of the role most of its staff came from (else of the built-in role), so what the client had
 *    ticked is kept where it can be.
 * 3. The chart's roles are deleted. The built-in roles stay in the database and are not shown (retiredRoles).
 *
 * Not moved: Super Admin; Branch Admin (it is not on the list, but its holders run the system - it is shown until
 * nobody holds it); a role added with New role. "Also a salesperson" is now Sales Team held next to the user's role.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'base_role')) {
            return;
        }

        $roles = fn () => Role::query()->where('guard_name', 'web')->get()->keyBy('name');
        $before = $roles();

        // 2a. where each role's holders go
        $target = [];
        foreach ($before as $name => $role) {
            if (isset(Permissions::CLIENT_ROLES[$name]) || in_array($name, ['super_admin', 'branch_admin', 'branch_manager', 'customer', 'driver'], true)) {
                continue;
            }

            $kind = $role->base_role ?: (in_array($name, Permissions::STAFF, true) ? $name : null);
            $clerk = str_contains($name, 'clerk');
            $to = match ($kind) {
                'branch_manager' => 'branch_manager',
                'finance' => $clerk ? 'accounts_clerk' : 'accounts_team',
                'salesperson' => 'sales_team',
                'dispatcher' => 'logistics_coordinator',
                'counter' => $clerk ? 'logistics_clerk' : 'logistics_admin',
                'storekeeper' => 'warehouse',
                default => null, // a role added with New role
            };

            if ($to) {
                $target[$name] = $to;
            }
        }

        // 1. the list's roles, with the ticks of the role most of their staff come from
        $holders = \Illuminate\Support\Facades\DB::table('model_has_roles')->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id');

        foreach (Permissions::CLIENT_ROLES as $name => $base) {
            $role = $before[$name] ?? null;

            if (! $role) {
                $from = collect($target)->filter(fn (string $to) => $to === $name)->keys()
                    ->map(fn (string $source) => $before[$source])
                    ->filter(fn (Role $source) => (int) ($holders[$source->id] ?? 0) > 0)
                    ->sortByDesc(fn (Role $source) => (int) $holders[$source->id])->first() ?? ($before[$base] ?? null);

                $role = Role::create(['name' => $name, 'guard_name' => 'web']);
                $role->syncPermissions($from ? $from->permissions : []);
            }

            $role->forceFill(['base_role' => $base])->save();
        }

        // 2b. the staff
        $list = $roles();
        $moved = 0;

        foreach (User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', array_keys($target)))->with('roles')->get() as $user) {
            // the salesperson role held next to another role ("Also a salesperson") becomes Sales Team next to it
            $keep = $new = [];

            foreach ($user->roles as $role) {
                $to = $target[$role->name] ?? null;

                if (! $to) {
                    $keep[] = $role->id;
                } else {
                    $new[] = $list[$to]->id;
                }
            }

            if ($new !== []) {
                $user->roles()->sync(array_values(array_unique([...$keep, ...$new])));
                $moved++;
            }
        }

        // 3. the chart's roles go (a role added with New role has no base role and stays)
        $gone = Role::query()->where('guard_name', 'web')->whereNotNull('base_role')
            ->whereNotIn('name', [...array_keys(Permissions::CLIENT_ROLES), ...Permissions::STAFF])
            ->doesntHave('users')->get()->each->delete()->count();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Permissions::flush();

        $admins = isset($before['branch_admin']) ? (int) ($holders[$before['branch_admin']->id] ?? 0) : 0;
        echo "  {$moved} staff moved to the client's role list; {$gone} role(s) removed.\n";
        if ($admins > 0) {
            echo "  {$admins} staff hold Branch Admin: it is shown until their role is changed on Master Data > Users.\n";
        }
    }

    public function down(): void
    {
        // the roles that were removed are not made again
    }
};
