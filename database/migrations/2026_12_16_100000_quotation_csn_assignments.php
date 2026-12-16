<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create order: a lorry and a transfer code per CSN of the record (client, 16 Dec 2026) - an order with two chartered
 * lorries, or with several consignees, makes several CSNs and each one can go on its own lorry with its own code.
 * Kept on the order as a list, in the order the CSNs are made; null = the one lorry / code of the order, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quotations', 'csn_assignments')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->json('csn_assignments')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('quotations', 'csn_assignments')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->dropColumn('csn_assignments');
            });
        }
    }
};
