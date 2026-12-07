<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A transfer code may make its subsheet by itself (client, 8 Dec 2026): a tick on Master Data -> Transfer Codes. A CSN
 * given such a code and put on a lorry gets one subsheet of that code, waiting for its own lorry. Off for every code
 * to start with: not every code needs it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_codes', function (Blueprint $table) {
            if (! Schema::hasColumn('transfer_codes', 'auto_subsheet')) {
                $table->boolean('auto_subsheet')->default(false)->after('goods_rate_applies');
            }
        });
    }

    public function down(): void
    {
        Schema::table('transfer_codes', function (Blueprint $table) {
            if (Schema::hasColumn('transfer_codes', 'auto_subsheet')) {
                $table->dropColumn('auto_subsheet');
            }
        });
    }
};
