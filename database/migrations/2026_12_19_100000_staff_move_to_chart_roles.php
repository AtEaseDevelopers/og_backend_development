<?php

use App\Domains\MasterData\Models\OrgChart;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * The staff are moved to the roles of the Organisation Chart (user, 19 Dec 2026: "match by name and move them to the
 * chart roles"; the roles were made on 16 Dec, nobody held them).
 *
 * 1. `roles.base_role`: a chart role acts as the built-in role it started from, so the rules written for a built-in
 *    role by name (who is a salesperson, who gets an alert) apply to its holders too.
 * 2. A user who holds a built-in role (not the super admin or the branch admin: those are the system's own) and whose
 *    name is on a chart of their company gets the role of that position - only when that role acts as the role they
 *    hold, so nobody's access changes. Anyone else keeps their role and is counted below, to be set on Users.
 */
return new class extends Migration
{
    private const MOVED = ['branch_manager', 'counter', 'finance', 'dispatcher', 'salesperson', 'storekeeper'];

    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'base_role')) {
            Schema::table('roles', fn (Blueprint $table) => $table->string('base_role', 60)->nullable()->after('guard_name'));
        }

        // name on a chart => [company id => [position titles]]
        $charts = OrgChart::query()->get();
        $positions = [];
        $titles = [];
        $note = function (?int $companyId, array $place) use (&$positions, &$titles): void {
            if (($title = trim((string) ($place['title'] ?? ''))) === '') {
                return;
            }

            $titles[Permissions::roleNameOfTitle($title)] = true;

            if (($name = $this->plain((string) ($place['name'] ?? ''))) !== '') {
                $positions[$name][(int) $companyId][Permissions::roleNameOfTitle($title)] = true;
            }
        };

        foreach ($charts->isEmpty() ? [[null, OrgChart::defaultFormat()]] : $charts->map(fn (OrgChart $chart) => [$chart->company_id, OrgChart::clean($chart->data ?? [])])->all() as [$companyId, $chart]) {
            foreach ($chart['nodes'] as $node) {
                foreach ($node['boxes'] ?? [] as $box) {
                    $note($companyId, $box);
                }
                foreach ($node['groups'] ?? [] as $group) {
                    foreach ($group['members'] ?? [] as $member) {
                        $note($companyId, $member);
                    }
                }
            }
        }

        // 1. the chart's roles act as their nearest built-in role
        unset($titles['']);
        $chartRoles = Role::query()->where('guard_name', 'web')->whereIn('name', array_keys($titles))
            ->whereNotIn('name', [...Permissions::STAFF, 'customer', 'driver'])->get()->keyBy('name');

        foreach ($chartRoles as $role) {
            if (blank($role->base_role)) {
                $role->forceFill(['base_role' => Permissions::nearestBuiltIn($role->name)])->save();
            }
        }

        // 2. the staff whose name is on their company's chart
        $moved = 0;
        $kept = ['not on a chart' => 0, 'on several positions' => 0, 'the position is another kind of role' => 0];

        $users = User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', self::MOVED))->with(['roles', 'companies:id'])->get();

        foreach ($users as $user) {
            if ($user->roles->contains('name', 'super_admin') || $user->roles->contains('name', 'branch_admin')) {
                continue;
            }

            $current = $user->roles->pluck('name')->intersect(self::MOVED)->values();
            $found = $positions[$this->plain((string) $user->name)] ?? [];
            $own = array_intersect_key($found, array_flip($user->companies->pluck('id')->all()));
            $names = array_keys(array_merge(...array_values($own ?: $found), ...[[]]));

            if ($names === []) {
                $kept['not on a chart']++;

                continue;
            }

            if (count($names) > 1) {
                $kept['on several positions']++;

                continue;
            }

            $role = $chartRoles[$names[0]] ?? null;

            if (! $role || ! $current->contains($role->base_role)) {
                $kept['the position is another kind of role']++;

                continue;
            }

            $user->roles()->detach($user->roles->whereIn('name', self::MOVED)->pluck('id')->all());
            $user->roles()->syncWithoutDetaching([$role->id]);
            $moved++;
        }

        Permissions::flush();

        echo "  {$moved} staff moved to the role of their Organisation Chart position.\n";
        foreach (array_filter($kept) as $why => $count) {
            echo "  {$count} staff keep their role ({$why}): set theirs on Master Data > Users.\n";
        }
    }

    public function down(): void
    {
        // the staff keep the roles they were moved to
    }

    /** A name as compared: letters and digits only, lower case. */
    private function plain(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
    }
};
