<?php

namespace App\Domains\Dispatch\Actions;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\Dispatch\Models\JobSheetTask;
use App\Domains\Dispatch\Models\Subsheet;
use App\Domains\MasterData\Models\TransferCode;
use App\Enums\DeliveryOrderStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A CSN's transfer code is changed (client, 8 Dec 2026: J to O). A CSN already on a lorry moves at once to that
 * lorry's job of the new code (KL0001O, opened when there is none; the lorry's own job KL0001 without a code) and
 * leaves the job of the old one. The old job is never deleted by the system: left with nothing on it, it says so
 * and the user removes it (JobSheet::hasNothingLeft). The CSN's subsheets of the old code that have no lorry yet
 * follow to the new code; one already on a lorry stops the change. The change is written on the CSN's audit log.
 */
class ChangeCsnTransferCode
{
    public function __construct(private TransferJobSheets $jobs, private CreateSubsheet $subsheets, private ResolveJobSheet $resolveJobSheet) {}

    /**
     * $moveJob false: the CSN is about to be put on another lorry (Assign to lorry with a new code and a new lorry,
     * client's point 6) - AssignDeliveryOrderToLorry opens that lorry's job of the new code, none on the old lorry.
     *
     * @return bool whether anything changed
     */
    public function execute(ConsignmentNote $csn, ?TransferCode $new, ?User $actor = null, bool $moveJob = true): bool
    {
        $csn->loadMissing(['transferCode', 'deliveryOrder.jobSheet']);
        $old = $csn->transferCode;

        if ((int) ($old?->id ?? 0) === (int) ($new?->id ?? 0)) {
            return false;
        }

        $do = $csn->deliveryOrder;

        if ($do && ! in_array($do->status, [DeliveryOrderStatus::Assigned, DeliveryOrderStatus::Cancelled], true)) {
            throw new InvalidArgumentException('the delivery has started: the transfer code cannot be changed');
        }

        $ofOldCode = $old ? $csn->subsheets()->where('transfer_code', $old->code)->get() : collect();

        if ($onLorry = $ofOldCode->first(fn (Subsheet $subsheet) => $subsheet->delivery_order_id !== null)) {
            throw new InvalidArgumentException('subsheet '.$onLorry->number.' of code '.$old->code.' is already on a lorry: take it off first');
        }

        return DB::transaction(function () use ($csn, $old, $new, $actor, $do, $ofOldCode, $moveJob) {
            $csn->forceFill(['transfer_code_id' => $new?->id])->save();
            $csn->setRelation('transferCode', $new);

            // its subsheets of the old code without a lorry follow (to no code: they stay as they are)
            if ($new) {
                foreach ($ofOldCode as $subsheet) {
                    $subsheet->forceFill([
                        'transfer_code' => $new->code,
                        'number' => $this->subsheets->numberFor($csn, $new->code, $subsheet),
                        // off the old code's waiting job (jobs made before 8 Dec 2026)
                        'job_sheet_id' => null,
                    ])->save();
                }
            }

            $from = $do?->jobSheet;
            $to = null;

            if ($moveJob && $do && $from && $do->status === DeliveryOrderStatus::Assigned) {
                // the lorry's own job (a code job hangs under it), then its job of the new code
                $plain = $from->isTransfer() ? ($from->parent ?: $from) : $from;
                $lorry = $from->lorry;

                if ($plain->isTransfer() && $lorry) {
                    // a code job with no job of the lorry over it (client, 28 Dec 2026): the lorry's job of the new
                    // code, or its own job, is found or made for that day - with the same job number in front
                    $date = $from->operating_date?->toDateString() ?? now()->toDateString();
                    $to = $new
                        ? $this->jobs->forLorryCode($lorry, $date, $from->driver_id, $from->company_id, (bool) $from->is_shared_dispatch, (string) $new->code)
                        : $this->resolveJobSheet->forLorry($lorry, $date, $from->driver_id, $from->company_id, (bool) $from->is_shared_dispatch);
                } elseif ($new && $this->holdsOnly($from, $do->id) && ! $this->openCodeJob($from, (string) $new->code)) {
                    // the CSN is the only thing on the lorry's own job (client, 30 Dec 2026: put on a lorry first,
                    // the code given after - KL0005 stayed empty beside KL0005J): the job itself becomes the code's
                    // job, KL0005 -> KL0005J; nothing is left behind
                    $to = $this->becomeCodeJob($from, (string) $new->code);
                } else {
                    $to = $new ? $this->jobs->forCode($plain, (string) $new->code) : $plain;
                }

                if ((int) $to->id !== (int) $from->id) {
                    JobSheetTask::query()->where('job_sheet_id', $from->id)->where('delivery_order_id', $do->id)->delete();
                    $do->forceFill(['job_sheet_id' => $to->id])->save();
                    JobSheetTask::query()->firstOrCreate(
                        ['job_sheet_id' => $to->id, 'delivery_order_id' => $do->id],
                        ['sequence' => (int) $to->tasks()->max('sequence') + 1, 'route_group' => $csn->delivery_state],
                    );
                }
            }

            // the new code makes its subsheet by itself (Master Data -> Transfer Codes)
            if ($do) {
                $this->subsheets->autoFor($csn);
            }

            activity()->performedOn($csn)->causedBy($actor)->log(
                'Transfer code '.($old?->code ?? 'none').' → '.($new?->code ?? 'none')
                .($to && $from && (int) $to->id !== (int) $from->id ? ' · job '.$from->number.' → '.$to->number : '')
            );

            return true;
        });
    }

    /** The lorry's own job with this delivery and nothing else on it: no other CSN, no subsheet, no code job under it. */
    private function holdsOnly(JobSheet $job, int $deliveryOrderId): bool
    {
        return ! $job->isTransfer()
            && $job->lorry_id !== null
            && $job->status === \App\Enums\JobSheetStatus::Draft
            && ! $job->deliveryOrders()->whereKeyNot($deliveryOrderId)->exists()
            && ! $job->tasks()->where('delivery_order_id', '!=', $deliveryOrderId)->exists()
            && ! $job->subsheets()->exists()
            && ! $job->transferJobSheets()->exists();
    }

    /** The lorry's open job of the code on that day, if it has one already (the CSN joins it instead). */
    private function openCodeJob(JobSheet $job, string $code): bool
    {
        return JobSheet::query()
            ->where('kind', TransferJobSheets::KIND_TRANSFER)
            ->where('transfer_code', strtoupper(trim($code)))
            ->where('lorry_id', $job->lorry_id)
            ->whereDate('operating_date', $job->operating_date?->toDateString() ?? now()->toDateString())
            ->where('status', '!=', \App\Enums\JobSheetStatus::Completed->value)
            ->exists();
    }

    private function becomeCodeJob(JobSheet $job, string $code): JobSheet
    {
        $code = strtoupper(trim($code));
        $base = $job->number.$code;
        $number = $base;
        $n = 1;

        while (JobSheet::query()->withoutGlobalScopes()->numberedInMonth($number, $job->operating_date)->exists()) {
            $number = $base.'-'.(++$n);
        }

        $job->forceFill(['number' => $number, 'kind' => TransferJobSheets::KIND_TRANSFER, 'transfer_code' => $code, 'parent_job_sheet_id' => null])->save();

        return $job;
    }

    /** A job of a transfer code left with nothing on it (its CSNs moved to another code): the user removes it. */
    public function removeEmptyJob(JobSheet $sheet): void
    {
        if (! $sheet->hasNothingLeft()) {
            throw new InvalidArgumentException($sheet->number.' still has deliveries on it.');
        }

        $sheet->delete();
    }
}
