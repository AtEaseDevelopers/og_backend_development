<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The receipt number (ORYYMM#####) is counted per company, as the invoice: two companies both issue OR261200001.
 * The number was unique over all companies, so the second company's payment failed (found 12 Dec 2026). Unique per
 * company now, as invoices, credit notes and refund notes are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropUnique('receipts_number_unique');
            $table->unique(['source_branch_id', 'number'], 'receipts_company_number_unique');
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropUnique('receipts_company_number_unique');
            $table->unique('number', 'receipts_number_unique');
        });
    }
};
