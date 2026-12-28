<?php

namespace App\Domains\Dispatch\Actions;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\JobSheetTask;
use App\Domains\Dispatch\Models\Subsheet;
use App\Domains\MasterData\Models\Lorry;
use App\Enums\CsnStatus;
use App\Enums\DeliveryOrderStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AssignDeliveryOrderToLorry
{
    public function __construct(private ResolveJobSheet $resolveJobSheet) {}

    public function execute(
        DeliveryOrder $do,
        Lorry $lorry,
        ?string $operatingDate = null,
        ?int $driverId = null,
        // the trip chosen on the form when the lorry has more than one open trip (user, 26 Nov 2026)
        ?\App\Domains\Dispatch\Models\JobSheet $trip = null,
    ): DeliveryOrder {
        $do->loadMissing(['jobSheet', 'consignmentNote', 'sourceBranch']);

        if ($do->status === DeliveryOrderStatus::Delivered) {
            throw new InvalidArgumentException('Delivered delivery orders cannot be reassigned.');
        }

        if ($do->status === DeliveryOrderStatus::Cancelled) {
            throw new InvalidArgumentException('Cancelled delivery orders cannot be reassigned.');
        }

        $csn = $do->consignmentNote;
        if ($csn?->status === CsnStatus::Cancelled) {
            throw new InvalidArgumentException('Cancelled CSN cannot be assigned.');
        }

        if ($csn && ! $csn->canAssignToLorry()) {
            throw new InvalidArgumentException(
                'Cash Bill CSN requires full payment before assignment / printing.'
            );
        }

        $date = $operatingDate
            ? Carbon::parse($operatingDate)->toDateString()
            : ($do->jobSheet?->operating_date?->toDateString() ?? now()->toDateString());

        return DB::transaction(function () use ($do, $lorry, $date, $driverId, $csn, $trip) {
            $lorry->load('defaultDriver', 'branch');
            $resolvedDriverId = $driverId ?: $lorry->default_driver_id;
            $isShared = $do->source_branch_id !== $lorry->branch_id;

            $jobSheet = $trip && (int) $trip->lorry_id === (int) $lorry->id ? $trip : null;

            // a CSN with a transfer code stays on a job of its code on the new lorry too - KL0007J (client, 8 Dec
            // 2026; it went on that lorry's plain job); the same for a subsheet's leg with a code
            $code = $do->isSubDo()
                ? (($leg = Subsheet::query()->where('delivery_order_id', $do->id)->first()) && $leg->task_type !== 'incoming_psi' ? $leg->transfer_code : null)
                : $csn?->transferCode?->code;

            // no trip chosen: the code's job without an empty job of the lorry beside it (client, 28 Dec 2026)
            if (filled($code) && ! $jobSheet?->isTransfer()) {
                $jobSheet = $jobSheet
                    ? app(TransferJobSheets::class)->forCode($jobSheet, (string) $code)
                    : app(TransferJobSheets::class)->forLorryCode($lorry, $date, $resolvedDriverId, $do->company_id, $isShared, (string) $code);
            }

            $jobSheet ??= $this->resolveJobSheet->forLorry($lorry, $date, $resolvedDriverId, $do->company_id, $isShared);

            $previousJobSheetId = $do->job_sheet_id;

            if ($previousJobSheetId && $previousJobSheetId !== $jobSheet->id) {
                JobSheetTask::query()
                    ->where('job_sheet_id', $previousJobSheetId)
                    ->where('delivery_order_id', $do->id)
                    ->delete();
            }

            $do->update([
                'job_sheet_id' => $jobSheet->id,
                'lorry_id' => $lorry->id,
                'driver_id' => $resolvedDriverId ?? $jobSheet->driver_id,
                'status' => DeliveryOrderStatus::Assigned,
            ]);

            JobSheetTask::query()->firstOrCreate(
                [
                    'job_sheet_id' => $jobSheet->id,
                    'delivery_order_id' => $do->id,
                ],
                [
                    'sequence' => (int) $jobSheet->tasks()->max('sequence') + 1,
                    'route_group' => $csn?->delivery_state,
                ]
            );

            if ($do->isSubDo()) {
                Subsheet::query()
                    ->where('delivery_order_id', $do->id)
                    ->update([
                        'job_sheet_id' => $jobSheet->id,
                        'sub_lorry_id' => $lorry->id,
                        'sub_driver_id' => $resolvedDriverId,
                    ]);
            }

            if ($csn && ! $do->isSubDo()) {
                $csn->update(['status' => CsnStatus::Assigned, 'assigned_at' => now()]);
            }

            return $do->fresh(['jobSheet', 'lorry', 'driver', 'consignmentNote']);
        });
    }
}
