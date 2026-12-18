<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A credit term order's cancellation charge waits for the month-end invoice (client's list "Goods Return, Cancellation
// and Refund" no. 17, via user 19 Dec 2026): the amount not billed yet; emptied when Month-end Term Billing bills it.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quotations', 'void_fee_pending')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->decimal('void_fee_pending', 12, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('quotations', 'void_fee_pending')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->dropColumn('void_fee_pending');
            });
        }
    }
};
