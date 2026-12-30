<?php

namespace App\Filament\Resources\CommissionBatchResource\Pages\Concerns;

use App\Domains\Commission\Actions\SaveCommissionLines;
use App\Domains\Commission\Models\CommissionBatch;
use App\Domains\Commission\Models\CommissionLineItem;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The commission lines of a batch's lorry or job sheet page (user, 21 Oct 2026): one row per CSN leg and driver, its
 * amount editable by admin (per CSN); Save keeps the amounts and generates the drivers' POs.
 */
trait EditsCommissionLines
{
    /** Line id → RM, as entered. @var array<string, string> */
    public array $amounts = [];

    /** The lines ticked for the adjustment above the table (client, 8 Dec 2026). @var array<int, string> */
    public array $ticked = [];

    /** 'percent' or 'fixed' (RM). */
    public string $adjustType = 'percent';

    /** As entered; a minus takes off. */
    public string $adjustValue = '';

    abstract protected function linesQuery(): Builder;

    abstract public function getBatch(): CommissionBatch;

    /** @return Collection<int, CommissionLineItem> */
    public function lines(): Collection
    {
        return $this->linesQuery()
            ->with([
                'driver:id,name',
                'lorry:id,registration_no',
                'deliveryOrder:id,number,job_sheet_id,consignment_note_id,parent_do_id,subsheet_id',
                'deliveryOrder.jobSheet:id,number,operating_date,driver_id,lorry_id,kind,transfer_code,company_id',
                'consignmentNote:id,number,company_id,moved_to_company_id,customer_id,customer_name,consignee_name,do_number,customer_do_number,other_do_numbers,issued_at,total_amount,tax_amount,rounding_amount,from_location_id,to_location_id',
                'consignmentNote.lines:id,consignment_note_id,charge_type,line_total,item_name,quantity,uom',
                'consignmentNote.deliveryOrders:id,consignment_note_id,number',
                'consignmentNote.customer:id,company_name',
                'consignmentNote.fromLocation:id,name',
                'consignmentNote.toLocation:id,name',
            ])
            ->orderBy('delivery_order_id')
            ->get();
    }

    protected function fillAmounts(): void
    {
        $this->amounts = $this->lines()->mapWithKeys(fn (CommissionLineItem $line) => [(string) $line->id => number_format((float) $line->amount, 2, '.', '')])->all();
    }

    public function editable(): bool
    {
        return $this->getBatch()->status === 'draft';
    }

    public function save(): void
    {
        try {
            // Save keeps the amounts only (client, 28 Dec 2026); the PO is generated on the batch's page
            $slips = app(SaveCommissionLines::class)->execute($this->getBatch(), $this->amounts, false);
            $this->fillAmounts();

            Notification::make()
                ->title('Commission saved')
                ->body($slips->isNotEmpty()
                    ? $slips->map(fn ($slip) => ($slip->lorry?->registration_no ? 'lorry '.$slip->lorry->registration_no : ($slip->driver?->name ?? 'driver')).' RM '.number_format((float) $slip->final_amount, 2).' ('.$slip->driverBreakdownText().')')->implode('; ')
                    : 'No CSN line to save.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /**
     * The adjustment above the table (client, 30 Dec 2026): on the ticked jobs of the lorry's page, or on the job of
     * the job's page ($wholePage). A percentage is what comes OFF the job's Lorry Income - "25" leaves 75% of it as
     * the job's cost; a fixed RM amount is the job's cost itself. Applying again replaces it. The cost is shared over
     * the job's lines (setJobAmount) and kept by Save. It was a % or RM added to the system's commission (8 Dec 2026).
     */
    public function applyAdjustment(bool $wholePage = false): void
    {
        if (! $this->editable()) {
            return;
        }

        if (! is_numeric($this->adjustValue) || (float) $this->adjustValue < 0 || ($this->adjustType !== 'fixed' && (float) $this->adjustValue > 100)) {
            Notification::make()->title($this->adjustType === 'fixed' ? 'Key in the amount, RM 0 or more.' : 'Key in the %, from 0 to 100.')->warning()->send();

            return;
        }

        $value = (float) $this->adjustValue;
        $ticked = array_map('strval', $this->ticked);
        $all = $this->lines();
        $jobOf = fn (CommissionLineItem $line): int => (int) ($line->deliveryOrder?->job_sheet_id ?? 0);
        $jobs = $all->groupBy($jobOf)
            ->filter(fn (Collection $group) => $wholePage || $group->contains(fn (CommissionLineItem $line) => in_array((string) $line->id, $ticked, true)));

        if ($jobs->isEmpty()) {
            Notification::make()->title('Tick the jobs to adjust first.')->warning()->send();

            return;
        }

        foreach ($jobs as $group) {
            $figures = \App\Support\CommissionJobFigures::of($group, fn (CommissionLineItem $line) => $this->enteredAmount($line));
            $this->setJobAmount($group->pluck('id')->all(), \App\Support\CommissionJobFigures::adjusted($figures, $this->adjustType, $value));
        }

        $this->ticked = [];
        Notification::make()->title($jobs->count().' job(s) adjusted. Save to keep.')->success()->send();
    }

    /**
     * A job's commission typed on the lorry page (client, 23 Dec 2026: one row per job): shared over the job's lines
     * by what each has now (else by the system amount, else evenly). Kept by Save, as an amount typed per CSN.
     *
     * @param  array<int, string|int>  $lineIds
     */
    public function setJobAmount(array $lineIds, mixed $amount): void
    {
        if (! $this->editable()) {
            return;
        }

        if (! is_numeric($amount) || (float) $amount < 0) {
            Notification::make()->title('Enter a commission of RM 0 or more.')->warning()->send();

            return;
        }

        $wanted = array_map('strval', $lineIds);
        $lines = $this->lines()->filter(fn (CommissionLineItem $line) => in_array((string) $line->id, $wanted, true))->values();
        $weights = $lines->map(fn (CommissionLineItem $line) => $this->enteredAmount($line));
        $weights = $weights->sum() > 0 ? $weights : $lines->map(fn (CommissionLineItem $line) => (float) $line->system_amount);
        $weights = $weights->sum() > 0 ? $weights : $lines->map(fn () => 1.0);
        $total = $left = round((float) $amount, 2);

        foreach ($lines as $n => $line) {
            $part = $n === $lines->count() - 1 ? $left : round($total * $weights[$n] / $weights->sum(), 2);
            $this->amounts[(string) $line->id] = number_format(max(0, $part), 2, '.', '');
            $left = round($left - $part, 2);
        }
    }

    /** The amount now entered for a line (RM), for the totals. */
    public function enteredAmount(CommissionLineItem $line): float
    {
        $value = $this->amounts[(string) $line->id] ?? null;

        return is_numeric($value) ? round((float) $value, 2) : (float) $line->amount;
    }
}
