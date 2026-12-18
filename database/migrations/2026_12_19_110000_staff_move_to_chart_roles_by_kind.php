<?php

use App\Domains\MasterData\Models\OrgChart;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * The staff the move by name left on a built-in role (user, 19 Dec 2026: "go with your recommendations and move the
 * rest by kind of role"). On the server 4 of 20 were named on a chart and none could be moved by the first rule.
 *
 * 1. Named on a chart of their company:
 *    - on several positions: the one that acts as the role they hold, when there is exactly one;
 *    - a salesperson on a position that is not a sales one (the chart has none): the position's role, and they stay a
 *      salesperson next to it ("Also a salesperson" on Users);
 *    - a position named as a built-in role (Branch Manager) is that role: nothing to move.
 * 2. Not named on a chart: the chart role of the same kind (KIND). A branch manager and a salesperson stay - the
 *    chart has several manager positions and no sales one.
 *
 * Every role stays editable: its ticks on Roles & Permission, a user's role on Master Data > Users.
 */
return new class extends Migration
{
    private const KIND = [
        'dispatcher' => 'logistics_executive',
        'finance' => 'accounts_executive',
        'storekeeper' => 'store_supervisor',
        'counter' => 'admin_executive',
    ];

    private const MOVED = ['branch_manager', 'counter', 'finance', 'dispatcher', 'salesperson', 'storekeeper'];

    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'base_role')) {
            return;
        }

        // name on a chart => [company id => [role name of the position => true]]
        $positions = [];
        $note = function (int $companyId, array $place) use (&$positions): void {
            $name = $this->plain((string) ($place['name'] ?? ''));

            if ($name !== '' && trim((string) ($place['title'] ?? '')) !== '') {
                $positions[$name][$companyId][Permissions::roleNameOfTitle((string) $place['title'])] = true;
            }
        };

        foreach (OrgChart::query()->get() as $chart) {
            foreach (OrgChart::clean($chart->data ?? [])['nodes'] as $node) {
                foreach ($node['boxes'] ?? [] as $box) {
                    $note((int) $chart->company_id, $box);
                }
                foreach ($node['groups'] ?? [] as $group) {
                    foreach ($group['members'] ?? [] as $member) {
                        $note((int) $chart->company_id, $member);
                    }
                }
            }
        }

        $chartRoles = Role::query()->where('guard_name', 'web')->whereNotNull('base_role')->get()->keyBy('name');
        $byName = $byKind = $kept = 0;

        $users = User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', self::MOVED))->with(['roles', 'companies:id'])->get();

        foreach ($users as $user) {
            if ($user->roles->contains('name', 'super_admin') || $user->roles->contains('name', 'branch_admin')) {
                continue;
            }

            $current = $user->roles->pluck('name')->intersect(self::MOVED)->values();
            $found = $positions[$this->plain((string) $user->name)] ?? [];
            $own = array_intersect_key($found, array_flip($user->companies->pluck('id')->all()));
            $names = array_keys(array_merge([], ...array_values($own ?: $found)));

            if ($names === []) {
                // 2. not on a chart: the chart role of the same kind
                $role = $current->count() === 1 ? ($chartRoles[self::KIND[$current[0]] ?? ''] ?? null) : null;

                if ($role) {
                    $this->move($user, $role, false);
                    $byKind++;
                } else {
                    $kept++;
                }

                continue;
            }

            // 1. on a chart
            if ($current->intersect($names)->isNotEmpty()) {
                continue; // the position is the built-in role they hold
            }

            $roles = collect($names)->map(fn (string $name) => $chartRoles[$name] ?? null)->filter()->values();
            $same = $roles->filter(fn (Role $role) => $current->contains($role->base_role))->values();
            $role = $same->count() === 1 ? $same[0] : ($roles->count() === 1 ? $roles[0] : null);

            if ($role && $current->contains($role->base_role)) {
                $this->move($user, $role, false);
                $byName++;
            } elseif ($role && $current->all() === ['salesperson']) {
                $this->move($user, $role, true);
                $byName++;
            } else {
                $kept++;
            }
        }

        Permissions::flush();

        echo "  {$byName} staff moved to the role of their Organisation Chart position, {$byKind} to the chart role of the same kind.\n";
        echo "  {$kept} staff keep their role: set theirs on Master Data > Users.\n";
    }

    public function down(): void
    {
        // the staff keep the roles they were moved to
    }

    private function move(User $user, Role $role, bool $staysSalesperson): void
    {
        $user->roles()->detach($user->roles->whereIn('name', array_diff(self::MOVED, $staysSalesperson ? ['salesperson'] : []))->pluck('id')->all());
        $user->roles()->syncWithoutDetaching([$role->id]);
    }

    /** A name as compared: letters and digits only, lower case. */
    private function plain(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
    }
};
