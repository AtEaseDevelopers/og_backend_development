<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The default pick-up minimum of a company (RM 250), set on Master Data -> Drop-off Minimum Charges (user, 10 Dec
 * 2026). Empty = the standard RM 250.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('branches', 'pickup_min_charge')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->decimal('pickup_min_charge', 15, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('branches', 'pickup_min_charge')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->dropColumn('pickup_min_charge');
            });
        }
    }
};
