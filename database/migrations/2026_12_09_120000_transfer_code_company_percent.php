<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transfer codes: the Company % of the client's profit sharing sheet (user, 9 Dec 2026), beside Main lorry % and
 * Sub lorry / agency %. A code that already has its lorry shares gets what is left of 100 (80 + 0 = 20; 40 + 40 = 20;
 * 80 + 20 = none). It is a record of the sheet: the commission is still worked out from the lorry shares.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('transfer_codes', 'company_percent')) {
            Schema::table('transfer_codes', fn (Blueprint $table) => $table->decimal('company_percent', 5, 2)->nullable()->after('sub_lorry_percent'));
        }

        foreach (DB::table('transfer_codes')->whereNotNull('main_lorry_percent')->whereNull('company_percent')->get(['id', 'main_lorry_percent', 'sub_lorry_percent']) as $code) {
            $left = round(100 - (float) $code->main_lorry_percent - (float) ($code->sub_lorry_percent ?? 0), 2);

            if ($left > 0) {
                DB::table('transfer_codes')->where('id', $code->id)->update(['company_percent' => $left]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('transfer_codes', 'company_percent')) {
            Schema::table('transfer_codes', fn (Blueprint $table) => $table->dropColumn('company_percent'));
        }
    }
};
