<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drop-off types are the rows of Drop-off Minimum Charges (client, 17 Dec 2026: staff add a type such as Jetty).
 * Each row gets the name of its type; the rows there keep their type and amount.
 */
return new class extends Migration
{
    private const NAMES = [
        'supermarket' => 'Shopping Centre', 'construction' => 'Construction Site', 'household' => 'Household',
        'hospital' => 'Hospital', 'hotel' => 'Hotel', 'own_company' => 'Own Company', 'port' => 'Port',
        'factory' => 'Factory', 'other' => 'Others', 'default' => 'Default',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('drop_off_min_charges', 'name')) {
            Schema::table('drop_off_min_charges', fn (Blueprint $table) => $table->string('name', 60)->nullable()->after('drop_off_type'));
        }

        foreach (self::NAMES as $type => $name) {
            DB::table('drop_off_min_charges')->where('drop_off_type', $type)->whereNull('name')->update(['name' => $name]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('drop_off_min_charges', 'name')) {
            Schema::table('drop_off_min_charges', fn (Blueprint $table) => $table->dropColumn('name'));
        }
    }
};
