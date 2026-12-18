<?php

use App\Domains\MasterData\Models\OrgChart;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The staff accounts that are not on an Organisation Chart are removed (user, 19 Dec 2026: "clean and remove those
 * unrelated user, user will add if there is needed a new account").
 *
 * Removed: a user with a staff role whose name is in no box of a chart and who has no chart position picked.
 * Never: the super admin, a branch admin (the system's own roles, not chart positions), a portal customer, a driver.
 * An account with history (an order, a payment, a CSN ... points at it) is set Inactive instead of deleted, so the
 * old records keep its name; it can no longer sign in. Nothing is done while no chart has a name on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('org_charts') || ! Schema::hasColumn('users', 'org_chart_position')) {
            return;
        }

        $onChart = [];
        foreach (OrgChart::query()->get() as $chart) {
            foreach (OrgChart::clean($chart->data ?? [])['nodes'] as $node) {
                $places = [...($node['boxes'] ?? []), ...collect($node['groups'] ?? [])->flatMap(fn (array $group) => $group['members'] ?? [])->all()];

                foreach ($places as $place) {
                    if (($name = $this->plain((string) ($place['name'] ?? ''))) !== '') {
                        $onChart[$name] = true;
                    }
                }
            }
        }

        if ($onChart === []) {
            return;
        }

        // the columns of other tables that point at a user; a pivot of the user's own (deleted with it) is not history
        $history = [];
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $key) {
                if ($key['foreign_table'] === 'users' && strtolower((string) $key['on_delete']) !== 'cascade' && count($key['columns']) === 1) {
                    $history[] = [$table['name'], $key['columns'][0]];
                }
            }
        }

        $deleted = $inactive = 0;
        $users = User::query()
            ->whereNull('customer_id')->whereNull('driver_id')
            ->whereHas('roles')
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'branch_admin', 'customer', 'driver']))
            ->get();

        foreach ($users as $user) {
            if (filled($user->org_chart_position) || isset($onChart[$this->plain((string) $user->name)])) {
                continue;
            }

            $used = collect($history)->contains(fn (array $at) => DB::table($at[0])->where($at[1], $user->id)->exists());

            if (! $used) {
                try {
                    DB::transaction(function () use ($user): void {
                        $user->roles()->detach();
                        $user->tokens()->delete();
                        $user->delete();
                    });
                    $deleted++;

                    continue;
                } catch (\Throwable) {
                    // something else still points at it: kept, inactive
                }
            }

            if ($user->is_active) {
                $user->forceFill(['is_active' => false])->save();
            }
            $inactive++;
        }

        Permissions::flush();

        echo "  {$deleted} staff account(s) not on an Organisation Chart deleted; {$inactive} with history set Inactive.\n";
    }

    public function down(): void
    {
        // the accounts are not brought back
    }

    /** A name as compared: letters and digits only, lower case. */
    private function plain(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
    }
};
