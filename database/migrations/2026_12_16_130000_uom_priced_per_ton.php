<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Products priced by weight from 1 ton up are priced per ton (client, 16 Dec 2026: their quotation reads "1 Ton & Above
 * RM 130 / ton", and users keyed 130 into a box that meant RM per kg). The weight bands that start at 1,000 kg or more
 * become "rate is per ton": a rate kept per kg (0.13) becomes its per ton figure (130.00) - the same money; a rate of
 * RM 5 or more was already keyed in per ton and stays as it is. The lighter per kg bands (from 301 kg …) do not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uoms', fn (Blueprint $table) => $table->boolean('priced_per_ton')->default(false));

        $ids = DB::table('uoms')->where('priced_per_kg', true)->where('min_weight', '>=', 1000)->pluck('id');

        DB::table('uoms')->whereIn('id', $ids)->update(['priced_per_ton' => true]);
        $changed = DB::table('uom_rate_tiers')->whereIn('uom_id', $ids)->where('price', '<', 5)->update(['price' => DB::raw('price * 1000')]);

        echo '  '.count($ids)." product(s) from 1 ton up now priced per ton; {$changed} rate(s) changed from per kg to per ton.\n";
    }

    public function down(): void
    {
        $ids = DB::table('uoms')->where('priced_per_ton', true)->pluck('id');
        DB::table('uom_rate_tiers')->whereIn('uom_id', $ids)->update(['price' => DB::raw('price / 1000')]);
        Schema::table('uoms', fn (Blueprint $table) => $table->dropColumn('priced_per_ton'));
    }
};
