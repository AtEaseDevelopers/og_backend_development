<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\Dispatch\Models\Subsheet;
use App\Domains\MasterData\Models\Company;
use App\Support\CurrentCompany;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Job Sheet print in the client's layout (user, 27 Oct 2026, from their "JUK 9293 Job Sheet" examples): one
 * job sheet (a lorry's day) printed as one document per job sheet code — "Self" (the lorry's own deliveries, Job No.
 * as is) and one per transfer code of its subsheets (Job No. + the code, e.g. 0443O own collection, 0443J transfer
 * to a small lorry) — each with No. | CSM No. | Bill No. | From | To | Consignor | Consignee | Qty U/M | Advance
 * Taken rows, the totals and a signature line. Every document is a page of the PDF.
 */
class JobSheetPdfController
{
    /**
     * The amount the driver collects for a CSN, null when none: a COD CSN's total less what is paid already (0.00
     * when it was paid at the counter, so the driver does not ask again); else the total of an 'Advance taken' CSN.
     */
    public static function toCollect(?ConsignmentNote $csn): ?float
    {
        if (! $csn) {
            return null;
        }

        $cod = $csn->order_type === \App\Enums\OrderType::Cod || $csn->billing_type === \App\Enums\CsnBillingType::Cod;

        if (! $cod) {
            return $csn->advance_taken ? (float) $csn->total_amount : null;
        }

        if (in_array($csn->payment_status, [\App\Enums\PaymentStatus::CodCollected, \App\Enums\PaymentStatus::CodReconciled, \App\Enums\PaymentStatus::Paid], true)) {
            return 0.0;
        }

        $paid = (float) \App\Domains\Billing\Models\Payment::query()->where('consignment_note_id', $csn->id)->where('status', 'completed')->sum('amount');

        // paid on the order before the CSN existed (its Proforma): counted when the order has this CSN only
        if ($csn->quotation_id && ConsignmentNote::query()->where('quotation_id', $csn->quotation_id)->count() === 1) {
            $paid = max($paid, (float) \Illuminate\Support\Facades\DB::table('quotations')->where('id', $csn->quotation_id)->value('paid_amount'));
        }

        return round(max(0.0, (float) $csn->total_amount - $paid), 2);
    }

    public function __invoke(string $tenant, int|string $jobSheet): Response
    {
        abort_unless(Filament::auth()->user(), 403);
        $companyId = CurrentCompany::id();

        // several jobs ticked on the list (client, 26 Nov 2026): ?ids=1,2 - one PDF, each job after the other
        $ids = collect(explode(',', (string) request()->query('ids')))->map(fn ($id) => (int) $id)->filter()->unique()->take(100);

        if ($ids->isNotEmpty()) {
            $sheets = JobSheet::query()->whereIn('id', $ids)->orderBy('operating_date')->orderBy('id')->get();
            abort_if($sheets->isEmpty() || $sheets->contains(fn (JobSheet $s) => $companyId && (int) $s->company_id !== (int) $companyId), 404);

            $merged = new \setasign\Fpdi\Fpdi;
            $merged->SetAutoPageBreak(false);

            foreach ($sheets as $one) {
                $pages = $merged->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString(static::build($one)->output()));

                for ($page = 1; $page <= $pages; $page++) {
                    $template = $merged->importPage($page);
                    $size = $merged->getTemplateSize($template);
                    $merged->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $merged->useTemplate($template);
                }
            }

            return response($merged->Output('S'), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="jobs-'.$sheets->count().'.pdf"']);
        }

        $sheet = JobSheet::query()->findOrFail($jobSheet);
        abort_if($companyId && (int) $sheet->company_id !== (int) $companyId, 404);

        return static::build($sheet)->stream($sheet->number.'.pdf');
    }

    /** One job as a PDF with its page numbers. */
    public static function build(JobSheet $sheet): \Barryvdh\DomPDF\PDF
    {
        $sheet->loadMissing(['lorry.defaultDriver', 'driver', 'operatingBranch', 'deliveryOrders']);

        $dos = $sheet->deliveryOrders->sortBy('id')->values();
        $subsheets = Subsheet::query()->whereIn('id', $dos->pluck('subsheet_id')->filter()->all())->get()->keyBy('id');

        // a transfer job sheet not picked up yet (client's BA, 3 Nov 2026) has its legs but no delivery orders: print them
        if ($sheet->isTransfer() && $dos->isEmpty()) {
            $waiting = $sheet->subsheets()->get();
            $subsheets = $waiting->keyBy('id');
            $dos = $waiting->map(fn (Subsheet $subsheet) => (object) ['id' => $subsheet->id, 'number' => $subsheet->number, 'subsheet_id' => $subsheet->id, 'consignment_note_id' => $subsheet->consignment_note_id])->values();
        }

        // a pickup without a commission amount for its driver is not printed (client, 8 Dec 2026)
        $dos = $dos->reject(fn ($do) => $do->subsheet_id && ($subsheets[$do->subsheet_id] ?? null)?->isPickupWithoutCommission())->values();

        $csns = ConsignmentNote::query()
            ->with(['fromLocation:id,name', 'toLocation:id,name', 'lines'])
            ->whereIn('id', $dos->pluck('consignment_note_id')->filter()->all())
            ->get()
            ->keyBy('id');

        // the documents: Self (no code) first, then one per transfer code, in code order
        $groups = $dos
            ->groupBy(fn ($do) => $do->subsheet_id ? strtoupper((string) ($subsheets[$do->subsheet_id]?->transfer_code ?? '')) : '')
            ->sortKeys()
            ->map(function ($group, string $code) use ($csns, $subsheets) {
                $rows = $group->map(function ($do, int $i) use ($csns, $subsheets) {
                    $csn = $csns[$do->consignment_note_id] ?? null;
                    $qty = $csn ? (float) $csn->lines->sum('quantity') : 0.0;
                    $units = $csn ? $csn->lines->pluck('uom')->filter()->unique()->implode('/') : '';

                    return [
                        'csn' => (string) ($csn?->number ?? $do->number),
                        'bill' => (string) ($csn?->invoice_number ?? ''),
                        'from' => (string) ($csn?->fromLocation?->name ?? ''),
                        'to' => (string) ($csn?->toLocation?->name ?? ''),
                        'consignor' => (string) ($csn?->consignor_name ?? $csn?->customer_name ?? ''),
                        'consignee' => (string) ($csn?->consignee_name ?? ''),
                        'qty' => $qty,
                        'uom' => $units,
                        // the amount the driver collects on the way: what a COD CSN still owes (client, 23 Nov 2026 -
                        // it printed blank), or the total of a CSN marked 'Advance taken'
                        'advance' => static::toCollect($csn),
                        'note' => $do->subsheet_id ? (string) ($subsheets[$do->subsheet_id]?->notes ?? '') : '',
                    ];
                })->values();

                return [
                    'code' => $code,
                    'title' => $code === '' ? 'Self' : $code,
                    'rows' => $rows->all(),
                    'qty_total' => round((float) $rows->sum('qty'), 2),
                    'advance_total' => round((float) $rows->sum('advance'), 2),
                ];
            })
            ->values();

        $driver = $sheet->driver ?? $sheet->lorry?->defaultDriver;
        $company = ($sheet->company_id ? Company::query()->find($sheet->company_id) : null) ?? $sheet->operatingBranch?->defaultCompany();

        $pdf = Pdf::loadView('pdf.job-sheet', [
            'companyName' => strtoupper($company?->name ?? $sheet->operatingBranch?->company_name ?? 'O & G TRANSPORT'),
            'letterhead' => static::letterhead($sheet, $company),
            'sheet' => [
                'number' => $sheet->number,
                'date' => $sheet->operating_date?->format('d/m/Y'),
                // as kept on the job (a hard record: a later change in Master Data does not reach it)
                'lorry' => (string) ($sheet->lorry_no ?? $sheet->lorry?->registration_no ?? ''),
                'type' => (string) ($sheet->lorry_type ?? $sheet->lorry?->type ?? ''),
                'lorry_company' => strtoupper((string) ($driver?->lorry_company ?? '')),
                'driver' => strtoupper((string) ($sheet->driver_name ?? $driver?->name ?? '')),
                'driver_tel' => (string) ($sheet->driver_phone ?? $driver?->phone ?? ''),
                'attendant' => strtoupper((string) ($sheet->attendant_name ?? '')),
                'attendant_tel' => (string) ($sheet->attendant_phone ?? ''),
                'branch' => (string) ($sheet->operatingBranch?->code ?? ''),
            ],
            'printedAt' => now()->format('d/m/Y').' Time: '.now()->format('H:i'),
            'groups' => $groups->isEmpty() ? collect([['code' => '', 'title' => 'Self', 'rows' => [], 'qty_total' => 0.0, 'advance_total' => 0.0]]) : $groups,
        ])->setPaper('a4'); // portrait (client, 13 Nov 2026)

        return \App\Support\PdfPageNumbers::stamp($pdf); // Page X of Y bottom right (client, 5 Nov 2026)
    }

    /**
     * The letterhead of the job's branch (user, 10 Dec 2026; Master Data -> Branches -> Letterhead), for the Job Sheet
     * only: the branch with the job's Branch code (KL, JB ...) in the job's company, else the branch most of the
     * job's CSNs belong to. Null = none keyed in, the company name prints as before.
     *
     * @return list<string>|null
     */
    public static function letterhead(\App\Domains\Dispatch\Models\JobSheet $sheet, $company): ?array
    {
        $branches = \App\Domains\MasterData\Models\SaLocation::query()->withoutGlobalScopes()
            ->whereNotNull('letterhead')->where('letterhead', '!=', '')
            ->when($company?->id ?? $sheet->company_id, fn ($q, $id) => $q->where('company_id', $id))
            ->orderBy('id')->get();

        if ($branches->isEmpty()) {
            return null;
        }

        $code = strtoupper((string) ($sheet->operatingBranch?->code ?? ''));
        $branch = $branches->first(fn ($b) => $code !== '' && in_array($code, [strtoupper((string) $b->code), strtoupper((string) $b->csn_prefix)], true));

        if (! $branch) {
            $ids = \App\Domains\Consignment\Models\ConsignmentNote::query()->withoutGlobalScopes()
                ->whereIn('id', $sheet->deliveryOrders()->pluck('consignment_note_id')->filter())
                ->whereNotNull('sa_location_id')->pluck('sa_location_id')->countBy()->sortDesc()->keys();
            $branch = $ids->map(fn ($id) => $branches->firstWhere('id', $id))->filter()->first();
        }

        $lines = $branch ? array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $branch->letterhead)), 'strlen')) : [];

        return $lines !== [] ? $lines : null;
    }
}
