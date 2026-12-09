<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A payment made against an invoice is a line of Payment Records too (user, 10 Dec 2026): a payment record can be
 * of an invoice (`invoice_id`) in place of an order, so `quotation_id` may be empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_submissions', function (Blueprint $table) {
            $table->unsignedBigInteger('quotation_id')->nullable()->change();

            if (! Schema::hasColumn('payment_submissions', 'invoice_id')) {
                $table->unsignedBigInteger('invoice_id')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_submissions', 'invoice_id')) {
            Schema::table('payment_submissions', function (Blueprint $table) {
                $table->dropIndex(['invoice_id']);
                $table->dropColumn('invoice_id');
            });
        }
    }
};
