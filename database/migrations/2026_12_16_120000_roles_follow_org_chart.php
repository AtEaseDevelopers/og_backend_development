<?php

use App\Domains\MasterData\Models\OrgChart;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * The roles follow the positions on the Organisation Chart (user, 15 Dec 2026: "the organisation chart roles is the
 * correct one"). Every position title on the companies' saved charts (the default format when none is saved) gets a
 * role of that name, starting with the permissions of the nearest role that is already there; the client edits them on
 * Roles & Permission. The role list of 14 Dec 2026 (Accounts Team … Warehouse) goes, except a role somebody holds.
 * The built-in roles stay: the system's own rules are written for them by name.
 */
return new class extends Migration
{
    private const OLD = ['accounts_team', 'accounts_clerk', 'sales_team', 'logistics_coordinator', 'logistics_admin', 'logistics_clerk', 'warehouse'];

    /** a word in the position's title => the role its first permissions are copied from; the first that matches */
    private const NEAREST = [
        '/manager|director|advisor|head/' => 'branch_manager',
        '/account|financ|credit/' => 'finance',
        '/store|warehouse/' => 'storekeeper',
        '/sales/' => 'salesperson',
        '/logistic|dispatch|transport/' => 'dispatcher',
    ];

    public function up(): void
    {
        $charts = OrgChart::query()->get()->map(fn (OrgChart $chart) => OrgChart::clean($chart->data ?? []))->all() ?: [OrgChart::defaultFormat()];
        $titles = [];

        foreach ($charts as $chart) {
            foreach ($chart['nodes'] as $node) {
                foreach ($node['boxes'] ?? [] as $box) {
                    $titles[] = $box['title'];
                }
                foreach ($node['groups'] ?? [] as $group) {
                    array_push($titles, ...array_column($group['members'], 'title'));
                }
            }
        }

        foreach ($titles as $title) {
            // named as New role on Roles & Permission names it: "Finance, Admin & HR Manager" => finance_admin_hr_manager
            $name = mb_substr(Str::snake(Str::lower(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $title)))), 0, 60);

            if ($name === '' || Role::query()->where('guard_name', 'web')->where('name', $name)->exists()) {
                continue;
            }

            $from = 'counter';
            foreach (self::NEAREST as $word => $role) {
                if (preg_match($word, $name)) {
                    $from = $role;
                    break;
                }
            }

            $role = Role::create(['name' => $name, 'guard_name' => 'web']);
            $source = Role::query()->where('guard_name', 'web')->where('name', $from)->first();

            if ($source) {
                $role->syncPermissions($source->permissions);
            }
        }

        // a role somebody holds stays
        Role::query()->where('guard_name', 'web')->whereIn('name', self::OLD)->doesntHave('users')->get()->each->delete();
        Permissions::flush();
    }

    public function down(): void
    {
        // the roles made here are the client's to keep or remove on Roles & Permission
    }
};
