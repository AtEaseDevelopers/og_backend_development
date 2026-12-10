<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment Vouchers page and Employee Loans (client's Payment & Receipts module, via user 10 Dec 2026): a voucher of a
 * COD shortage keeps the payment it came from; an employee loan is a plain record (who, how much, paid back).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_vouchers', function (Blueprint $table): void {
            if (! Schema::hasColumn('payment_vouchers', 'payment_id')) {
                $table->unsignedBigInteger('payment_id')->nullable()->index();
            }

            if (! Schema::hasColumn('payment_vouchers', 'expected_amount')) {
                $table->decimal('expected_amount', 15, 2)->nullable();
                $table->decimal('received_amount', 15, 2)->nullable();
            }
        });

        // a voucher made before this page had no company: its branch's
        if (Schema::hasColumn('payment_vouchers', 'company_id') && Schema::hasTable('companies')) {
            foreach (DB::table('payment_vouchers')->whereNull('company_id')->get(['id', 'source_branch_id']) as $voucher) {
                $company = DB::table('companies')->where('branch_id', $voucher->source_branch_id)->orderBy('id')->value('id');

                if ($company) {
                    DB::table('payment_vouchers')->where('id', $voucher->id)->update(['company_id' => $company]);
                }
            }
        }

        if (! Schema::hasTable('employee_loans')) {
            Schema::create('employee_loans', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('source_branch_id')->nullable();
                $table->date('loan_date');
                $table->unsignedBigInteger('driver_id')->nullable()->index();
                $table->string('employee_name');
                $table->decimal('amount', 15, 2);
                $table->decimal('repaid_amount', 15, 2)->default(0);
                $table->string('reason')->nullable();
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('payment_voucher_id')->nullable()->index();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_loans');

        Schema::table('payment_vouchers', function (Blueprint $table): void {
            foreach (['payment_id', 'expected_amount', 'received_amount'] as $column) {
                if (Schema::hasColumn('payment_vouchers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
