<?php

namespace App\Domains\Dispatch\Actions;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\Dispatch\Models\Subsheet;
use App\Domains\MasterData\Models\Lorry;
use App\Enums\DeliveryOrderStatus;
use App\Enums\JobSheetStatus;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Transfer job sheets (client's BA, 3 Nov 2026): a CSN assigned to lorry A sits on lorry A's own (main) job sheet.
 * Each subsheet of that CSN with a transfer code (J, O, …) does not go on a lorry by itself: it is put on lorry A's
 * transfer job sheet for that code and day — opened by the system as lorry A's job number + the code
 * (JS-KL-261000019J), with no lorry and no driver — together with every other code-J subsheet from lorry A's CSNs.
 * Lorry B's code-J subsheets make lorry B's own code-J job sheet.
 *
 * The transfer job sheet starts on lorry A and its driver (user, 2 Dec 2026: KL0072J is KL0072's own subsheet, and the
 * same job number normally has the same lorry and driver - it waited without a lorry before), so each leg put on it
 * goes to that driver at once. "Change lorry" gives the whole sheet (every leg on it) to another lorry and driver.
 * A sheet opened before this, or from a main job without a lorry, still waits to be assigned.
 */
class TransferJobSheets
{
    public const KIND_MAIN = 'main';

    public const KIND_TRANSFER = 'transfer';

    public function __construct(private CreateSubsheet $subsheets) {}

    /**
     * Puts a subsheet with a transfer code on its main lorry's transfer job sheet for that code (opened if none),
     * once the CSN is on a main lorry. Returns the job sheet, or null when there is nothing to do yet.
     */
    public function place(Subsheet $subsheet): ?JobSheet
    {
        $code = strtoupper(trim((string) $subsheet->transfer_code));

        if ($code === '' || $subsheet->delivery_order_id !== null || $subsheet->job_sheet_id !== null) {
            return null;
        }

        // a pickup has no job number of its own with a letter behind (client, 16 Nov 2026): only a transfer /
        // break-bulk code opens "KL0001J"; the pickup goes on the job sheet of the lorry it is given to, under that
        // lorry's normal job number
        if ($subsheet->task_type === 'incoming_psi') {
            return null;
        }

        $csn = $subsheet->consignmentNote()->with('deliveryOrder.jobSheet')->first();
        $main = $csn?->deliveryOrder?->jobSheet;

        if (! $main || $main->isTransfer()) {
            return null;
        }

        return DB::transaction(function () use ($subsheet, $main, $code) {
            $sheet = $this->forMain($main, $code);
            $subsheet->forceFill(['job_sheet_id' => $sheet->id])->save();

            // the sheet is on a lorry already (its main job's, or the one it was changed to): the leg goes on it now
            if ($sheet->lorry_id && ($lorry = Lorry::query()->find($sheet->lorry_id)) && $lorry->is_active) {
                $this->subsheets->assignToLorry($subsheet->fresh(), $lorry, [
                    'sub_driver_id' => $sheet->driver_id,
                    'operating_date' => $sheet->operating_date?->toDateString() ?? now()->toDateString(),
                ], $sheet);
            }

            return $sheet;
        });
    }

    /** The subsheets of a CSN still waiting for a job sheet (created before the CSN was on a lorry), placed now. */
    public function placePending(ConsignmentNote $csn): int
    {
        $placed = 0;

        foreach ($csn->subsheets()->whereNull('delivery_order_id')->whereNull('job_sheet_id')->whereNotNull('transfer_code')->get() as $subsheet) {
            if ($this->place($subsheet)) {
                $placed++;
            }
        }

        return $placed;
    }

    /** Lorry A's open transfer job sheet for a code on the main sheet's day, opened when there is none. */
    public function forMain(JobSheet $main, string $code): JobSheet
    {
        $code = strtoupper(trim($code));
        $open = JobSheet::query()
            ->where('kind', self::KIND_TRANSFER)
            ->where('parent_job_sheet_id', $main->id)
            ->where('transfer_code', $code)
            ->where('status', '!=', JobSheetStatus::Completed->value)
            ->orderByDesc('id')
            ->first();

        if ($open) {
            return $open;
        }

        // lorry A's job number + the code; a second sheet of the same code on the same day (the first completed) -2
        $base = $main->number.$code;
        $number = $base;
        $n = 1;

        while (JobSheet::query()->where('number', $number)->exists()) {
            $number = $base.'-'.(++$n);
        }

        return JobSheet::query()->create([
            'number' => $number,
            'kind' => self::KIND_TRANSFER,
            'parent_job_sheet_id' => $main->id,
            'transfer_code' => $code,
            'company_id' => $main->company_id,
            'operating_branch_id' => $main->operating_branch_id,
            // the main job's lorry, driver and trip (user, 2 Dec 2026); changed with "Change lorry"
            'lorry_id' => $main->lorry_id,
            'driver_id' => $main->lorry_id ? $main->driver_id : null,
            'operating_date' => $main->operating_date,
            // a lorry's sheets of a day each have their own trip number (unique in the database): the next one
            'trip_no' => $main->lorry_id
                ? (int) JobSheet::query()->where('lorry_id', $main->lorry_id)->whereDate('operating_date', $main->operating_date?->toDateString() ?? now()->toDateString())->max('trip_no') + 1
                : 0,
            'status' => JobSheetStatus::Draft,
            'is_shared_dispatch' => false,
        ]);
    }

    /**
     * Someone picks the transfer job sheet up: the whole sheet goes to the lorry (and driver: the lorry's default
     * driver unless given) — every leg on it gets its delivery order and task on this sheet.
     *
     * @return int the legs put on the lorry
     */
    public function assign(JobSheet $sheet, Lorry $lorry, ?int $driverId = null): int
    {
        if (! $sheet->isTransfer()) {
            throw new InvalidArgumentException($sheet->number.' is not a transfer job.');
        }

        if ($sheet->status === JobSheetStatus::Completed) {
            throw new InvalidArgumentException($sheet->number.' is completed.');
        }

        if (! $lorry->is_active) {
            throw new InvalidArgumentException('Lorry '.$lorry->registration_no.' is not active.');
        }

        // the main lorry is allowed (user, 2 Dec 2026): the sheet starts on it, and may be given back to it

        // a leg already out with its driver or done stays with that lorry: the sheet cannot change lorry any more
        $started = $sheet->subsheets()->whereNotNull('delivery_order_id')
            ->whereHas('deliveryOrder', fn ($q) => $q->whereNotIn('status', [DeliveryOrderStatus::Assigned->value, DeliveryOrderStatus::Cancelled->value]))
            ->exists();

        if ($started && (int) $sheet->lorry_id !== (int) $lorry->id) {
            throw new InvalidArgumentException($sheet->number.' has a leg already in transit or delivered: its lorry cannot be changed.');
        }

        return DB::transaction(function () use ($sheet, $lorry, $driverId) {
            $lorry->loadMissing(['branch', 'defaultDriver']);
            $driverId = $driverId ?: $lorry->default_driver_id;
            $date = $sheet->operating_date?->toDateString() ?? now()->toDateString();

            if ((int) $sheet->lorry_id !== (int) $lorry->id) {
                $tripNo = (int) JobSheet::query()->where('lorry_id', $lorry->id)->whereDate('operating_date', $date)->max('trip_no') + 1;
                $sheet->forceFill([
                    'lorry_id' => $lorry->id,
                    'driver_id' => $driverId,
                    'trip_no' => $tripNo,
                    'is_shared_dispatch' => (int) $sheet->operating_branch_id !== (int) $lorry->branch_id,
                ])->save();
            } elseif ($driverId && (int) $sheet->driver_id !== (int) $driverId) {
                $sheet->forceFill(['driver_id' => $driverId])->save();
            }

            $legs = 0;

            // the legs already on the sheet's earlier lorry follow it to this one (they stay on this job sheet)
            foreach ($sheet->subsheets()->whereNotNull('delivery_order_id')->with('deliveryOrder')->get() as $subsheet) {
                $do = $subsheet->deliveryOrder;

                if (! $do || $do->status !== DeliveryOrderStatus::Assigned) {
                    continue;
                }

                $legDriver = $driverId ?: $do->driver_id;
                $do->forceFill(['lorry_id' => $lorry->id, 'driver_id' => $legDriver])->save();
                $subsheet->forceFill(['sub_lorry_id' => $lorry->id, 'sub_driver_id' => $legDriver])->save();
                \App\Domains\Dispatch\Models\ProfitSharingTransaction::query()->where('delivery_order_id', $do->id)->where('status', 'pending')->update(['assisting_driver_id' => $legDriver]);
                $legs++;
            }

            foreach ($sheet->subsheets()->whereNull('delivery_order_id')->get() as $subsheet) {
                $this->subsheets->assignToLorry($subsheet, $lorry, ['sub_driver_id' => $driverId, 'operating_date' => $date], $sheet);
                $legs++;
            }

            return $legs;
        });
    }
}
