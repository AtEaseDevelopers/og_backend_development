<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A CSN line keeps the charge type of its order line (client, 21 Dec 2026): the bill prints an extra charge
 * (forklift, manpower) apart from the transportation charges.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('csn_lines', fn (Blueprint $table) => $table->string('charge_type', 30)->nullable()->after('item_name'));
    }

    public function down(): void
    {
        Schema::table('csn_lines', fn (Blueprint $table) => $table->dropColumn('charge_type'));
    }
};
