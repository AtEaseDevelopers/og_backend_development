<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rounding of a Cash / COD amount (client, 9 Dec 2026: 1 to 7 sen down, 8 and 9 sen up; a Term invoice is not
 * rounded): kept on the order record and on its CSN, so the total is the amount to pay and the charges before tax
 * stay total - tax - rounding. Existing rows keep 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['quotations', 'consignment_notes'] as $table) {
            if (! Schema::hasColumn($table, 'rounding_amount')) {
                Schema::table($table, fn (Blueprint $t) => $t->decimal('rounding_amount', 15, 2)->default(0)->after('tax_amount'));
            }
        }
    }

    public function down(): void
    {
        foreach (['quotations', 'consignment_notes'] as $table) {
            if (Schema::hasColumn($table, 'rounding_amount')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('rounding_amount'));
            }
        }
    }
};
