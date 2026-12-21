<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AutoCount document number a synced invoice was created as (the Cash Sale / Invoice DocNo the plugin reports
 * back). Shown in the invoice listing's AC Sync column. autocount_sync_status already exists (not_synced default);
 * it now also takes the value 'queued' while an invoice waits for the plugin to pull it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('autocount_doc_no')->nullable()->after('autocount_sync_status');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('autocount_doc_no');
        });
    }
};
