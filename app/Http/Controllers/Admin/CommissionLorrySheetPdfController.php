<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Commission\Models\CommissionBatch;
use App\Domains\Commission\Models\CommissionBatchCsn;
use App\Domains\Commission\Models\CommissionLineItem;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Lorry;
use App\Support\CurrentCompany;
use App\Support\PdfPageNumbers;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * A lorry's page of a commission batch on paper (client, 28 Dec 2026: printed for each lorry, for the directors to
 * read and write their adjustment): one row a job in the page's own columns, the saved commission, and an empty
 * Adjustment column to write in. Shown in the browser, not downloaded.
 */
class CommissionLorrySheetPdfController
{
    public function __invoke(string $tenant, int|string $batch, int|string $lorry): Response
    {
        abort_unless(Filament::auth()->user(), 403);

        $record = CommissionBatch::query()->findOrFail($batch);
        $companyId = CurrentCompany::id();
        abort_if($companyId && (int) $record->company_id !== (int) $companyId, 404);

        $data = static::data($record, (int) $lorry);
        abort_if($data['rows'] === [], 404);

        $pdf = Pdf::loadView('pdf.commission-lorry-sheet', $data)->setPaper('a4', 'landscape');
        PdfPageNumbers::stamp($pdf);

        return $pdf->stream('Commission-'.$record->month.'-'.preg_replace('/[^A-Za-z0-9]+/', '', $data['lorry']).'-jobs.pdf', ['Attachment' => false]);
    }

    /** @return array<string, mixed> */
    public static function data(CommissionBatch $batch, int $lorryId): array
    {
        $lines = CommissionLineItem::query()
            ->where('is_hidden', false)
            ->where('lorry_id', $lorryId)
            ->whereIn('commission_slip_id', $batch->slips()->select('id'))
            ->with(['driver:id,name', 'deliveryOrder:id,job_sheet_id,consignment_note_id', 'deliveryOrder.jobSheet:id,number,operating_date', 'consignmentNote', 'consignmentNote.lines'])
            ->get()
            ->sortBy(fn (CommissionLineItem $line) => ($line->deliveryOrder?->jobSheet?->operating_date?->format('Y-m-d') ?? '9999').'|'.($line->deliveryOrder?->jobSheet?->number ?? '').'|'.$line->id)
            ->values();

        $returned = CommissionBatchCsn::query()
            ->where('commission_batch_id', $batch->id)
            ->whereIn('consignment_note_id', $lines->pluck('consignment_note_id')->filter()->unique())
            ->whereNotNull('returned_at')
            ->pluck('returned_at', 'consignment_note_id');

        $sales = fn (Collection $group) => (float) $group->unique('consignment_note_id')->sum(fn ($line) => (float) ($line->consignmentNote?->amountBeforeTax() ?? 0));
        $expenses = fn (Collection $group) => (float) $group->unique('consignment_note_id')->sum(fn ($line) => (float) ($line->consignmentNote?->extraChargesTotal() ?? 0));
        $type = fn (Collection $group, string $name) => (float) $group->where('line_type', $name)->sum('amount');
        $system = fn (Collection $group) => (float) $group->sum(fn ($line) => (float) ($line->system_amount ?? $line->amount));

        $row = function (Collection $group) use ($sales, $expenses, $type, $system, $returned) {
            $sheet = $group->first()->deliveryOrder?->jobSheet;
            $csns = $group->pluck('consignment_note_id')->filter()->unique();

            return [
                'job' => (string) ($sheet?->number ?? 'No job'),
                'csns' => $csns->count(),
                'drivers' => $group->map(fn ($line) => $line->driver?->name ?? 'Driver removed')->unique()->implode(', '),
                'date' => ($sheet?->operating_date ?? $group->first()->consignmentNote?->issued_at)?->format('d/m/Y') ?? '',
                'amount' => $sales($group),
                'expenses' => $expenses($group),
                'pso' => $type($group, 'pso'),
                'psi' => $type($group, 'psi'),
                'cost' => $expenses($group) + $type($group, 'pso') + $type($group, 'psi'),
                'return' => $csns->isNotEmpty() && $csns->every(fn ($id) => isset($returned[$id])) ? 'Y' : 'N',
                'system' => $system($group),
                'commission' => (float) $group->sum('amount'),
            ];
        };

        $lorry = Lorry::query()->with('branch:id,name')->find($lorryId);

        return [
            'companyName' => strtoupper(($batch->company_id ? Company::query()->find($batch->company_id)?->name : null) ?? 'O & G TRANSPORT'),
            'batch' => $batch,
            'lorry' => (string) ($lorry?->registration_no ?? 'Lorry'),
            'branch' => (string) ($lorry?->branch?->name ?? ''),
            'drivers' => $lines->map(fn ($line) => $line->driver?->name)->filter()->unique()->implode(', '),
            'rows' => $lines->groupBy(fn ($line) => (int) ($line->deliveryOrder?->job_sheet_id ?? 0))->map($row)->values()->all(),
            'total' => $lines->isEmpty() ? [] : $row($lines),
            'csnCount' => $lines->pluck('consignment_note_id')->filter()->unique()->count(),
        ];
    }
}
