<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The job number restarts every month from 0001 (client, 8 Dec 2026): KL0001 is issued again each month, so a job
 * number is no longer unique for all time - it is unique within the month of the job's date (checked in the code).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_sheets', function (Blueprint $table) {
            $table->dropUnique('job_sheets_number_unique');
            $table->index('number', 'job_sheets_number_index');
        });
    }

    public function down(): void
    {
        Schema::table('job_sheets', function (Blueprint $table) {
            $table->dropIndex('job_sheets_number_index');
            $table->unique('number');
        });
    }
};
