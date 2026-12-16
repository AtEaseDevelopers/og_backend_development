<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Question 6 (client, 16 Dec 2026): a cable drum is priced by the weight of each drum, and its minimum depends on the
 * drum's diameter - a table by diameter. The table is already there: each Cable Drum size (L ≤ 75 cm, 76–88 cm …) has
 * its Drop-off minimum on its price rows, but it was the least of the whole record. "Minimum is per piece" makes it the
 * least each drum costs; turned on here for the Cable Drum products.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uoms', fn (Blueprint $table) => $table->boolean('min_charge_per_piece')->default(false));

        $changed = DB::table('uoms')->where('base_item', 'Cable Drum')->update(['min_charge_per_piece' => true]);

        echo "  {$changed} Cable Drum product(s): the minimum is now per drum.\n";
    }

    public function down(): void
    {
        Schema::table('uoms', fn (Blueprint $table) => $table->dropColumn('min_charge_per_piece'));
    }
};
