<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Own collection codes per store (client's profit sharing sheet and answers, 31 Dec 2026; KL only):
 * JB Store JO, Muar Store PO, G.Y.L MO - not one code O for every store.
 *
 * 1. A transfer code may have a second set of percentages for a CSN whose sales amount is more than an amount
 *    (JO: 40 / 40 / 20, more than RM 200: 80 / 20 / -).
 * 2. A store has its own collection code (Master Data > Stores); a Self Collection order to it takes that code.
 * 3. KL's codes JO, PO, M, MO are made when missing, with the sheet's percentages; the stores named as on the sheet
 *    get their code. Both are edited on Master Data afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_codes', function (Blueprint $table) {
            if (! Schema::hasColumn('transfer_codes', 'over_amount')) {
                $table->decimal('over_amount', 12, 2)->nullable();
                $table->decimal('over_main_lorry_percent', 5, 2)->nullable();
                $table->decimal('over_sub_lorry_percent', 5, 2)->nullable();
                $table->decimal('over_company_percent', 5, 2)->nullable();
            }
        });

        Schema::table('stores', function (Blueprint $table) {
            if (! Schema::hasColumn('stores', 'own_collection_code')) {
                $table->string('own_collection_code', 50)->nullable();
            }
        });

        $companyId = DB::table('companies')->where('code', 'KL')->value('id');

        if (! $companyId) {
            return;
        }

        // code => name, the code it follows (type, destination), main %, sub %, company %, more than RM, then main / sub / company %
        $codes = [
            'JO' => ['KL to JB Store - own collection', 'J', 40, 40, 20, 200, 80, 20, null],
            'PO' => ['KL to Muar Store - own collection', 'P', 40, 40, 20, null, null, null, null],
            'M' => ['KL to G.Y.L', null, 40, 40, 20, null, null, null, null],
            'MO' => ['KL to G.Y.L - own collection', 'M', 80, 20, null, null, null, null, null],
        ];
        $made = 0;

        foreach ($codes as $code => [$name, $like, $main, $sub, $company, $over, $overMain, $overSub, $overCompany]) {
            if (DB::table('transfer_codes')->where('company_id', $companyId)->where('code', $code)->exists()) {
                continue;
            }

            $base = $like ? DB::table('transfer_codes')->where('company_id', $companyId)->where('code', $like)->first() : null;

            DB::table('transfer_codes')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'destination_branch_id' => $base->destination_branch_id ?? null,
                'type' => $base->type ?? 'transfer',
                'main_lorry_percent' => $main,
                'sub_lorry_percent' => $sub,
                'company_percent' => $company,
                'goods_rate_applies' => true,
                'auto_subsheet' => false,
                'over_amount' => $over,
                'over_main_lorry_percent' => $overMain,
                'over_sub_lorry_percent' => $overSub,
                'over_company_percent' => $overCompany,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $made++;
        }

        // the stores of the sheet, by their name
        $names = ['/\bJB\b|JOHOR/i' => 'JO', '/MUAR/i' => 'PO', '/G\.?\s?Y\.?\s?L/i' => 'MO'];
        $set = 0;

        foreach (DB::table('stores')->whereNull('own_collection_code')->get(['id', 'name']) as $store) {
            foreach ($names as $pattern => $code) {
                if (preg_match($pattern, (string) $store->name)) {
                    DB::table('stores')->where('id', $store->id)->update(['own_collection_code' => $code]);
                    $set++;
                    break;
                }
            }
        }

        echo "  {$made} transfer code(s) made (JO, PO, M, MO); {$set} store(s) given their own collection code - check Master Data > Stores.\n";
    }

    public function down(): void
    {
        Schema::table('transfer_codes', fn (Blueprint $table) => $table->dropColumn(['over_amount', 'over_main_lorry_percent', 'over_sub_lorry_percent', 'over_company_percent']));
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('own_collection_code'));
    }
};
