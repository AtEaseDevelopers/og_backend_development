<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The CSN return period of a company in days (client, via user 12 Dec 2026), set on the Unreturned CSN Monitoring
 * page. Empty = the standard 7 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('branches', 'csn_return_days')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->unsignedSmallInteger('csn_return_days')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('branches', 'csn_return_days')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->dropColumn('csn_return_days');
            });
        }
    }
};
