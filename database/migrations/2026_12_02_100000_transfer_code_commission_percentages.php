<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The commission share of a transfer code (client's sheet, user 2 Dec 2026 - KL only): the main lorry's and the sub
 * lorry's percentage of the CSN amount, set by the admin on Master Data -> Transfer codes. The main lorry's share is
 * then multiplied by the goods rate (73% general ... 87.2% a 40 FT lorry) unless the code says not to (L and T).
 * A code without percentages (C and S are not confirmed yet) is paid like a CSN without a code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_codes', function (Blueprint $table) {
            if (! Schema::hasColumn('transfer_codes', 'main_lorry_percent')) {
                $table->decimal('main_lorry_percent', 5, 2)->nullable()->after('type');
                $table->decimal('sub_lorry_percent', 5, 2)->nullable()->after('main_lorry_percent');
                $table->boolean('goods_rate_applies')->default(true)->after('sub_lorry_percent');
            }
        });

        $companyId = DB::table('companies')->where('code', 'KL')->value('id');

        if (! $companyId) {
            return;
        }

        // code => main lorry %, sub lorry %, then x the goods rate
        $shares = [
            'A' => [80, null, true],
            'E' => [40, 40, true],
            'J' => [40, 40, true],
            'K' => [40, 40, true],
            'P' => [40, 40, true],
            'L' => [80, null, false],
            'T' => [50, 50, false],
        ];

        foreach ($shares as $code => [$main, $sub, $goods]) {
            DB::table('transfer_codes')->where('company_id', $companyId)->where('code', $code)->whereNull('main_lorry_percent')
                ->update(['main_lorry_percent' => $main, 'sub_lorry_percent' => $sub, 'goods_rate_applies' => $goods]);
        }
    }

    public function down(): void
    {
        Schema::table('transfer_codes', fn (Blueprint $table) => $table->dropColumn(['main_lorry_percent', 'sub_lorry_percent', 'goods_rate_applies']));
    }
};
