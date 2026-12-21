<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AutoCount A/R Payment DocNo a synced receipt (Official Receipt) was created as. Shown in the Payment Records
 * list's AC Sync column. receipts.autocount_sync_status already exists (not_synced default); it now also takes
 * 'queued' while a receipt waits for the plugin to create its A/R Payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table): void {
            $table->string('autocount_doc_no')->nullable()->after('autocount_sync_status');
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table): void {
            $table->dropColumn('autocount_doc_no');
        });
    }
};
