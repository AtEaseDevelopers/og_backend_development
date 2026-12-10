<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A branch's own letterhead (user, 10 Dec 2026): printed at the top of the Job Sheet PDF only. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sa_locations', 'letterhead')) {
            Schema::table('sa_locations', function (Blueprint $table): void {
                $table->text('letterhead')->nullable()->after('address');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sa_locations', 'letterhead')) {
            Schema::table('sa_locations', fn (Blueprint $table) => $table->dropColumn('letterhead'));
        }
    }
};
