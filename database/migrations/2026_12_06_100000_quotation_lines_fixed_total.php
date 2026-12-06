<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A line total keyed in by the staff is kept as keyed (client, 6 Dec 2026): 9 cartons for RM 100 stayed RM 99.99,
 * because the total was always the unit price (2 decimals: 11.11) x the quantity. fixed_total holds the keyed total of
 * such a line; empty = the total is the unit price x the quantity, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quotation_lines', 'fixed_total')) {
            Schema::table('quotation_lines', fn (Blueprint $table) => $table->decimal('fixed_total', 15, 2)->nullable()->after('line_total'));
        }
    }

    public function down(): void
    {
        Schema::table('quotation_lines', fn (Blueprint $table) => $table->dropColumn('fixed_total'));
    }
};
