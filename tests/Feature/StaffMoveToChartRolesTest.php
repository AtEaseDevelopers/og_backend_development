<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\OrgChart;
use App\Filament\Pages\RolesPermissionsPage;
use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The staff are moved to the roles of the Organisation Chart by their name (user, 19 Dec 2026). A chart role acts as
 * the built-in role it started from, and a built-in role nobody holds is no longer shown.
 */
class StaffMoveToChartRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_named_on_the_chart_get_their_position_as_role_and_keep_what_the_old_role_did(): void
    {
        $this->seed();
        $company = Company::query()->where('code', 'KL')->firstOrFail();

        $staff = function (string $name, string $role) use ($company): User {
            $user = User::factory()->create(['name' => $name, 'email' => str_replace(' ', '.', strtolower($name)).'@move.test', 'is_active' => true]);
            $user->assignRole($role);
            $user->companies()->attach($company->id, ['is_default' => true]);

            return $user;
        };

        $logistics = $staff('Person A', 'dispatcher');
        $otherKind = $staff('Person B', 'counter');
        $notOnChart = $staff('Person C', 'dispatcher');
        $sales = $staff('Person D', 'salesperson');
        $twice = $staff('Person E', 'finance');

        foreach (['logistics_executive', 'accounts_executive', 'sales_executive', 'accounts_senior_executive'] as $name) {
            Role::findOrCreate($name, 'web');
        }

        $box = fn (string $id, string $title, string $name) => ['id' => $id, 'type' => OrgChart::POSITION, 'x' => 10, 'y' => 10, 'boxes' => [['title' => $title, 'name' => $name]]];
        OrgChart::query()->updateOrCreate(['company_id' => $company->id], ['data' => ['nodes' => [
            $box('a', 'Logistics Executive', 'PERSON  A'),
            $box('b', 'Accounts Executive', 'Person B'),
            $box('d', 'Sales Executive', 'person d'),
            $box('e1', 'Accounts Executive', 'Person E'),
            $box('e2', 'Accounts Senior Executive', 'Person E'),
        ], 'links' => []]]);

        (require database_path('migrations/2026_12_19_100000_staff_move_to_chart_roles.php'))->up();

        // moved: the position's role, and still a dispatcher wherever the system asks for one by name
        $logistics = $logistics->fresh();
        $this->assertSame(['logistics_executive'], $logistics->roles->pluck('name')->all());
        $this->assertSame('dispatcher', Role::findByName('logistics_executive', 'web')->base_role);
        $this->assertTrue($logistics->hasRole('dispatcher'));
        $this->assertTrue($logistics->hasAnyRole(['finance', 'dispatcher']));
        $this->assertFalse($logistics->hasRole('finance'));
        $this->assertTrue(User::query()->role('dispatcher')->whereKey($logistics->id)->exists());
        $this->assertFalse(User::query()->role('finance')->whereKey($logistics->id)->exists());
        $this->assertContains('logistics_executive', Permissions::actingAs(['dispatcher']));

        $sales = $sales->fresh();
        $this->assertSame(['sales_executive'], $sales->roles->pluck('name')->all());
        $this->assertTrue($sales->isSalesperson());
        $this->assertTrue(User::query()->orderHandlers()->whereKey($sales->id)->exists());

        // kept: a position of another kind of role (a counter on an accounts position), not on a chart, on two positions
        $this->assertSame(['counter'], $otherKind->fresh()->roles->pluck('name')->all());
        $this->assertSame(['dispatcher'], $notOnChart->fresh()->roles->pluck('name')->all());
        $this->assertSame(['finance'], $twice->fresh()->roles->pluck('name')->all());

        // a built-in role somebody holds is still shown; one nobody holds is not, on Roles & Permission and on Users
        $this->assertNotContains('dispatcher', Permissions::retiredRoles());
        $this->actingAs(User::query()->role('super_admin')->firstOrFail(), 'web');
        $this->assertContains('Finance', UserResource::staffRoleOptions());
        Role::findByName('storekeeper', 'web')->users()->count() ?: User::factory()->create(['email' => 'store@move.test'])->assignRole('storekeeper');
        $this->assertContains('Storekeeper', UserResource::staffRoleOptions());

        DB::table('model_has_roles')->where('role_id', Role::findByName('storekeeper', 'web')->id)->delete();
        Permissions::flush();
        $this->assertContains('storekeeper', Permissions::retiredRoles());
        // Branch Manager is on the client's list (30 Dec 2026) and always stays
        $this->assertNotContains('branch_manager', Permissions::retiredRoles());
        $this->assertNotContains('storekeeper', (new RolesPermissionsPage)->roleNames());
        $this->assertContains('dispatcher', (new RolesPermissionsPage)->roleNames());
        $this->assertNotContains('Storekeeper', UserResource::staffRoleOptions());
        $this->assertContains('Logistics Executive', UserResource::staffRoleOptions());
    }

    public function test_the_rest_move_by_kind_and_a_salesperson_on_another_position_stays_a_salesperson(): void
    {
        $this->seed();
        $company = Company::query()->where('code', 'KL')->firstOrFail();

        $staff = function (string $name, string $role) use ($company): User {
            $user = User::factory()->create(['name' => $name, 'email' => str_replace(' ', '.', strtolower($name)).'@kind.test', 'is_active' => true]);
            $user->assignRole($role);
            $user->companies()->attach($company->id, ['is_default' => true]);

            return $user;
        };

        $twoPlaces = $staff('Person F', 'counter');
        $sells = $staff('Person G', 'salesperson');
        $manager = $staff('Person H', 'branch_manager');
        $noChart = $staff('Person I', 'dispatcher');
        $salesNoChart = $staff('Person J', 'salesperson');

        foreach (['admin_senior_executive' => 'counter', 'credit_control_senior_executive' => 'finance', 'logistics_executive' => 'dispatcher', 'admin_executive' => 'counter'] as $name => $base) {
            Role::findOrCreate($name, 'web')->forceFill(['base_role' => $base])->save();
        }

        $box = fn (string $id, string $title, string $name) => ['id' => $id, 'type' => OrgChart::POSITION, 'x' => 10, 'y' => 10, 'boxes' => [['title' => $title, 'name' => $name]]];
        OrgChart::query()->updateOrCreate(['company_id' => $company->id], ['data' => ['nodes' => [
            $box('f1', 'Admin Senior Executive', 'Person F'),
            $box('f2', 'Credit Control Senior Executive', 'Person F'),
            $box('g', 'Logistics Executive', 'Person G'),
            $box('h', 'Branch Manager', 'Person H'),
        ], 'links' => []]]);

        (require database_path('migrations/2026_12_19_110000_staff_move_to_chart_roles_by_kind.php'))->up();

        // on two positions: the one that acts as the role held
        $this->assertSame(['admin_senior_executive'], $twoPlaces->fresh()->roles->pluck('name')->all());

        // a salesperson on a logistics position: that role, and still a salesperson
        $sells = $sells->fresh();
        $this->assertEqualsCanonicalizing(['logistics_executive', 'salesperson'], $sells->roles->pluck('name')->all());
        $this->assertTrue($sells->isSalesperson());
        $this->assertSame(Role::findByName('logistics_executive', 'web')->id, UserResource::staffRoleId($sells));
        $this->assertTrue(UserResource::alsoSalesperson($sells));

        // a position named as the built-in role is that role; not on a chart: by kind, a salesperson stays
        $this->assertSame(['branch_manager'], $manager->fresh()->roles->pluck('name')->all());
        $this->assertSame(['logistics_executive'], $noChart->fresh()->roles->pluck('name')->all());
        $this->assertSame(['salesperson'], $salesNoChart->fresh()->roles->pluck('name')->all());

        // the role is still edited on Users: another role, with or without the salesperson switch
        $this->actingAs(User::query()->role('super_admin')->firstOrFail(), 'web');
        $admin = Role::findByName('admin_executive', 'web')->id;
        UserResource::syncStaffRole($sells, $admin, true);
        // the switch now gives Sales Team of the client's list (30 Dec 2026)
        $this->assertEqualsCanonicalizing(['admin_executive', 'sales_team'], $sells->fresh()->roles->pluck('name')->all());
        $this->assertTrue(UserResource::alsoSalesperson($sells->fresh()));
        UserResource::syncStaffRole($sells, $admin);
        $this->assertSame(['admin_executive'], $sells->fresh()->roles->pluck('name')->all());
        $this->assertFalse($sells->fresh()->isSalesperson());
    }

    public function test_staff_not_on_a_chart_are_removed_and_one_with_history_is_set_inactive(): void
    {
        $this->seed();
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $make = function (string $name, string $role, array $more = []): User {
            $user = User::factory()->create(['name' => $name, 'email' => str_replace(' ', '.', strtolower($name)).'@clean.test', 'is_active' => true] + $more);
            $user->assignRole($role);

            return $user;
        };

        $onChart = $make('Person K', 'counter');
        $picked = $make('Person L', 'counter', ['org_chart_position' => $company->id.':x']);
        $unused = $make('Person M', 'finance');
        $branchAdmin = $make('Person N', 'branch_admin');
        $superAdmin = User::query()->role('super_admin')->firstOrFail();
        $portal = User::query()->role('customer')->firstOrFail();
        // a seeded staff account that an order points at
        $used = User::query()->whereKey(DB::table('quotations')->whereNotNull('salesperson_id')->value('salesperson_id'))->first();

        OrgChart::query()->updateOrCreate(['company_id' => $company->id], ['data' => ['nodes' => [
            ['id' => 'k', 'type' => OrgChart::POSITION, 'x' => 10, 'y' => 10, 'boxes' => [['title' => 'Clerk', 'name' => 'person k']]],
        ], 'links' => []]]);

        (require database_path('migrations/2026_12_19_120000_remove_staff_not_on_the_chart.php'))->up();

        $this->assertNotNull($onChart->fresh());
        $this->assertNotNull($picked->fresh());
        $this->assertNull($unused->fresh());
        $this->assertDatabaseMissing('model_has_roles', ['model_id' => $unused->id, 'model_type' => $unused->getMorphClass()]);
        $this->assertTrue((bool) $branchAdmin->fresh()?->is_active);
        $this->assertTrue((bool) $superAdmin->fresh()?->is_active);
        $this->assertNotNull($portal->fresh());

        if ($used && ! $used->hasAnyRole(['super_admin', 'branch_admin'])) {
            $this->assertFalse((bool) $used->fresh()->is_active);
        }
    }
}
