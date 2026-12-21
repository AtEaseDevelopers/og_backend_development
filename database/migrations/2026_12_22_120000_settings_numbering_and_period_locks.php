<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Settings page (client's no. 26, via user 22 Dec 2026): how each document's running number counts (keeps growing
 * or restarts every month) and whether it goes to AutoCount, and the months closed for each document (soft lock) with
 * the hard lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_number_settings')) {
            Schema::create('document_number_settings', function (Blueprint $table): void {
                $table->id();
                // the company's own branch row, as the counters (document_number_sequences.branch_id)
                $table->unsignedBigInteger('branch_id');
                $table->string('document_type', 20);
                // number = keeps growing, month = restarts every month
                $table->string('method', 10)->default('number');
                $table->boolean('link_to_ac')->default(true);
                $table->timestamps();
                $table->unique(['branch_id', 'document_type']);
            });
        }

        if (! Schema::hasTable('period_locks')) {
            Schema::create('period_locks', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedSmallInteger('year');
                $table->unsignedTinyInteger('month');
                // a document of PeriodLock::DOCUMENTS, or "hard": every month up to this one is closed for good
                $table->string('document', 20);
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'year', 'month', 'document']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('period_locks');
        Schema::dropIfExists('document_number_settings');
    }
};
