<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Goods returned to the customer (client, 6 Dec 2026):
 *  - goods_return_slips: a numbered slip made from the CSN page (items returned, reason, date, who collects) for the
 *    customer to sign; the invoice is unchanged;
 *  - credit_notes: issued from a slip against the CSN's invoice when the amount changes - the invoice balance and the
 *    statement go down, a credit note e-invoice goes to LHDN when the invoice had one, money paid back is a refund note.
 * "Issue a Credit Note" is a new tick on Roles & Permission, given to Branch Admin, Branch Manager and Finance.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('goods_return_slips')) {
            Schema::create('goods_return_slips', function (Blueprint $table) {
                $table->id();
                $table->string('number');
                $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('source_branch_id')->constrained('branches');
                $table->foreignId('consignment_note_id')->constrained()->cascadeOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
                $table->date('return_date');
                $table->string('reason');
                $table->string('collected_by')->nullable();
                $table->text('remarks')->nullable();
                $table->json('items'); // [{line_id, item_name, uom, quantity, of, amount}]
                $table->boolean('is_full')->default(false);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['company_id', 'number']);
            });
        }

        if (! Schema::hasTable('credit_notes')) {
            Schema::create('credit_notes', function (Blueprint $table) {
                $table->id();
                $table->string('number');
                $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('source_branch_id')->constrained('branches');
                $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
                $table->foreignId('consignment_note_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('goods_return_slip_id')->nullable()->constrained()->nullOnDelete();
                $table->date('credit_date');
                $table->string('reason')->nullable();
                $table->decimal('subtotal', 15, 2);
                $table->decimal('tax_amount', 15, 2)->default(0);
                $table->decimal('total_amount', 15, 2);
                $table->decimal('refund_amount', 15, 2)->default(0);
                $table->foreignId('refund_note_id')->nullable()->constrained()->nullOnDelete();
                $table->string('einvoice_status', 20)->default('not_required'); // not_required|valid|failed
                $table->string('einvoice_uuid')->nullable();
                $table->timestamp('einvoice_submitted_at')->nullable();
                $table->json('einvoice_response')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['company_id', 'number']);
            });
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate('billing.credit_note', 'web');

        foreach (Role::query()->where('guard_name', 'web')->whereIn('name', ['branch_admin', 'branch_manager', 'finance'])->get() as $role) {
            if (! $role->hasPermissionTo($permission)) {
                $role->givePermissionTo($permission);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_notes');
        Schema::dropIfExists('goods_return_slips');
    }
};
