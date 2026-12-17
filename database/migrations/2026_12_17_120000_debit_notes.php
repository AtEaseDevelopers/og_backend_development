<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Debit Note (client, 17 Dec 2026): a Cash order's total goes up after its Cash Bill is older than 3 days - the bill
 * stays, a Debit Note is issued for the difference. It is a bill of its own that refers to the Cash Bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'debit_of_invoice_id')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->unsignedBigInteger('debit_of_invoice_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoices', 'debit_of_invoice_id')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('debit_of_invoice_id');
            });
        }
    }
};
