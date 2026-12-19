<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COD hand-in (client, via user 19 Dec 2026): the CSNs a lorry brings back are scanned, the money handed in is keyed
 * in a lorry; one record a lorry, with the Payment Voucher of a shortage. A Payment Voucher can also be made by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cod_hand_ins')) {
            Schema::create('cod_hand_ins', function (Blueprint $table): void {
                $table->id();
                // the lorries scanned in one go share a session: one PDF
                $table->string('session_code', 40)->index();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('source_branch_id')->nullable();
                $table->unsignedBigInteger('lorry_id')->nullable()->index();
                $table->string('lorry_no')->nullable();
                $table->string('lorry_company')->nullable();
                $table->unsignedBigInteger('driver_id')->nullable()->index();
                $table->unsignedInteger('csn_count')->default(0);
                $table->decimal('expected_amount', 15, 2)->default(0);
                $table->decimal('received_amount', 15, 2)->default(0);
                $table->decimal('shortage_amount', 15, 2)->default(0);
                $table->unsignedBigInteger('payment_voucher_id')->nullable();
                $table->unsignedBigInteger('received_by')->nullable();
                $table->text('remarks')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('payments', 'cod_hand_in_id')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->unsignedBigInteger('cod_hand_in_id')->nullable()->index();
            });
        }

        Schema::table('payment_vouchers', function (Blueprint $table): void {
            if (! Schema::hasColumn('payment_vouchers', 'cod_hand_in_id')) {
                $table->unsignedBigInteger('cod_hand_in_id')->nullable()->index();
            }

            // a voucher made by hand: who it is paid to (when not a driver on the list) and who made it
            if (! Schema::hasColumn('payment_vouchers', 'pay_to')) {
                $table->string('pay_to')->nullable();
                $table->date('voucher_date')->nullable();
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cod_hand_ins');

        if (Schema::hasColumn('payments', 'cod_hand_in_id')) {
            Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('cod_hand_in_id'));
        }

        foreach (['cod_hand_in_id', 'pay_to', 'voucher_date', 'remarks', 'created_by'] as $column) {
            if (Schema::hasColumn('payment_vouchers', $column)) {
                Schema::table('payment_vouchers', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
