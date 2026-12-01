<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A special price made from a quotation is kept per pickup location (client, 1 Dec 2026): the pickup it applies from
 * and that pickup's extra charges. Empty on every other row: those apply from any pickup, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uom_rate_tiers', function (Blueprint $table) {
            $table->unsignedBigInteger('pickup_location_id')->nullable()->after('pickup_location')->index();
            $table->decimal('pickup_extra_charge', 12, 2)->nullable()->after('pickup_min_charge');
        });
    }

    public function down(): void
    {
        Schema::table('uom_rate_tiers', function (Blueprint $table) {
            $table->dropColumn(['pickup_location_id', 'pickup_extra_charge']);
        });
    }
};
