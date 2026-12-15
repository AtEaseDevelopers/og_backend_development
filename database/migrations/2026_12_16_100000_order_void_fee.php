<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cancellation fee of a voided order (client, 16 Dec 2026): it stays charged on the order's own bill (the bill is
 * brought down to it, or a Credit Note is made for the rest), so it is kept on the order, not on an Other Invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quotations', 'void_fee')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->decimal('void_fee', 15, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropColumn('void_fee');
        });
    }
};
