<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A consignor / consignee keeps its Postcode and State as fields beside the address (client, 21 Dec 2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consignor_consignees', function (Blueprint $table): void {
            $table->string('postcode', 20)->nullable()->after('address');
            $table->string('state', 100)->nullable()->after('postcode');
        });
    }

    public function down(): void
    {
        Schema::table('consignor_consignees', fn (Blueprint $table) => $table->dropColumn(['postcode', 'state']));
    }
};
