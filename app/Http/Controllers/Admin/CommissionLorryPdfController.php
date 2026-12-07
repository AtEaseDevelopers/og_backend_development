<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Commission\Models\CommissionBatch;
use App\Domains\Commission\Models\CommissionLineItem;
use App\Domains\MasterData\Models\Company;
use App\Support\CurrentCompany;
use App\Support\PdfPageNumbers;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * "Commission by lorry" of a commission batch as PDFs (client, 8 Dec 2026): one PDF per lorry, in the Purchase
 * Order's layout, for the lorries listed on the page - `?lorries=3,7` is what the page's filters show. One lorry
 * comes as its PDF; several come as a zip with a PDF each. Works before the POs are saved (the batch's lines).
 */
class CommissionLorryPdfController
{
    public function __invoke(Request $request, string $tenant, int|string $batch): Response
    {
        abort_unless(Filament::auth()->user(), 403);

        $record = CommissionBatch::query()->findOrFail($batch);
        $companyId = CurrentCompany::id();
        abort_if($companyId && (int) $record->company_id !== (int) $companyId, 404);

        $files = static::build($record, array_filter(array_map('intval', explode(',', (string) $request->query('lorries', '')))));
        abort_if($files === [], 404);

        if (count($files) === 1) {
            return response(reset($files), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.array_key_first($files).'"',
            ]);
        }

        $path = tempnam(sys_get_temp_dir(), 'cbl');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return response()->download($path, 'Commission-'.$record->month.'-'.count($files).'-lorries.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    /**
     * The PDFs of the batch, one per lorry (all its lorries when none is named).
     *
     * @param  list<int>  $lorryIds
     * @return array<string, string> file name => PDF
     */
    public static function build(CommissionBatch $batch, array $lorryIds = []): array
    {
        $lines = CommissionLineItem::query()
            ->whereIn('commission_slip_id', $batch->slips()->select('id'))
            ->where('is_hidden', false)
            ->whereNotNull('lorry_id')
            ->when($lorryIds !== [], fn ($q) => $q->whereIn('lorry_id', $lorryIds))
            ->with(['lorry.defaultDriver', 'driver', 'consignmentNote', 'deliveryOrder', 'slip.purchaseOrder'])
            ->orderBy('id')
            ->get();

        $company = ($batch->company_id ? Company::query()->find($batch->company_id) : null);
        $files = [];

        foreach ($lines->groupBy(fn (CommissionLineItem $line) => (int) $line->lorry_id) as $group) {
            /** @var Collection<int, CommissionLineItem> $group */
            $lorry = $group->first()->lorry;
            $driver = $lorry?->defaultDriver ?? $group->pluck('driver')->filter(fn ($d) => filled($d?->lorry_company))->first() ?? $group->first()->driver;
            $slip = $group->first()->slip;
            $plate = (string) ($lorry?->registration_no ?? 'Lorry');

            $pdf = Pdf::loadView('pdf.commission-po', [
                'companyName' => strtoupper($company?->name ?? 'O & G TRANSPORT'),
                'po' => [
                    'number' => $slip?->purchaseOrder?->po_number ?? $slip?->number ?? $batch->number,
                    'date' => ($batch->cutoff_date ? Carbon::parse($batch->cutoff_date) : $batch->created_at)?->format('d/m/Y'),
                    'supplier_code' => strtoupper(trim((string) ($driver?->lorry_company_code ?? ''))),
                    'supplier_name' => strtoupper((string) ($driver?->lorry_company ?: $driver?->name ?: '')),
                    'gst' => '',
                ],
                'sections' => collect([[
                    'lorry' => $plate,
                    'rows' => $group->map(fn (CommissionLineItem $line) => [
                        'job_no' => (string) ($line->consignmentNote?->number ?? $line->deliveryOrder?->number ?? '—'),
                        'job_date' => ($date = $line->consignmentNote?->issued_at ?? $line->deliveryOrder?->created_at ?? $line->created_at) ? Carbon::parse($date)->format('d/m/Y') : '',
                        'description' => (string) ($line->notes ?? ''),
                        'amount' => (float) $line->amount,
                    ])->values()->all(),
                    'subtotal' => round((float) $group->sum('amount'), 2),
                ]]),
                'total' => round((float) $group->sum('amount'), 2),
            ])->setPaper('a4');

            PdfPageNumbers::stamp($pdf);
            $files['Commission-'.$batch->month.'-'.preg_replace('/[^A-Za-z0-9]+/', '', $plate).'.pdf'] = $pdf->output();
        }

        return $files;
    }
}
