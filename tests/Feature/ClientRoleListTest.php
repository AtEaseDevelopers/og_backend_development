<?php

namespace Tests\Feature;

use App\Filament\Pages\RolesPermissionsPage;
use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The client's role list is the only one (client, 30 Dec 2026): the chart's roles go, their staff move by kind. */
class ClientRoleListTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_move_to_the_clients_roles_and_the_other_roles_are_gone(): void
    {
        $this->seed();
        // as on the server: the roles of the chart's positions, staff on them, none of the client's roles yet
        User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', ['counter', 'finance', 'dispatcher', 'salesperson', 'storekeeper', 'branch_admin']))
            ->get()->each(fn (User $user) => $user->roles()->detach(Role::query()->whereIn('name', ['counter', 'finance', 'dispatcher', 'salesperson', 'storekeeper', 'branch_admin'])->pluck('id')));
        Role::query()->whereIn('name', array_keys(Permissions::CLIENT_ROLES))->get()->each->delete();

        $chart = function (string $name, string $base, array $without = []): Role {
            $role = Role::findOrCreate($name, 'web');
            $role->forceFill(['base_role' => $base])->save();
            $role->syncPermissions(Role::findByName($base, 'web')->permissions->reject(fn ($p) => in_array($p->name, $without, true)));

            return $role;
        };
        $make = function (string $name, array $roles): User {
            $user = User::factory()->create(['name' => $name, 'email' => str_replace(' ', '.', strtolower($name)).'@roles.test', 'is_active' => true]);
            $user->syncRoles($roles);

            return $user;
        };

        $dropped = Role::findByName('dispatcher', 'web')->permissions->first()->name;
        $chart('logistics_executive', 'dispatcher', [$dropped]);
        $chart('logistics_senior_executive', 'dispatcher');
        $chart('accounts_executive', 'finance');
        $chart('admin_executive', 'counter');
        $chart('clerk', 'counter');
        $chart('store_supervisor', 'storekeeper');
        $chart('director', 'branch_manager');
        Role::findOrCreate('own_role', 'web');

        $a = $make('Person A', ['logistics_executive']);
        $b = $make('Person B', ['logistics_executive']);
        $c = $make('Person C', ['logistics_senior_executive']);
        $d = $make('Person D', ['accounts_executive']);
        $e = $make('Person E', ['admin_executive', 'salesperson']);
        $f = $make('Person F', ['clerk']);
        $g = $make('Person G', ['store_supervisor']);
        $h = $make('Person H', ['director']);
        $i = $make('Person I', ['salesperson']);
        $j = $make('Person J', ['branch_admin']);
        $k = $make('Person K', ['own_role']);
        Permissions::flush();

        (require database_path('migrations/2026_12_30_100000_client_role_list.php'))->up();

        $rolesOf = fn (User $user) => $user->fresh()->roles->pluck('name')->sort()->values()->all();
        $this->assertSame(['logistics_coordinator'], $rolesOf($a));
        $this->assertSame(['logistics_coordinator'], $rolesOf($c));
        $this->assertSame(['accounts_team'], $rolesOf($d));
        // "Also a salesperson" stays next to the new role
        $this->assertSame(['logistics_admin', 'sales_team'], $rolesOf($e));
        $this->assertSame(Role::findByName('logistics_admin', 'web')->id, UserResource::staffRoleId($e->fresh()));
        $this->assertTrue($e->fresh()->isSalesperson());
        $this->assertTrue(UserResource::alsoSalesperson($e->fresh()));
        $this->assertSame(['logistics_clerk'], $rolesOf($f));
        $this->assertSame(['warehouse'], $rolesOf($g));
        $this->assertSame(['branch_manager'], $rolesOf($h));
        $this->assertSame(['sales_team'], $rolesOf($i));
        $this->assertTrue($i->fresh()->isSalesperson());
        $this->assertSame(['branch_admin'], $rolesOf($j));
        $this->assertSame(['own_role'], $rolesOf($k));

        // the ticks of the role most of the staff came from are kept
        $this->assertFalse(Role::findByName('logistics_coordinator', 'web')->hasPermissionTo($dropped));
        $this->assertTrue($a->fresh()->hasRole('dispatcher'));

        // the chart's roles are gone; the page shows the client's list, Branch Admin while somebody holds it
        $this->assertSame(0, Role::query()->whereIn('name', ['logistics_executive', 'logistics_senior_executive', 'accounts_executive', 'admin_executive', 'clerk', 'store_supervisor', 'director'])->count());
        $this->actingAs(User::query()->role('super_admin')->firstOrFail());
        $shown = app(RolesPermissionsPage::class)->roleNames();
        $this->assertSame(['branch_admin', 'branch_manager', 'accounts_team', 'accounts_clerk', 'sales_team', 'logistics_coordinator', 'logistics_admin', 'logistics_clerk', 'warehouse', 'own_role'], $shown);

        $j->syncRoles(['branch_manager']);
        Permissions::flush();
        $this->assertNotContains('branch_admin', app(RolesPermissionsPage::class)->roleNames());
        $options = array_values(UserResource::staffRoleOptions());
        $this->assertNotContains('Branch Admin', $options);
        $this->assertNotContains('Salesperson', $options);
        $this->assertContains('Sales Team', $options);
        $this->assertContains('Super Admin', $options);
    }
}
