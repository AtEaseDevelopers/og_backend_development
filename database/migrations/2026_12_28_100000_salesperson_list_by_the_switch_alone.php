<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The Salesperson field of an order offers every staff user whose switch "Show in salesperson list" is on, whatever the
// role (user, 28 Dec 2026). Until now the field also asked for the salesperson or storekeeper role, and the switch is
// on for everybody since it was made: so it is turned off here for the users that were not offered, and the lists
// stay as they are until an admin switches somebody on.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'in_salesperson_list')) {
            return;
        }

        // read from the tables: on a new database the roles are not made yet
        $roles = DB::table('roles')->whereIn('name', User::ORDER_HANDLER_ROLES)
            ->when(Schema::hasColumn('roles', 'base_role'), fn ($q) => $q->orWhereIn('base_role', User::ORDER_HANDLER_ROLES))
            ->pluck('id');
        $offered = DB::table('model_has_roles')->where('model_type', (new User)->getMorphClass())->whereIn('role_id', $roles)->pluck('model_id');

        DB::table('users')->whereNotIn('id', $offered)->where('in_salesperson_list', true)->update(['in_salesperson_list' => false]);
    }

    public function down(): void
    {
        // the switches are left as they are
    }
};
