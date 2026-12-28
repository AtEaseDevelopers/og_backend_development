<?php

namespace App\Domains\Dispatch\Actions;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\Dispatch\Models\JobSheetTask;
use App\Domains\Dispatch\Models\ProfitSharingTransaction;
use App\Domains\Dispatch\Models\Subsheet;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\TransferCode;
use App\Enums\DeliveryOrderStatus;
use App\Enums\DocumentType;
use App\Services\DocumentNumberingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Subsheets of a CSN: a record of its own under the CSN (type, transfer code), created with or without a lorry
 * (forCsn) and put on a lorry now or later together with CSNs (assignToLorry: the lorry's trip of the day, its own
 * delivery order and job sheet task, profit sharing). The CSN does not need a lorry first; its subsheet delivery
 * orders hang under its main delivery order once that exists (AssignCsnToLorry).
 */
class CreateSubsheet
{
    public function __construct(
        private DocumentNumberingService $numbering,
        private ResolveJobSheet $resolveJobSheet,
    ) {}

    /** A subsheet of a CSN's main delivery order on the given lorry (sub_lorry_id) at once (older callers). */
    public function execute(DeliveryOrder $parentDo, array $data): Subsheet
    {
        $parentDo->loadMissing(['jobSheet', 'consignmentNote']);

        if ($parentDo->isSubDo()) {
            throw new InvalidArgumentException('Subsheets must be created from the main delivery order.');
        }

        $subLorryId = $data['sub_lorry_id'] ?? null;
        if (! $subLorryId || ! $parentDo->consignmentNote) {
            throw new InvalidArgumentException('Assisting lorry is required for a subsheet.');
        }

        return DB::transaction(fn () => $this->assignToLorry(
            $this->forCsn($parentDo->consignmentNote, $data),
            Lorry::query()->findOrFail($subLorryId),
            $data + ['operating_date' => $parentDo->jobSheet?->operating_date?->toDateString()],
        ));
    }

    /**
     * A subsheet of the CSN without a lorry yet. Type: Subsheet (incoming_psi), Transfer (transfer, the default)
     * or Break bulk (break_bulk, set from the driver app).
     */
    /**
     * The subsheet number (user, 28 Oct 2026): the CSN number + the transfer code, e.g. JB-261000005A; a
     * second subsheet with the same code on the CSN is JB-261000005A-2. Without a code the running SS number.
     */
    protected function subsheetNumber(ConsignmentNote $csn, ?string $transferCode): string
    {
        return $this->numberFor($csn, $transferCode);
    }

    /** The number of a subsheet of this CSN and code; $except is the subsheet being renumbered (its code changed). */
    public function numberFor(ConsignmentNote $csn, ?string $transferCode, ?Subsheet $except = null): string
    {
        if ($transferCode === null || trim($transferCode) === '') {
            return $this->numbering->next($csn->sourceBranch, DocumentType::Subsheet);
        }

        $base = $csn->number.strtoupper(trim($transferCode));
        $number = $base;
        $n = 1;

        while (Subsheet::query()->where('number', $number)->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists()) {
            $number = $base.'-'.(++$n);
        }

        return $number;
    }

    /**
     * The subsheet a transfer code makes by itself (client, 8 Dec 2026; the tick "Auto create subsheet" on Master
     * Data -> Transfer Codes): a CSN with such a code, once on a lorry, gets one subsheet of that code without a
     * lorry - the code's staff assign it. Nothing when the code is not ticked or the CSN has one of that code already.
     */
    public function autoFor(ConsignmentNote $csn): ?Subsheet
    {
        $code = $csn->transfer_code_id ? TransferCode::query()->withoutGlobalScopes()->find($csn->transfer_code_id) : null;

        if (! $code || ! $code->auto_subsheet || $code->type === 'incoming' || $csn->subsheets()->where('transfer_code', $code->code)->exists()) {
            return null;
        }

        return $this->forCsn($csn, ['transfer_code' => $code->code, 'task_type' => 'transfer']);
    }

    public function forCsn(ConsignmentNote $csn, array $data): Subsheet
    {
        $csn->loadMissing(['deliveryOrder', 'sourceBranch']);
        $main = $csn->deliveryOrder;
        $transferCode = filled($data['transfer_code'] ?? null) ? (string) $data['transfer_code'] : null;

        $subsheet = Subsheet::query()->create([
            'number' => $this->subsheetNumber($csn, $transferCode),
            'consignment_note_id' => $csn->id,
            'transfer_code' => $transferCode,
            'task_type' => $this->taskType($data, $transferCode),
            'notes' => $data['notes'] ?? null,
            'main_driver_id' => $data['main_driver_id'] ?? $main?->driver_id,
            'main_lorry_id' => $data['main_lorry_id'] ?? $main?->lorry_id,
            'subcontractor_id' => $data['subcontractor_id'] ?? null,
            'segment_route' => $data['segment_route'] ?? null,
            'handover_status' => $data['handover_status'] ?? 'pending',
            'psi_amount' => (float) ($data['psi_amount'] ?? 0),
            'pso_amount' => (float) ($data['pso_amount'] ?? ($data['psi_amount'] ?? 0)),
        ]);

        // no job yet (client, 8 Dec 2026): a subsheet has its job once it is on a lorry (assignToLorry). It was put on
        // a waiting job of its code at once (client's BA, 3 Nov 2026)

        return $subsheet->fresh();
    }

    /**
     * Puts a subsheet on a lorry (driver: the lorry's default driver unless given): the lorry's open trip of the
     * day, the subsheet's own delivery order (under the CSN's main delivery order when it has one) and job sheet
     * task, and the profit sharing of the leg. A subsheet already on a lorry moves to this one (reassign) unless
     * its leg is delivered or cancelled. $data may change the type / transfer code on the way.
     */
    public function assignToLorry(Subsheet $subsheet, Lorry $lorry, array $data = [], ?JobSheet $target = null): Subsheet
    {
        if ($subsheet->delivery_order_id) {
            return $this->moveToLorry($subsheet, $lorry, $data);
        }

        // a leg waiting on a transfer job sheet: picking it up picks the whole sheet up (client's BA, 3 Nov 2026)
        if ($target === null && $subsheet->job_sheet_id && ($sheet = JobSheet::query()->find($subsheet->job_sheet_id)) && $sheet->isUnassigned()) {
            app(TransferJobSheets::class)->assign($sheet, $lorry, filled($data['sub_driver_id'] ?? null) ? (int) $data['sub_driver_id'] : null);

            return $subsheet->fresh();
        }

        if (! $lorry->is_active) {
            throw new InvalidArgumentException('Lorry '.$lorry->registration_no.' is not active.');
        }

        $csn = $subsheet->consignmentNote()->with(['deliveryOrder.jobSheet', 'sourceBranch'])->first();

        if (! $csn) {
            throw new InvalidArgumentException('Subsheet '.$subsheet->number.' has no CSN.');
        }

        $main = $csn->deliveryOrder;

        // a Pickup may go on the lorry that also delivers the CSN (user, 28 Nov 2026: one lorry often does both; it
        // was refused only when the CSN got its lorry first); a transfer leg still needs another lorry
        // (a leg on its transfer job sheet follows that sheet's lorry, which starts as the main lorry: user, 2 Dec 2026)
        if ($main && (int) $main->lorry_id === (int) $lorry->id && ($data['task_type'] ?? $subsheet->task_type) !== 'incoming_psi' && ! $target?->isTransfer()) {
            throw new InvalidArgumentException('Lorry '.$lorry->registration_no.' already carries CSN '.$csn->number.' (main lorry).');
        }

        return DB::transaction(function () use ($subsheet, $lorry, $data, $csn, $main, $target) {
            $lorry->loadMissing(['branch', 'defaultDriver']);
            $date = filled($data['operating_date'] ?? null)
                ? (string) $data['operating_date']
                : ($main?->jobSheet?->operating_date?->toDateString() ?? now()->toDateString());
            $driverId = ($data['sub_driver_id'] ?? null) ?: $lorry->default_driver_id;
            $isShared = (int) $csn->source_branch_id !== (int) $lorry->branch_id;

            if (array_key_exists('transfer_code', $data) || array_key_exists('task_type', $data)) {
                $transferCode = array_key_exists('transfer_code', $data) ? (filled($data['transfer_code']) ? (string) $data['transfer_code'] : null) : $subsheet->transfer_code;
                $subsheet->fill(['transfer_code' => $transferCode, 'task_type' => $this->taskType($data + ['task_type' => $subsheet->task_type], $transferCode)]);
            }

            // a Pickup's commission: the fixed amount entered when it is put on the lorry
            if (array_key_exists('psi_amount', $data)) {
                $subsheet->psi_amount = round((float) $data['psi_amount'], 2);
            }

            // on the transfer job sheet being picked up, else the lorry's own trip of the day
            // a subsheet with a transfer code: the job is made now, as this lorry's job of the code - KL0005J
            // (client, 8 Dec 2026: only once the subsheet is assigned); a pickup stays on the lorry's own job. No
            // empty job of the lorry is made beside the code's job (client, 28 Dec 2026)
            $jobSheet = $target ?? (
                $subsheet->task_type !== 'incoming_psi' && filled($subsheet->transfer_code)
                    ? app(TransferJobSheets::class)->forLorryCode($lorry, $date, $driverId, $lorry->company_id ?? $csn->company_id, $isShared, (string) $subsheet->transfer_code)
                    : $this->resolveJobSheet->forLorry($lorry, $date, $driverId, $lorry->company_id ?? $csn->company_id, $isShared)
            );

            $subDo = DeliveryOrder::query()->create([
                'number' => $this->numbering->next($csn->sourceBranch, DocumentType::Do),
                'company_id' => $csn->company_id,
                'consignment_note_id' => $csn->id,
                'source_branch_id' => $csn->source_branch_id,
                'job_sheet_id' => $jobSheet->id,
                'lorry_id' => $lorry->id,
                'driver_id' => $driverId ?? $jobSheet->driver_id,
                'status' => DeliveryOrderStatus::Assigned,
                'tracking_token' => Str::random(40),
                'parent_do_id' => $main?->id,
                'subsheet_id' => $subsheet->id,
            ]);

            JobSheetTask::query()->create([
                'job_sheet_id' => $jobSheet->id,
                'delivery_order_id' => $subDo->id,
                'sequence' => (int) $jobSheet->tasks()->max('sequence') + 1,
                'route_group' => $csn->delivery_state,
            ]);

            $psi = (float) ($data['psi_amount'] ?? $subsheet->psi_amount ?? 0);
            $pso = (float) ($data['pso_amount'] ?? $subsheet->pso_amount ?? $psi);
            $profit = null;

            if ($psi > 0 || $pso > 0 || $subsheet->task_type === 'incoming_psi') {
                $profit = ProfitSharingTransaction::query()->create([
                    'source_branch_id' => $csn->source_branch_id,
                    'delivery_order_id' => $subDo->id,
                    'consignment_note_id' => $csn->id,
                    'assisting_driver_id' => $driverId,
                    'main_driver_id' => $subsheet->main_driver_id ?? $main?->driver_id,
                    'psi_amount' => $psi,
                    'pso_amount' => $pso,
                    'status' => 'pending',
                ]);
            }

            $others = $csn->other_do_numbers ?? [];
            if (! in_array($subDo->number, $others, true)) {
                $others[] = $subDo->number;
                $csn->update(['other_do_numbers' => $others]);
            }

            $subsheet->fill([
                'job_sheet_id' => $jobSheet->id,
                'delivery_order_id' => $subDo->id,
                'sub_driver_id' => $driverId,
                'sub_lorry_id' => $lorry->id,
                'main_driver_id' => $subsheet->main_driver_id ?? $main?->driver_id,
                'main_lorry_id' => $subsheet->main_lorry_id ?? $main?->lorry_id,
                'psi_amount' => $psi,
                'pso_amount' => $pso,
                'profit_sharing_transaction_id' => $profit?->id,
            ])->save();

            return $subsheet->fresh();
        });
    }

    /**
     * Reassign: a subsheet already on a lorry moves to another one (its delivery order and job sheet task go to that
     * lorry's trip, the subsheet and its profit sharing take the new lorry / driver).
     */
    private function moveToLorry(Subsheet $subsheet, Lorry $lorry, array $data): Subsheet
    {
        $do = DeliveryOrder::query()->with('consignmentNote.deliveryOrder')->find($subsheet->delivery_order_id);

        if (! $do) {
            throw new InvalidArgumentException('Subsheet '.$subsheet->number.' has lost its delivery order.');
        }

        if ((int) $do->lorry_id === (int) $lorry->id) {
            throw new InvalidArgumentException('already on '.$lorry->registration_no);
        }

        $main = $do->consignmentNote?->deliveryOrder;

        if ($main && (int) $main->lorry_id === (int) $lorry->id && ($data['task_type'] ?? $subsheet->task_type) !== 'incoming_psi') {
            throw new InvalidArgumentException('Lorry '.$lorry->registration_no.' already carries CSN '.$do->consignmentNote->number.' (main lorry).');
        }

        return DB::transaction(function () use ($subsheet, $lorry, $data, $do) {
            if (array_key_exists('psi_amount', $data)) {
                $subsheet->update(['psi_amount' => round((float) $data['psi_amount'], 2)]);
            }

            if (array_key_exists('transfer_code', $data) || array_key_exists('task_type', $data)) {
                $transferCode = array_key_exists('transfer_code', $data) ? (filled($data['transfer_code']) ? (string) $data['transfer_code'] : null) : $subsheet->transfer_code;
                $subsheet->fill(['transfer_code' => $transferCode, 'task_type' => $this->taskType($data + ['task_type' => $subsheet->task_type], $transferCode)])->save();
            }

            // the delivery order, its job sheet task and the subsheet's lorry / driver (AssignDeliveryOrderToLorry
            // refuses a delivered or cancelled leg)
            $moved = app(AssignDeliveryOrderToLorry::class)->execute($do, $lorry, $data['operating_date'] ?? null, filled($data['sub_driver_id'] ?? null) ? (int) $data['sub_driver_id'] : null);

            ProfitSharingTransaction::query()
                ->where('delivery_order_id', $do->id)
                ->where('status', 'pending')
                ->update(['assisting_driver_id' => $moved->driver_id]);

            return $subsheet->fresh();
        });
    }

    /** The type asked for (Transfer when none); an older caller without one: Subsheet for an incoming transfer code. */
    private function taskType(array $data, ?string $transferCode): string
    {
        if (filled($data['task_type'] ?? null) && array_key_exists((string) $data['task_type'], Subsheet::TYPES)) {
            return (string) $data['task_type'];
        }

        $incoming = $transferCode && TransferCode::query()->where('code', $transferCode)->where('type', 'incoming')->exists();

        return $incoming ? 'incoming_psi' : 'transfer';
    }
}
