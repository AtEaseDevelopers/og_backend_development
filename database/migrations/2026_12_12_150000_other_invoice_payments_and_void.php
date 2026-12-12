<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Other Invoices (user, 12 Dec 2026): a payment is recorded for one as for an order, and one is voided (not deleted)
 * with the choice of a Credit Note and a Refund Note. A Credit Note may now be against an Other Invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('other_invoice_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('other_invoice_id')->index();
            $table->date('payment_date');
            $table->decimal('amount', 15, 2);
            $table->string('method', 30);
            $table->string('reference')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('other_invoices', function (Blueprint $table): void {
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason', 500)->nullable();
        });

        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->unsignedBigInteger('invoice_id')->nullable()->change();
            $table->unsignedBigInteger('other_invoice_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->dropColumn('other_invoice_id');
        });

        Schema::table('other_invoices', function (Blueprint $table): void {
            $table->dropColumn(['voided_at', 'voided_by', 'void_reason']);
        });

        Schema::dropIfExists('other_invoice_payments');
    }
};
