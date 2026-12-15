<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra money of a voided order used on a new order is not a payment of its own (user, 15 Dec 2026): its record keeps
 * the payment the money came from. The records made before are put right (one Cash Bill, no payment number of their
 * own): App\Domains\Billing\Actions\RelinkExtraMoneyPayments.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_submissions', 'source_payment_id')) {
            Schema::table('payment_submissions', function (Blueprint $table) {
                $table->unsignedBigInteger('source_payment_id')->nullable()->index();
            });
        }

        app(\App\Domains\Billing\Actions\RelinkExtraMoneyPayments::class)->execute();
    }

    public function down(): void
    {
        Schema::table('payment_submissions', function (Blueprint $table) {
            $table->dropColumn('source_payment_id');
        });
    }
};
