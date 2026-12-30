<?php

namespace App\Support;

use App\Filament\Pages;
use App\Filament\Resources;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * What each role may do (user, 13 Nov 2026: Master Data → Roles & Permission, ticked per role).
 *
 * Two kinds of permission:
 *  - a MODULE (orders, customers, billing …) is split into View / Create / Edit / Delete, each its own tick, so a role
 *    can be given "view only": the permission is "<module>.<ability>" (customers.view, customers.edit …);
 *  - an ACTION is one tick for one thing (release an order, review a payment, open reports …).
 *
 * The list is fixed here; which role has which is kept in the database (the roles' permissions) and changed on the
 * Roles & Permission page. A user gets a permission from any of their roles; their own exception
 * (user_permission_overrides: allow or deny) comes first; a super admin (and HQ) may do everything.
 *
 * `roles` is what the role could do before the page existed: applied once, when the permissions are first created
 * (syncDefaults), so nobody gained or lost access on the day it went in.
 */
class Permissions
{
    /** The staff roles that enter the admin panel (User::canAccessPanel). */
    public const STAFF = ['super_admin', 'branch_admin', 'branch_manager', 'counter', 'finance', 'dispatcher', 'salesperson', 'storekeeper'];

    private const MANAGERS = ['super_admin', 'branch_admin', 'branch_manager'];

    private const DISPATCH = ['super_admin', 'branch_admin', 'branch_manager', 'dispatcher'];

    private const ADMINS = ['super_admin', 'branch_admin'];

    public const ABILITIES = ['view' => 'View', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete'];

    /**
     * The modules, each split into its abilities. `note` says what the module covers.
     *
     * @var array<string, array{group: string, label: string, note: string, abilities: list<string>, roles: list<string>}>
     */
    public const MODULES = [
        'orders' => ['group' => 'Orders', 'label' => 'Orders', 'note' => 'orders, customer order review, credit approval list', 'abilities' => ['view', 'create', 'edit'], 'roles' => self::STAFF],
        'quotations' => ['group' => 'Quotations', 'label' => 'Quotations', 'note' => 'quotations and price lists', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::STAFF],
        'csn' => ['group' => 'CSN & Dispatch', 'label' => 'Consignment notes', 'note' => 'CSNs, delivery orders, subsheets, unreturned CSNs; Edit covers assign to lorry, subsheets and the other buttons', 'abilities' => ['view', 'edit'], 'roles' => self::STAFF],
        'jobsheets' => ['group' => 'CSN & Dispatch', 'label' => 'Jobs', 'note' => 'jobs, daily lorry schedule, break-bulk, failed deliveries', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::STAFF],
        'billing' => ['group' => 'Billing', 'label' => 'Billing', 'note' => 'invoices, payments, refund notes, statements, COD, cash bill counter', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::STAFF],
        'commission' => ['group' => 'Commission', 'label' => 'Commission', 'note' => 'commission batches, rules and purchase orders', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::STAFF],
        'customers' => ['group' => 'Customers', 'label' => 'Customers', 'note' => 'customers, consignors / consignees, leads', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::STAFF],
        'products' => ['group' => 'Master Data', 'label' => 'Products & pricing', 'note' => 'measurements, items, chartered lorry, drop-off charges, areas', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::STAFF],
        'fleet' => ['group' => 'Master Data', 'label' => 'Fleet', 'note' => 'drivers, lorry database, lorry companies, vehicle maintenance', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::STAFF],
        'transfer_stores' => ['group' => 'Master Data', 'label' => 'Transfer codes & stores', 'note' => 'transfer codes and stores', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::STAFF],
        'company' => ['group' => 'Master Data', 'label' => 'Company & branches', 'note' => 'the company and its branches', 'abilities' => ['view', 'create', 'edit'], 'roles' => self::ADMINS],
        'users' => ['group' => 'System Settings', 'label' => 'Users', 'note' => 'users and the organisation chart', 'abilities' => ['view', 'create', 'edit', 'delete'], 'roles' => self::ADMINS],
    ];

    /**
     * The single actions. `kinds` are the tags shown behind the name (View, Edit, Approve …).
     *
     * @var array<string, array{group: string, label: string, kinds: list<string>, roles: list<string>}>
     */
    public const ACTIONS = [
        'orders.override_price' => ['group' => 'Orders', 'label' => 'Enter a price different from the price list', 'kinds' => ['Edit'], 'roles' => self::MANAGERS],
        'orders.release' => ['group' => 'Orders', 'label' => 'Release an order held for payment or credit', 'kinds' => ['Approve'], 'roles' => ['super_admin', 'branch_admin', 'branch_manager', 'finance']],
        'orders.credit_approval' => ['group' => 'Orders', 'label' => 'Approve or reject a credit approval', 'kinds' => ['Approve'], 'roles' => self::MANAGERS],
        // edit a confirmed order, its CSN follows (client, 26 Nov 2026) - mostly admins
        'orders.amend' => ['group' => 'Orders', 'label' => 'Amend a confirmed order (its CSN follows; a Cash order pays the balance)', 'kinds' => ['Edit'], 'roles' => self::ADMINS],
        // an order whose Cash Bill is paid: who holds this edits it and approves the edit requests of the others (user, 12 Dec 2026)
        'orders.approve_cashbill_edit' => ['group' => 'Orders', 'label' => 'Approve the edit of an order whose Cash Bill is paid', 'kinds' => ['Approve'], 'roles' => self::ADMINS],
        // an order keyed in for an earlier day (user, 19 Dec 2026): who holds this sees Order date on Create order
        'orders.backdate' => ['group' => 'Orders', 'label' => 'Create an order with an earlier order date', 'kinds' => ['Create'], 'roles' => self::ADMINS],
        // a director approved a charge below the minimum (user, 19 Dec 2026): who holds this can take the
        // "Minimum charge" line off a block on Create / Edit order
        'orders.below_minimum' => ['group' => 'Orders', 'label' => 'Charge an order below the minimum charge', 'kinds' => ['Edit'], 'roles' => ['super_admin']],
        // void an order at any stage: its CSN, lorry jobs, commission and bill follow (user, 10 Dec 2026)
        'orders.void' => ['group' => 'Orders', 'label' => 'Void an order (its CSN, lorry jobs, commission and bill are cancelled)', 'kinds' => ['Delete'], 'roles' => self::ADMINS],
        'orders.revise_confirmed' => ['group' => 'Orders', 'label' => 'Revise an order after it is confirmed', 'kinds' => ['Edit'], 'roles' => ['super_admin']],
        'orders.reassign_salesperson' => ['group' => 'Orders', 'label' => 'Change a locked salesperson of an order', 'kinds' => ['Edit'], 'roles' => ['super_admin']],
        'csn.claim' => ['group' => 'CSN & Dispatch', 'label' => 'Claim a consignment note', 'kinds' => ['Edit'], 'roles' => ['super_admin', 'branch_admin', 'branch_manager', 'dispatcher', 'storekeeper', 'counter']],
        'csn.returned_desk' => ['group' => 'CSN & Dispatch', 'label' => 'Returned CSNs desk', 'kinds' => ['View', 'Edit'], 'roles' => ['super_admin', 'branch_admin', 'branch_manager', 'counter', 'storekeeper', 'finance']],
        'dispatch.monitoring' => ['group' => 'CSN & Dispatch', 'label' => 'Delivery Monitoring', 'kinds' => ['View'], 'roles' => self::DISPATCH],
        'dispatch.shared' => ['group' => 'CSN & Dispatch', 'label' => 'Shared Dispatch', 'kinds' => ['View', 'Edit'], 'roles' => self::DISPATCH],
        'dispatch.transfer_task' => ['group' => 'CSN & Dispatch', 'label' => 'Move a delivery to another lorry or driver', 'kinds' => ['Edit'], 'roles' => self::DISPATCH],
        'billing.review_payment' => ['group' => 'Billing', 'label' => 'Review a payment (approve or reject)', 'kinds' => ['Approve'], 'roles' => ['super_admin', 'branch_admin', 'branch_manager', 'finance', 'counter']],
        'billing.edit_payment' => ['group' => 'Billing', 'label' => 'Edit a recorded payment', 'kinds' => ['Edit'], 'roles' => ['super_admin', 'branch_admin', 'branch_manager', 'finance', 'counter']],
        // goods returned and the invoice amount changes (client, 6 Dec 2026)
        'billing.credit_note' => ['group' => 'Billing', 'label' => 'Issue a Credit Note (goods returned)', 'kinds' => ['Create'], 'roles' => ['super_admin', 'branch_admin', 'branch_manager', 'finance']],
        'customers.portal_approvals' => ['group' => 'Customers', 'label' => 'Portal registrations and customer profile changes', 'kinds' => ['Approve'], 'roles' => ['super_admin', 'branch_manager', 'finance']],
        'reports.view' => ['group' => 'Reports & Integrations', 'label' => 'Reports', 'kinds' => ['View'], 'roles' => ['super_admin', 'branch_admin', 'branch_manager', 'finance', 'dispatcher']],
        'integrations.autocount' => ['group' => 'Reports & Integrations', 'label' => 'AutoCount Sync', 'kinds' => ['View', 'Edit'], 'roles' => ['super_admin', 'finance', 'branch_manager']],
        'integrations.view' => ['group' => 'Reports & Integrations', 'label' => 'MyInvois e-Invoice and the notifications log', 'kinds' => ['View'], 'roles' => self::STAFF],
        'settings.notifications' => ['group' => 'System Settings', 'label' => 'Order notification settings', 'kinds' => ['Edit'], 'roles' => self::ADMINS],
        'settings.roles' => ['group' => 'System Settings', 'label' => 'Roles and permissions', 'kinds' => ['Edit'], 'roles' => ['super_admin']],
        // the Settings page (client's no. 26, via user 22 Dec 2026)
        'settings.numbering' => ['group' => 'System Settings', 'label' => 'Document numbering (number method, next number, link to AutoCount)', 'kinds' => ['Edit'], 'roles' => self::ADMINS],
        'settings.period_lock' => ['group' => 'System Settings', 'label' => 'Open or close a month (soft lock)', 'kinds' => ['Edit'], 'roles' => self::ADMINS],
        'settings.hard_lock' => ['group' => 'System Settings', 'label' => 'Set or open the hard lock (with the hard lock password)', 'kinds' => ['Edit'], 'roles' => ['super_admin']],
    ];

    /** The order of the groups on the page. */
    private const GROUPS = ['Orders', 'Quotations', 'CSN & Dispatch', 'Billing', 'Commission', 'Customers', 'Master Data', 'Reports & Integrations', 'System Settings'];

    /**
     * The permission a screen needs to open: a resource or page class => a permission, or several (any one opens it).
     * A class not listed is open to all staff. A class of a module also has its buttons checked (ActionGate).
     */
    public const SCREENS = [
        Pages\Orders::class => 'orders.view',
        Pages\OrderDetail::class => 'orders.view',
        Pages\PortalEnquiries::class => 'orders.view',
        Pages\CreditCustomerApproval::class => 'orders.view',
        Resources\CreditApprovalRequestResource::class => 'orders.view',
        Resources\OcrUploadResource::class => 'orders.view',
        Pages\CreateOrder::class => 'orders.create',
        Pages\EditOrder::class => 'orders.edit',
        Resources\QuoteResource::class => 'quotations.view',
        Pages\CreateQuotation::class => ['quotations.create', 'quotations.edit'],
        Resources\ConsignmentNoteResource::class => 'csn.view',
        Resources\DeliveryOrderResource::class => 'csn.view',
        Resources\SubsheetResource::class => 'csn.view',
        Resources\MissingCsnLogResource::class => 'csn.view',
        Pages\ReturnedCsnDesk::class => 'csn.returned_desk',
        Resources\JobSheetResource::class => 'jobsheets.view',
        Pages\DailyLorrySchedule::class => 'jobsheets.view',
        Resources\BreakBulkResource::class => 'jobsheets.view',
        Resources\FailedDeliveryResource::class => 'jobsheets.view',
        Pages\DeliveryMonitoring::class => 'dispatch.monitoring',
        Pages\SharedDispatch::class => 'dispatch.shared',
        Resources\InvoiceResource::class => 'billing.view',
        Resources\OtherInvoiceResource::class => 'billing.view',
        Resources\OtherItemResource::class => 'products.view',
        Resources\PaymentResource::class => 'billing.view',
        Resources\PaymentSubmissionResource::class => 'billing.view',
        Resources\RefundNoteResource::class => 'billing.view',
        Resources\PaymentVoucherResource::class => 'billing.view',
        Resources\EmployeeLoanResource::class => 'billing.view',
        Resources\DriverAdvanceResource::class => 'billing.view',
        Resources\CreditNoteResource::class => 'billing.view',
        Resources\DebitNoteResource::class => 'billing.view',
        Resources\StatementResource::class => 'billing.view',
        Pages\CodListing::class => 'billing.view',
        Pages\CodReconciliation::class => 'billing.view',
        Pages\CashBillCalculator::class => 'billing.view',
        Resources\CommissionBatchResource::class => 'commission.view',
        Resources\CommissionRuleResource::class => 'commission.view',
        Resources\CommissionSlipResource::class => 'commission.view',
        Resources\CustomerResource::class => 'customers.view',
        Resources\ConsignorConsigneeResource::class => 'customers.view',
        Resources\LeadResource::class => 'customers.view',
        Pages\PortalAccessApprovals::class => 'customers.portal_approvals',
        Pages\CustomerProfileChanges::class => 'customers.portal_approvals',
        Resources\UomResource::class => 'products.view',
        Resources\ItemProductResource::class => 'products.view',
        Resources\ItemResource::class => 'products.view',
        Resources\LorryProductResource::class => 'products.view',
        Resources\DropOffMinChargeResource::class => 'products.view',
        Resources\LocationResource::class => 'products.view',
        Resources\DriverResource::class => 'fleet.view',
        Resources\FleetVehicleResource::class => 'fleet.view',
        Resources\LorryResource::class => 'fleet.view',
        Resources\LorryCompanyResource::class => 'fleet.view',
        Resources\VehicleMaintenanceResource::class => 'fleet.view',
        Resources\TransferCodeResource::class => 'transfer_stores.view',
        Resources\StoreResource::class => 'transfer_stores.view',
        Resources\BranchResource::class => 'company.view',
        Resources\SaLocationResource::class => 'company.view',
        Pages\ReportsHub::class => 'reports.view',
        Pages\ReportDetail::class => 'reports.view',
        Pages\AutoCountSync::class => 'integrations.autocount',
        Resources\EinvoiceSubmissionResource::class => 'integrations.view',
        Resources\NotificationLogResource::class => 'integrations.view',
        Resources\UserResource::class => 'users.view',
        Pages\OrganisationChartPage::class => 'users.view',
        Pages\SystemSettingsPage::class => 'settings.notifications',
        Pages\Settings::class => ['settings.numbering', 'settings.period_lock', 'settings.hard_lock'],
        Pages\RolesPermissionsPage::class => 'settings.roles',
    ];

    /** @var array<int, array<string, bool>> the user's answers of this request */
    private static array $cache = [];

    /** @var array<string, array{group: string, label: string, note: ?string, kinds: list<string>, roles: list<string>}>|null */
    private static ?array $catalog = null;

    /**
     * Every permission, in the order of the page: per group its modules (one entry per ability), then its actions.
     *
     * @return array<string, array{group: string, label: string, note: ?string, kinds: list<string>, roles: list<string>}>
     */
    public static function catalog(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }

        $catalog = [];
        foreach (self::GROUPS as $group) {
            foreach (self::MODULES as $module => $entry) {
                if ($entry['group'] !== $group) {
                    continue;
                }
                foreach ($entry['abilities'] as $ability) {
                    $catalog[$module.'.'.$ability] = [
                        'group' => $group,
                        'label' => $entry['label'],
                        // what the module covers, said once, on its first row
                        'note' => $ability === $entry['abilities'][0] ? $entry['note'] : null,
                        'kinds' => [self::ABILITIES[$ability]],
                        'roles' => $entry['roles'],
                    ];
                }
            }
            foreach (self::ACTIONS as $name => $entry) {
                if ($entry['group'] === $group) {
                    $catalog[$name] = $entry + ['note' => null];
                }
            }
        }

        return self::$catalog = $catalog;
    }

    /** May the user (the signed-in one by default) do it? */
    public static function allows(string $permission, ?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        if ($user->isSuperadmin()) {
            return true;
        }

        return static::granted($user)[$permission] ?? false;
    }

    /** May the signed-in user open the screen (a resource or page class)? A class without a permission is open. */
    public static function screen(string $class): bool
    {
        $needed = self::SCREENS[$class] ?? null;

        if ($needed === null) {
            return auth()->check();
        }

        foreach ((array) $needed as $permission) {
            if (static::allows($permission)) {
                return true;
            }
        }

        return false;
    }

    /** The module a screen belongs to (orders, customers …), or null for a screen that is not of a module. */
    public static function moduleOf(string $class): ?string
    {
        $needed = self::SCREENS[$class] ?? null;

        if ($needed === null) {
            return null;
        }

        $module = explode('.', ((array) $needed)[0])[0];

        return isset(self::MODULES[$module]) ? $module : null;
    }

    /**
     * May the signed-in user create / edit / delete on the screen's module? A module without that ability (orders have
     * no Delete tick) falls back to Edit; a screen that is not of a module has no such split (true).
     */
    public static function can(string $class, string $ability): bool
    {
        $module = static::moduleOf($class);

        if ($module === null) {
            return true;
        }

        $abilities = self::MODULES[$module]['abilities'];
        if (! in_array($ability, $abilities, true)) {
            $ability = in_array('edit', $abilities, true) ? 'edit' : 'view';
        }

        return static::allows($module.'.'.$ability);
    }

    /**
     * Every permission for the user: from their roles, then their own exceptions.
     *
     * @return array<string, bool>
     */
    public static function granted(User $user): array
    {
        if (isset(self::$cache[$user->id])) {
            return self::$cache[$user->id];
        }

        try {
            $fromRoles = $user->getPermissionsViaRoles()->pluck('name')->flip();
            $overrides = Schema::hasTable('user_permission_overrides')
                ? DB::table('user_permission_overrides')->where('user_id', $user->id)->pluck('allowed', 'permission')
                : collect();
        } catch (Throwable) {
            return [];
        }

        $granted = [];
        foreach (array_keys(static::catalog()) as $permission) {
            $granted[$permission] = $overrides->has($permission) ? (bool) $overrides[$permission] : $fromRoles->has($permission);
        }

        return self::$cache[$user->id] = $granted;
    }

    /** What the user's roles give, without their own exceptions. @return array<string, bool> */
    public static function fromRoles(User $user): array
    {
        $held = $user->getPermissionsViaRoles()->pluck('name')->flip();

        return collect(array_keys(static::catalog()))->mapWithKeys(fn (string $permission) => [$permission => $held->has($permission)])->all();
    }

    /** The user's own exceptions: permission => 'allow' | 'deny'. @return array<string, string> */
    public static function overridesFor(User $user): array
    {
        return DB::table('user_permission_overrides')->where('user_id', $user->id)->pluck('allowed', 'permission')
            ->map(fn ($allowed) => $allowed ? 'allow' : 'deny')
            ->all();
    }

    /**
     * Replaces the user's exceptions: permission => 'allow' | 'deny'; anything else (or one left out) follows the role.
     *
     * @param  array<string, ?string>  $overrides
     */
    public static function setOverrides(User $user, array $overrides): void
    {
        $catalog = static::catalog();
        $rows = [];
        foreach ($overrides as $permission => $choice) {
            if (isset($catalog[$permission]) && in_array($choice, ['allow', 'deny'], true)) {
                $rows[] = ['user_id' => $user->id, 'permission' => $permission, 'allowed' => $choice === 'allow', 'created_at' => now(), 'updated_at' => now()];
            }
        }

        DB::transaction(function () use ($user, $rows): void {
            DB::table('user_permission_overrides')->where('user_id', $user->id)->delete();
            if ($rows !== []) {
                DB::table('user_permission_overrides')->insert($rows);
            }
        });

        static::flush();
    }

    /** Forget the answers kept for this request (after the roles' permissions or a user's exceptions change). */
    /**
     * A role made from an Organisation Chart position acts as the built-in role it started from (user, 19 Dec 2026:
     * the staff are moved to the chart's roles): `roles.base_role`. The rules written for a built-in role by name
     * (who is a salesperson, who gets an alert) then apply to its holders too. A word in the role's name => that
     * built-in role; the first that matches, else the counter.
     */
    /**
     * The client's role list beside Super Admin and Branch Manager (client, 30 Dec 2026: these only), in their order:
     * role => the built-in role it acts as (`roles.base_role`). Migration 2026_12_30_100000_client_role_list.
     */
    public const CLIENT_ROLES = [
        'accounts_team' => 'finance',
        'accounts_clerk' => 'finance',
        'sales_team' => 'salesperson',
        'logistics_coordinator' => 'dispatcher',
        'logistics_admin' => 'counter',
        'logistics_clerk' => 'counter',
        'warehouse' => 'storekeeper',
    ];

    public const NEAREST = [
        '/manager|director|advisor|head/' => 'branch_manager',
        '/account|financ|credit/' => 'finance',
        '/store|warehouse/' => 'storekeeper',
        '/sales/' => 'salesperson',
        '/logistic|dispatch|transport/' => 'dispatcher',
    ];

    public static function nearestBuiltIn(string $roleName): string
    {
        foreach (self::NEAREST as $word => $role) {
            if (preg_match($word, $roleName)) {
                return $role;
            }
        }

        return 'counter';
    }

    /** The name a position's title has as a role: "Finance, Admin & HR Manager" => finance_admin_hr_manager. */
    public static function roleNameOfTitle(string $title): string
    {
        return mb_substr(\Illuminate\Support\Str::snake(\Illuminate\Support\Str::lower(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $title)))), 0, 60);
    }

    private static bool $hasBaseRole = false;

    /** `roles.base_role` is there (an older migration may ask before it is). */
    public static function hasBaseRole(): bool
    {
        return self::$hasBaseRole = self::$hasBaseRole || \Illuminate\Support\Facades\Schema::hasColumn('roles', 'base_role');
    }

    /**
     * The role names with the roles that act as them, for a query on the roles' names.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function actingAs(array $names): array
    {
        if (! self::hasBaseRole()) {
            return $names;
        }

        return array_values(array_unique([...$names, ...Role::query()->where('guard_name', 'web')->whereIn('base_role', $names)->pluck('name')->all()]));
    }

    /**
     * The built-in staff roles that are no longer shown (user, 19 Dec 2026: "I won't see those old roles anymore"):
     * once the chart's roles are in use, a built-in role nobody holds. It stays in the database - the rules are
     * written for it by name. The super admin and the branch admin are the system's own and always stay.
     *
     * @return list<string>
     */
    public static function retiredRoles(): array
    {
        // in use: the client's role list is there (30 Dec 2026), or somebody holds a chart role (before that the
        // built-in roles are the only ones to give)
        $listed = self::hasBaseRole() && Role::query()->where('guard_name', 'web')->whereIn('name', array_keys(self::CLIENT_ROLES))->whereNotNull('base_role')->exists();

        if (! self::hasBaseRole() || (! $listed && ! Role::query()->where('guard_name', 'web')->whereNotNull('base_role')->has('users')->exists())) {
            return [];
        }

        $held = \Illuminate\Support\Facades\DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereIn('roles.name', self::STAFF)->distinct()->pluck('roles.name')->all();

        // the client's list has no Branch Admin: it goes too once nobody holds it; Branch Manager is on the list
        return array_values(array_diff(self::STAFF, $listed ? ['super_admin', 'branch_manager'] : ['super_admin', 'branch_admin'], $held));
    }

    public static function flush(): void
    {
        self::$cache = [];
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Creates the permissions that are missing, and gives a role that has no permission at all what it could do before
     * (`roles`). Run by the migration (existing roles) and by the seeder (a new install, where the roles are created
     * after the migrations). A role an admin has already set up is never touched.
     */
    public static function syncDefaults(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        // the list kept in memory may be older than the table
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $catalog = static::catalog();
        foreach (array_keys($catalog) as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Role::query()->where('guard_name', 'web')->whereIn('name', self::STAFF)->get() as $role) {
            if ($role->permissions()->exists()) {
                continue;
            }

            $role->syncPermissions(collect($catalog)->filter(fn (array $entry) => in_array($role->name, $entry['roles'], true))->keys()->all());
        }

        static::flush();
    }

    /** The catalog by group, for the pages. @return array<string, array<string, array{label: string, note: ?string, kinds: list<string>}>> */
    public static function grouped(): array
    {
        $groups = [];
        foreach (static::catalog() as $name => $entry) {
            $groups[$entry['group']][$name] = ['label' => $entry['label'], 'note' => $entry['note'], 'kinds' => $entry['kinds']];
        }

        return $groups;
    }
}
