<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AutoCount sync state for credit notes: 'not_synced' (default) → 'queued' (staff queued it) → 'synced' with the
 * AutoCount Credit Note DocNo, or 'failed'. Shown in the Credit Notes list's AC Sync column; the plugin pulls queued
 * ones and creates an AutoCount Credit Note that credits the original invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->string('autocount_sync_status')->default('not_synced')->after('einvoice_response');
            $table->string('autocount_doc_no')->nullable()->after('autocount_sync_status');
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->dropColumn(['autocount_sync_status', 'autocount_doc_no']);
        });
    }
};
