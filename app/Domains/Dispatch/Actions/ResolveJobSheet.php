<?php

namespace App\Domains\Dispatch\Actions;

use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Lorry;
use App\Enums\DocumentType;
use App\Enums\JobSheetStatus;
use App\Services\DocumentNumberingService;

/**
 * Finds the job sheet (trip) a lorry is working on for a date, or opens the next trip.
 *
 * Section I: a driver may run Trip 1, Trip 2, … on the same day. Each trip is its own
 * Job Sheet with its own number, tasks and lorry information. Completed trips are never
 * reopened: the next assignment starts a new trip.
 */
class ResolveJobSheet
{
    public function __construct(private DocumentNumberingService $numbering) {}

    public function forLorry(
        Lorry $lorry,
        string $date,
        ?int $driverId = null,
        ?int $companyId = null,
        bool $shared = false,
        bool $newTrip = false,
    ): JobSheet {
        $lorry->loadMissing(['branch', 'defaultDriver']);
        $resolvedDriverId = $driverId ?: $lorry->default_driver_id;

        $base = JobSheet::query()
            // a lorry's own trips; its transfer job sheets (picked up) are separate sheets
            ->where('kind', 'main')
            ->where('lorry_id', $lorry->id)
            ->whereDate('operating_date', $date);

        if (! $newTrip) {
            $open = (clone $base)
                ->where('status', '!=', JobSheetStatus::Completed->value)
                ->orderByDesc('trip_no')
                ->first();

            if ($open) {
                $updates = [];

                if ($resolvedDriverId && (int) $open->driver_id !== (int) $resolvedDriverId) {
                    $updates['driver_id'] = $resolvedDriverId;
                }

                if ($shared && ! $open->is_shared_dispatch) {
                    $updates['is_shared_dispatch'] = true;
                }

                if ($updates !== []) {
                    $open->update($updates);
                }

                return $open;
            }
        }

        // the next number over every sheet of the lorry that day: a transfer job on this lorry holds one too (the
        // lorry, day and trip number are unique together)
        $tripNo = (int) JobSheet::query()->where('lorry_id', $lorry->id)->whereDate('operating_date', $date)->max('trip_no') + 1;

        // the lorry has a job of a transfer code open that day and no job of its own (KL0162A alone; client, 28 Dec
        // 2026): its own job takes the same number without the letter, KL0162, and the code jobs hang under it
        $codeJobs = $newTrip ? collect() : $this->openCodeJobs($lorry, $date);
        $number = $this->baseNumber($codeJobs, $date) ?? $this->nextNumber($lorry, $date);

        $main = JobSheet::query()->create([
            'number' => $number,
            'company_id' => $lorry->company_id ?? $companyId,
            'operating_branch_id' => $lorry->branch_id,
            'lorry_id' => $lorry->id,
            'driver_id' => $resolvedDriverId,
            'operating_date' => $date,
            'trip_no' => $tripNo,
            'status' => JobSheetStatus::Draft,
            'is_shared_dispatch' => $shared,
        ]);

        if (str_starts_with((string) $codeJobs->first()?->number, $main->number)) {
            JobSheet::query()->whereIn('id', $codeJobs->filter(fn (JobSheet $job) => str_starts_with($job->number, $main->number))->pluck('id'))
                ->update(['parent_job_sheet_id' => $main->id]);
        }

        return $main;
    }

    /** The lorry's own job still open on a day, if it has one (none is made). */
    public function openMain(Lorry $lorry, string $date): ?JobSheet
    {
        return JobSheet::query()
            ->where('kind', 'main')
            ->where('lorry_id', $lorry->id)
            ->whereDate('operating_date', $date)
            ->where('status', '!=', JobSheetStatus::Completed->value)
            ->orderByDesc('trip_no')
            ->first();
    }

    /**
     * The lorry's open jobs of a transfer code that hang under no job of its own (client, 28 Dec 2026: a lorry whose
     * CSNs all carry a code has the code's job only, KL0162A, and no empty KL0162).
     *
     * @return \Illuminate\Support\Collection<int, JobSheet>
     */
    public function openCodeJobs(Lorry $lorry, string $date): \Illuminate\Support\Collection
    {
        return JobSheet::query()
            ->where('kind', 'transfer')
            ->whereNull('parent_job_sheet_id')
            ->whereNotNull('transfer_code')
            ->where('lorry_id', $lorry->id)
            ->whereDate('operating_date', $date)
            ->where('status', '!=', JobSheetStatus::Completed->value)
            ->orderBy('id')
            ->get();
    }

    /**
     * The job number the code jobs share - KL0162 of KL0162A - when it is free that month.
     *
     * @param  \Illuminate\Support\Collection<int, JobSheet>  $codeJobs
     */
    public function baseNumber(\Illuminate\Support\Collection $codeJobs, string $date, bool $mustBeFree = true): ?string
    {
        foreach ($codeJobs as $job) {
            $base = preg_replace('/'.preg_quote((string) $job->transfer_code, '/').'(-\d+)?$/', '', (string) $job->number);

            if ($base !== '' && $base !== $job->number && (! $mustBeFree || ! JobSheet::query()->withoutGlobalScopes()->numberedInMonth($base, $date)->exists())) {
                return $base;
            }
        }

        return null;
    }

    /**
     * The next job number of the lorry's branch. It restarts every month, by the job's date (client, 8 Dec 2026). A
     * job created by hand may already carry the next number (free text, 26 Nov 2026): the numbers in use that month
     * are skipped.
     */
    public function nextNumber(Lorry $lorry, string $date): string
    {
        $lorry->loadMissing('branch');

        do {
            $number = $this->numbering->nextJob($lorry->branch, \Illuminate\Support\Carbon::parse($date));
        } while (JobSheet::query()->withoutGlobalScopes()->numberedInMonth($number, $date)->exists());

        return $number;
    }
}
