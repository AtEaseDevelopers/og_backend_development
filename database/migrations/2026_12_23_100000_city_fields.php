<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A City beside the Postcode and State (client, 23 Dec 2026): on a consignor / consignee and on a lead. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consignor_consignees', fn (Blueprint $table) => $table->string('city', 100)->nullable()->after('postcode'));
        Schema::table('leads', fn (Blueprint $table) => $table->string('city', 100)->nullable()->after('address'));
    }

    public function down(): void
    {
        Schema::table('consignor_consignees', fn (Blueprint $table) => $table->dropColumn('city'));
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('city'));
    }
};
