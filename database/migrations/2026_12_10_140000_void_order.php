<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Void an order (user, 10 Dec 2026): who voided it, when and why on the order; a voided mark on the drivers'
 * commission lines (they stay on the sheet, shown grey); and the tick "Void an order" on Roles & Permission, given to
 * Branch Admin (a Super Admin may do everything).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason', 500)->nullable();
        });

        Schema::table('commission_line_items', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable();
        });

        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate('orders.void', 'web');

        foreach (Role::query()->where('guard_name', 'web')->whereIn('name', ['branch_admin'])->get() as $role) {
            if (! $role->hasPermissionTo($permission)) {
                $role->givePermissionTo($permission);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('quotations', fn (Blueprint $table) => $table->dropColumn(['voided_at', 'voided_by', 'void_reason']));
        Schema::table('commission_line_items', fn (Blueprint $table) => $table->dropColumn('voided_at'));
    }
};
