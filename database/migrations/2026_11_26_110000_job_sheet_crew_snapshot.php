<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A job's lorry, driver and attendant kept on the job itself (client, 26 Nov 2026: 'a job is a hard record; a change
 * to a driver or attendant in Master Data must not change it, only the jobs made after'). Existing jobs are filled from
 * their lorry and driver as they are today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_sheets', function (Blueprint $table): void {
            foreach (['lorry_no', 'lorry_type', 'driver_name', 'driver_phone', 'attendant_name', 'attendant_phone'] as $column) {
                if (! Schema::hasColumn('job_sheets', $column)) {
                    $table->string($column)->nullable();
                }
            }
        });

        foreach (DB::table('job_sheets')->get(['id', 'lorry_id', 'driver_id']) as $sheet) {
            $lorry = $sheet->lorry_id ? DB::table('lorries')->where('id', $sheet->lorry_id)->first(['registration_no', 'type']) : null;
            $driver = $sheet->driver_id ? DB::table('drivers')->where('id', $sheet->driver_id)->first(['name', 'phone', 'attendant_name', 'attendant_phone']) : null;

            DB::table('job_sheets')->where('id', $sheet->id)->update([
                'lorry_no' => $lorry?->registration_no,
                'lorry_type' => $lorry?->type,
                'driver_name' => $driver?->name,
                'driver_phone' => $driver?->phone,
                'attendant_name' => $driver?->attendant_name,
                'attendant_phone' => $driver?->attendant_phone,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('job_sheets', function (Blueprint $table): void {
            $table->dropColumn(['lorry_no', 'lorry_type', 'driver_name', 'driver_phone', 'attendant_name', 'attendant_phone']);
        });
    }
};
