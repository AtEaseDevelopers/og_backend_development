<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\OrgChart;
use App\Filament\Pages\ReportsHub;
use App\Filament\Pages\RolesPermissionsPage;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolesPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // the roles and permissions kept in memory belong to the database of the test before
        Permissions::flush();
        $this->seed();
        Permissions::flush();
    }

    private function admin(): User
    {
        return User::query()->where('is_hq', true)->first() ?? User::query()->role('super_admin')->firstOrFail();
    }

    private function actingOnPanel(User $user): void
    {
        $this->actingAs($user, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant(Company::query()->firstOrFail());
        Permissions::flush();
    }

    public function test_each_role_starts_with_what_it_could_do_before(): void
    {
        $finance = Role::findByName('finance', 'web');
        $clerk = Role::findByName('salesperson', 'web');

        $this->assertTrue($finance->hasPermissionTo('reports.view'));
        $this->assertTrue($finance->hasPermissionTo('billing.review_payment'));
        $this->assertFalse($finance->hasPermissionTo('orders.override_price'));
        $this->assertFalse($clerk->hasPermissionTo('reports.view'));
        $this->assertTrue($clerk->hasPermissionTo('orders.create'));
        // nobody but a super admin changes roles and permissions to start with
        $this->assertFalse(Role::findByName('branch_admin', 'web')->hasPermissionTo('settings.roles'));
    }

    public function test_a_box_ticked_and_unticked_on_the_page_changes_what_the_role_may_do(): void
    {
        $this->actingOnPanel($this->admin());
        $key = RolesPermissionsPage::key('reports.view');

        Livewire::test(RolesPermissionsPage::class)
            ->assertSet("matrix.$key.salesperson", false)
            ->assertSet("matrix.$key.finance", true)
            ->set("matrix.$key.salesperson", true)
            ->call('save');
        $this->assertTrue(Role::findByName('salesperson', 'web')->fresh()->hasPermissionTo('reports.view'));
        // the other roles are as they were
        $this->assertTrue(Role::findByName('finance', 'web')->fresh()->hasPermissionTo('reports.view'));

        Livewire::test(RolesPermissionsPage::class)
            ->assertSet("matrix.$key.salesperson", true)
            ->set("matrix.$key.salesperson", false)
            ->set("matrix.$key.finance", false)
            ->call('save');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse(Role::findByName('salesperson', 'web')->fresh()->hasPermissionTo('reports.view'));
        $this->assertFalse(Role::findByName('finance', 'web')->fresh()->hasPermissionTo('reports.view'));
    }

    public function test_the_page_is_for_those_with_the_permission_only(): void
    {
        $finance = User::query()->role('finance')->firstOrFail();
        $this->actingOnPanel($finance);

        $this->assertFalse(RolesPermissionsPage::canAccess());
        $this->assertTrue(ReportsHub::canAccess());
    }

    public function test_a_role_can_be_view_only_on_a_module(): void
    {
        $role = Role::findByName('counter', 'web');
        // to start with a counter clerk does everything on customers
        $this->assertTrue($role->hasPermissionTo('customers.view'));
        $this->assertTrue($role->hasPermissionTo('customers.edit'));

        $role->revokePermissionTo(['customers.create', 'customers.edit', 'customers.delete']);
        $clerk = User::query()->role('counter')->firstOrFail();
        $clerk->forceFill(['sa_location_id' => \App\Domains\MasterData\Models\SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => \App\Domains\MasterData\Models\Company::query()->value('id'), 'branch_id' => \App\Domains\MasterData\Models\Branch::query()->where('code', 'KL')->value('id'), 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true])->id])->saveQuietly();
        $this->actingOnPanel($clerk);
        $customer = \App\Domains\MasterData\Models\Customer::query()->firstOrFail();

        $resource = \App\Filament\Resources\CustomerResource::class;
        $this->assertTrue($resource::canViewAny());
        $this->assertFalse($resource::canCreate());
        $this->assertFalse($resource::canEdit($customer));
        $this->assertFalse($resource::canDelete($customer));
        // another module is untouched
        $this->assertTrue(\App\Filament\Resources\LocationResource::canCreate());

        // on the list itself: no New, no Import, no Edit on a row; View stays
        $customer = \App\Domains\MasterData\Models\Customer::query()->whereNotNull('company_id')->firstOrFail();
        Filament::setTenant($customer->company);
        Livewire::test(\App\Filament\Resources\CustomerResource\Pages\ListCustomers::class)
            ->assertActionHidden('create')
            ->assertActionHidden('importSpecialPrice')
            ->assertTableActionHidden('edit', $customer)
            ->assertTableActionVisible('view', $customer);

        // with the Edit and Create ticks back, the buttons are back
        $role->givePermissionTo(['customers.create', 'customers.edit']);
        Permissions::flush();
        $this->actingOnPanel($clerk->fresh());
        Filament::setTenant($customer->company);
        Livewire::test(\App\Filament\Resources\CustomerResource\Pages\ListCustomers::class)
            ->assertActionVisible('create')
            ->assertActionVisible('importSpecialPrice')
            ->assertTableActionVisible('edit', $customer);
        $role->revokePermissionTo(['customers.create', 'customers.edit']);
        Permissions::flush();
        $this->actingOnPanel($clerk->fresh());

        // the custom buttons of the module's screens follow the same ticks; reading ones stay
        $this->assertSame('view', \App\Support\ActionGate::abilityOf('previewPdf'));
        $this->assertSame('view', \App\Support\ActionGate::abilityOf('customerHistory'));
        $this->assertSame('create', \App\Support\ActionGate::abilityOf('importSpecialPrice'));
        $this->assertSame('delete', \App\Support\ActionGate::abilityOf('delete'));
        $this->assertSame('edit', \App\Support\ActionGate::abilityOf('assignLorry'));
        $this->assertFalse(Permissions::can($resource, 'edit'));
        $this->assertTrue(Permissions::can($resource, 'view'));
        // a module without a Delete tick (orders) asks for Edit instead
        $this->assertTrue(Permissions::can(\App\Filament\Pages\Orders::class, 'delete'));
    }

    public function test_staff_sign_in_to_the_admin_panel_with_their_user_id(): void
    {
        $admin = $this->admin();
        // a user saved without a Staff ID gets one from their email
        $this->assertNotEmpty($admin->login_id);
        $admin->forceFill(['login_id' => 'Admin'])->save();
        $this->assertSame('admin', $admin->fresh()->login_id);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // the email no longer signs in; the Staff ID does, in any case
        Livewire::test(\App\Filament\Pages\Auth\Login::class)
            ->fillForm(['login_id' => $admin->email, 'password' => 'password'])
            ->call('authenticate')
            ->assertHasErrors(['data.login_id']);
        $this->assertGuest('web');

        Livewire::test(\App\Filament\Pages\Auth\Login::class)
            ->fillForm(['login_id' => 'ADMIN', 'password' => 'wrong-password'])
            ->call('authenticate')
            ->assertHasErrors(['data.login_id']);

        Livewire::test(\App\Filament\Pages\Auth\Login::class)
            ->fillForm(['login_id' => ' ADMIN ', 'password' => 'password'])
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->assertAuthenticatedAs($admin->fresh(), 'web');
    }

    public function test_an_admin_sees_and_changes_a_users_password_on_the_users_page(): void
    {
        $admin = $this->admin();
        $clerk = User::query()->role('counter')->firstOrFail();
        $clerk->forceFill(['sa_location_id' => \App\Domains\MasterData\Models\SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => \App\Domains\MasterData\Models\Company::query()->value('id'), 'branch_id' => \App\Domains\MasterData\Models\Branch::query()->where('code', 'KL')->value('id'), 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true])->id])->saveQuietly();
        $oldHash = $clerk->password;
        $this->actingOnPanel($admin);

        // a password set before the copy was kept is not shown; saving without the tick leaves it alone
        Livewire::test(EditUser::class, ['record' => $clerk->getRouteKey()])
            ->assertSet('data.current_password', null)
            ->assertSee('Not recorded')
            ->assertSee('Change password')
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame($oldHash, $clerk->fresh()->password);

        // ticked: a new password is typed, saved hashed, and shown as text afterwards
        Livewire::test(EditUser::class, ['record' => $clerk->getRouteKey()])
            ->set('data.change_password', true)
            ->set('data.password', 'Lorry-2026')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.change_password', false)
            ->assertSet('data.current_password', 'Lorry-2026');
        $clerk = $clerk->fresh();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Lorry-2026', $clerk->password));
        $this->assertSame('Lorry-2026', $clerk->password_readable);
        $this->assertStringNotContainsString('Lorry-2026', (string) \Illuminate\Support\Facades\DB::table('users')->where('id', $clerk->id)->value('password_readable'));
        Livewire::test(EditUser::class, ['record' => $clerk->getRouteKey()])->assertSet('data.current_password', 'Lorry-2026');

        // ticked and left empty: a new password is asked for
        Livewire::test(EditUser::class, ['record' => $clerk->getRouteKey()])
            ->set('data.change_password', true)
            ->call('save')
            ->assertHasFormErrors(['password' => 'required']);

        // changed somewhere else (a reset link): the copy would be wrong, so it is dropped
        $clerk->forceFill(['password' => 'Another-1'])->save();
        $this->assertNull($clerk->fresh()->password_readable);
    }

    public function test_a_user_has_one_role_picked_on_the_users_page(): void
    {
        $admin = $this->admin();
        $clerk = User::query()->role('counter')->firstOrFail();
        $clerk->forceFill(['sa_location_id' => \App\Domains\MasterData\Models\SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => \App\Domains\MasterData\Models\Company::query()->value('id'), 'branch_id' => \App\Domains\MasterData\Models\Branch::query()->where('code', 'KL')->value('id'), 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true])->id])->saveQuietly();
        $finance = Role::findByName('finance', 'web');
        $this->actingOnPanel($admin);

        Livewire::test(EditUser::class, ['record' => $clerk->getRouteKey()])
            ->assertSet('data.role_id', Role::findByName('counter', 'web')->id)
            ->set('data.role_id', $finance->id)
            ->call('save')
            ->assertHasNoFormErrors();

        Permissions::flush();
        $this->assertSame(['finance'], $clerk->fresh()->roles->pluck('name')->all());

        // a driver's hidden role stays when a staff role is picked
        $driver = User::query()->role('driver')->firstOrFail();
        $driver->forceFill(['sa_location_id' => \App\Domains\MasterData\Models\SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => \App\Domains\MasterData\Models\Company::query()->value('id'), 'branch_id' => \App\Domains\MasterData\Models\Branch::query()->where('code', 'KL')->value('id'), 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true])->id])->saveQuietly();
        Livewire::test(EditUser::class, ['record' => $driver->getRouteKey()])
            ->assertSet('data.role_id', null)
            ->set('data.role_id', $finance->id)
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertEqualsCanonicalizing(['driver', 'finance'], $driver->fresh()->roles->pluck('name')->all());
    }

    public function test_the_organisation_chart_is_each_companys_own_and_saved_by_admin_roles(): void
    {
        $this->actingOnPanel($this->admin());
        $company = Company::query()->where('is_active', true)->orderBy('code')->firstOrFail();
        $chartOf = fn () => OrgChart::query()->where('company_id', $company->id)->first();

        // the roles follow the chart's positions (user, 15 Dec 2026): one each, starting from the nearest built-in role;
        // the role list of 14 Dec is gone
        // (run again here: on a new database the built-in roles get their permissions after the migrations)
        \Spatie\Permission\Models\Role::query()->whereIn('name', ['accounts_executive', 'finance_admin_hr_manager', 'store_supervisor', 'clerk'])->get()->each->delete();
        \Spatie\Permission\Models\Role::create(['name' => 'warehouse', 'guard_name' => 'web']);
        (require database_path('migrations/2026_12_16_120000_roles_follow_org_chart.php'))->up();
        $perms = fn (string $role) => \Spatie\Permission\Models\Role::findByName($role, 'web')->permissions->pluck('name')->sort()->values()->all();
        $this->assertSame($perms('finance'), $perms('accounts_executive'));
        $this->assertSame($perms('branch_manager'), $perms('finance_admin_hr_manager'));
        $this->assertSame($perms('storekeeper'), $perms('store_supervisor'));
        $this->assertSame($perms('counter'), $perms('clerk'));
        $this->assertFalse(\Spatie\Permission\Models\Role::query()->whereIn('name', ['accounts_team', 'warehouse'])->exists());

        // a company with no chart shows the default format (user, 14 Dec 2026)
        $page = Livewire::test(\App\Filament\Pages\OrganisationChartPage::class)->set('chartCompany', (string) $company->id)->assertSee($company->name);
        $shown = $page->instance()->chartData();
        $this->assertTrue($shown['default']);
        $this->assertContains('Logistics Department', array_column($shown['nodes'], 'title'));
        $this->assertNull($chartOf());

        // Save sends the chart as drawn: boxes anywhere, texts cut and trimmed, one line between two at most, none to
        // itself or to a part that is not there
        $page->call('saveChart', [
            'nodes' => [
                ['id' => 'a', 'type' => 'position', 'x' => 40.4, 'y' => 10, 'boxes' => [['title' => '  Director ', 'name' => 'Person A'], ['title' => 'Director', 'name' => 'Person B']]],
                ['id' => 'b', 'type' => 'position', 'x' => 300, 'y' => -5, 'boxes' => []],
                ['id' => 'c', 'type' => 'department', 'x' => 20, 'y' => 200, 'title' => 'Fleet Department', 'groups' => [['name' => 'Workshop', 'members' => [['name' => 'Person C', 'title' => str_repeat('M', 200)]]]]],
                ['id' => 'a', 'type' => 'position', 'x' => 0, 'y' => 0, 'boxes' => [['title' => 'Twice', 'name' => '']]],
            ],
            'links' => [['from' => 'a', 'to' => 'c'], ['from' => 'c', 'to' => 'a'], ['from' => 'a', 'to' => 'c'], ['from' => 'b', 'to' => 'b'], ['from' => 'b', 'to' => 'zz'], ['from' => 'b', 'to' => 'c']],
        ])->assertHasNoErrors();
        $data = $chartOf()->data;
        $this->assertSame(['a', 'b', 'c'], array_column($data['nodes'], 'id'));
        $this->assertSame(['x' => 40, 'y' => 10], ['x' => $data['nodes'][0]['x'], 'y' => $data['nodes'][0]['y']]);
        $this->assertSame([['id' => 'a-b0', 'title' => 'Director', 'name' => 'Person A'], ['id' => 'a-b1', 'title' => 'Director', 'name' => 'Person B']], $data['nodes'][0]['boxes']);

        // a user put in a box on the user form shows there by themselves, and is gone once inactive (user, 15 Dec 2026)
        $place = $company->id.':a-b1';
        $this->assertSame('Director', OrgChart::positionOptions([$company])[$company->name][$place]);
        $this->assertSame('Fleet Department · Workshop · '.str_repeat('M', 120), OrgChart::positionOptions([$company])[$company->name][$company->id.':c-g0m0']);
        $staff = User::query()->role('counter')->firstOrFail();
        $staff->update(['org_chart_position' => $place, 'is_active' => true]);
        $this->assertSame(['a-b1' => [$staff->name]], (array) $page->instance()->chartData()['staff']);
        $staff->update(['is_active' => false]);
        $this->assertSame([], (array) $page->instance()->chartData()['staff']);
        $staff->update(['is_active' => true]);
        $this->assertSame(0, $data['nodes'][1]['y']);
        $this->assertCount(1, $data['nodes'][1]['boxes']);
        $this->assertSame(120, mb_strlen($data['nodes'][2]['groups'][0]['members'][0]['title']));
        $this->assertSame([['from' => 'a', 'to' => 'c'], ['from' => 'b', 'to' => 'c']], $data['links']);
        $this->assertFalse($page->instance()->chartData()['default']);

        // another company still has the default
        $other = Company::query()->where('is_active', true)->where('id', '!=', $company->id)->first();
        if ($other) {
            $this->assertTrue($page->set('chartCompany', (string) $other->id)->instance()->chartData()['default']);
        }

        // a role without the page cannot open it
        $this->actingOnPanel(User::query()->role('counter')->firstOrFail());
        Livewire::test(\App\Filament\Pages\OrganisationChartPage::class)->assertForbidden();
    }

    public function test_buttons_are_at_the_top_and_hidden_without_the_permission(): void
    {
        $admin = $this->admin();
        $clerk = User::query()->role('counter')->firstOrFail();
        $clerk->forceFill(['sa_location_id' => \App\Domains\MasterData\Models\SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => \App\Domains\MasterData\Models\Company::query()->value('id'), 'branch_id' => \App\Domains\MasterData\Models\Branch::query()->where('code', 'KL')->value('id'), 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true])->id])->saveQuietly();
        $this->actingOnPanel($admin);

        // the form's buttons are in the page header (top right), none under the form
        $page = Livewire::test(EditUser::class, ['record' => $clerk->getRouteKey()])
            ->assertActionVisible('save')
            ->assertActionVisible('cancel');
        $headerNames = collect($page->instance()->getCachedHeaderActions())->map(fn ($action) => $action->getName())->all();
        $this->assertSame(['cancel', 'save'], array_values(array_intersect($headerNames, ['cancel', 'save'])));
        $this->assertSame([], $page->instance()->getCachedFormActions());

        // Delete is first and apart, the page's other buttons next, then Cancel, and Save at the far right
        $customer = \App\Domains\MasterData\Models\Customer::query()->whereNotNull('company_id')->firstOrFail();
        Filament::setTenant($customer->company);
        $names = collect(Livewire::test(\App\Filament\Resources\CustomerResource\Pages\EditCustomer::class, ['record' => $customer->getRouteKey()])
            ->instance()->getCachedHeaderActions())->map(fn ($action) => $action->getName())->values()->all();
        $this->assertSame('save', end($names));
        $this->assertSame('cancel', $names[count($names) - 2]);
        if (in_array('delete', $names, true)) {
            $this->assertSame('delete', $names[0]);
        }

        // a salesperson cannot decide a credit approval or review a payment: the buttons are not there at all
        $this->assertFalse(Role::findByName('salesperson', 'web')->hasPermissionTo('orders.credit_approval'));
        $gate = new \ReflectionClass(\App\Support\ActionGate::class);
        $special = $gate->getConstant('SPECIAL');
        $this->assertSame('orders.credit_approval', $special['OrderDetail:creditDecision']);
        $this->assertSame('billing.review_payment', $special['PaymentSubmissionResource:approve']);
        foreach ($special as $permission) {
            $this->assertArrayHasKey($permission, Permissions::catalog());
        }
    }

    public function test_one_users_own_exception_wins_over_the_role(): void
    {
        $admin = $this->admin();
        // a counter clerk: the role cannot open reports and can create orders
        $clerk = User::query()->role('counter')->firstOrFail();
        $clerk->forceFill(['sa_location_id' => \App\Domains\MasterData\Models\SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => \App\Domains\MasterData\Models\Company::query()->value('id'), 'branch_id' => \App\Domains\MasterData\Models\Branch::query()->where('code', 'KL')->value('id'), 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true])->id])->saveQuietly();
        $this->assertFalse(Permissions::allows('reports.view', $clerk));
        $this->assertTrue(Permissions::allows('orders.create', $clerk));

        // on the user's edit page: tick reports (the role cannot), untick creating orders (the role can)
        $this->actingOnPanel($admin);
        Livewire::test(EditUser::class, ['record' => $clerk->getRouteKey()])
            ->assertSee('Permissions (this user only)')
            ->assertSet('data.permission_effective.reports__view', false)
            ->assertSet('data.permission_effective.orders__create', true)
            ->set('data.permission_effective.reports__view', true)
            ->set('data.permission_effective.orders__create', false)
            ->call('save')
            ->assertHasNoFormErrors();

        Permissions::flush();
        $clerk = $clerk->fresh();
        $this->assertSame(['orders.create' => 'deny', 'reports.view' => 'allow'], collect(Permissions::overridesFor($clerk))->sortKeys()->all());
        $this->assertTrue(Permissions::allows('reports.view', $clerk));
        $this->assertFalse(Permissions::allows('orders.create', $clerk));
        // another user of the same role still follows the role
        $other = User::query()->role('counter')->whereKeyNot($clerk->id)->first();
        if ($other) {
            $this->assertFalse(Permissions::allows('reports.view', $other));
            $this->assertTrue(Permissions::allows('orders.create', $other));
        }

        // the boxes put back as the role: no exception is left
        $this->actingOnPanel($admin);
        Livewire::test(EditUser::class, ['record' => $clerk->getRouteKey()])
            ->assertSet('data.permission_effective.reports__view', true)
            ->set('data.permission_effective.reports__view', false)
            ->set('data.permission_effective.orders__create', true)
            ->call('save')
            ->assertHasNoFormErrors();

        Permissions::flush();
        $this->assertSame([], Permissions::overridesFor($clerk));
        $this->assertFalse(Permissions::allows('reports.view', $clerk->fresh()));
    }
}
