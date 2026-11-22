<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The lorry chosen when the order is keyed in (client, 23 Nov 2026 - the second way to assign a lorry): kept on the
 * order record, and its CSN is put on that lorry when the CSN is created.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quotations', 'lorry_id')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->unsignedBigInteger('lorry_id')->nullable()->after('pickup_date');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('quotations', 'lorry_id')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->dropColumn('lorry_id');
            });
        }
    }
};
