<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transfer codes per company, and a lorry's transfer code (user, 26 Nov 2026). Each company has its own list - the
 * existing codes go to the KL company - and the same code may be used by two companies. A lorry may have one code:
 * a user given that code (as staff) sees that lorry.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('transfer_codes', 'company_id')) {
            Schema::table('transfer_codes', function (Blueprint $table): void {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('companies')->nullOnDelete();
            });
        }

        $kl = DB::table('companies')->where('code', 'KL')->value('id')
            ?? DB::table('companies')->whereIn('branch_id', DB::table('branches')->where('code', 'KL')->pluck('id'))->orderBy('id')->value('id');

        if ($kl) {
            DB::table('transfer_codes')->whereNull('company_id')->update(['company_id' => $kl]);
        }

        // a code is unique within its company, not across companies
        try {
            Schema::table('transfer_codes', fn (Blueprint $table) => $table->dropUnique(['code']));
        } catch (Throwable) {
            // already gone
        }

        try {
            Schema::table('transfer_codes', fn (Blueprint $table) => $table->unique(['company_id', 'code']));
        } catch (Throwable) {
            // already there
        }

        if (! Schema::hasColumn('lorries', 'transfer_code_id')) {
            Schema::table('lorries', function (Blueprint $table): void {
                $table->foreignId('transfer_code_id')->nullable()->after('lorry_company_id')->constrained('transfer_codes')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('lorries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('transfer_code_id');
        });
    }
};
