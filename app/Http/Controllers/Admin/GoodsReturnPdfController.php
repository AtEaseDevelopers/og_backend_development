<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\GoodsReturnSlip;
use App\Support\CurrentCompany;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\Response;

/** Goods returned to the customer (client, 6 Dec 2026): the Goods Return Slip to sign, and the Credit Note. */
class GoodsReturnPdfController
{
    public function slip(string $tenant, int|string $slip): Response
    {
        $record = GoodsReturnSlip::query()->with(['consignmentNote', 'customer.pics', 'company.branch', 'sourceBranch', 'creator'])->findOrFail($slip);
        $this->authorise($record);

        // on the invoice's layout (user, 10 Dec 2026): its letterhead, barcode and customer block; no amounts
        $document = static::slipDocument($record);
        $pdf = Pdf::loadView('pdf.invoice', ['document' => $document, 'meta' => $document['meta']])->setPaper('a4');
        \App\Support\PdfPageNumbers::stamp($pdf);

        return $pdf->stream($record->number.'.pdf');
    }

    /** @return array<string, mixed>  the invoice document's shape (documents.invoice), with `return_slip` set */
    public static function slipDocument(GoodsReturnSlip $record): array
    {
        $csn = $record->consignmentNote;
        $customer = $record->customer;
        $pic = $customer?->pics()->orderByDesc('is_default')->orderBy('id')->first(['name', 'phone']);
        $qty = fn ($value, ?string $uom): string => trim(\App\Domains\Billing\Actions\CreateGoodsReturnSlip::qty((float) $value).' '.$uom);

        return [
            'return_slip' => [
                'reason' => $record->reasonLabel(),
                'remarks' => $record->remarks,
                'collected_by' => $record->collected_by,
                'issued_by' => $record->creator?->name,
            ],
            'letterhead' => ['logo_src' => null] + static::letterhead($record),
            'meta' => [
                'number' => $record->number,
                'title' => 'GOODS RETURN SLIP',
                'invoice_date' => $record->return_date?->format('d/m/Y'),
                'account_no' => $customer?->code ?: '—',
                'extra' => [
                    'CSN no.' => $csn?->number,
                    'Customer DO no.' => $csn?->customer_do_number,
                    'Consignor' => $csn?->consignor_name,
                    'Consignee' => $csn?->consignee_name,
                ],
            ],
            'bill_to' => [
                'name' => $customer?->company_name ?: $csn?->customer_name ?: '—',
                'reg_no' => $customer?->brn,
                'address' => $customer?->fullAddress() ?: '—',
                'attention' => $customer?->attention ?: $pic?->name,
                'phone' => $customer?->phone ?: $pic?->phone,
                'email' => $customer?->email,
            ],
            'lines' => collect($record->items ?? [])->map(fn (array $item) => [
                'item' => (string) ($item['item_name'] ?? ''),
                'returned' => $qty($item['quantity'] ?? 0, $item['uom'] ?? null),
                'of' => $qty($item['of'] ?? 0, $item['uom'] ?? null),
            ])->values()->all(),
        ];
    }

    public function creditNote(string $tenant, int|string $creditNote): Response
    {
        $record = CreditNote::query()->with(['invoice', 'consignmentNote', 'goodsReturnSlip', 'customer', 'company.branch', 'sourceBranch'])->findOrFail($creditNote);
        $this->authorise($record);

        return Pdf::loadView('pdf.credit-note', [
            'note' => $record,
            // a Credit Note of a voided Other Invoice prints that invoice's number and date
            'invoice' => $record->invoice ?? ($record->other_invoice_id ? \App\Domains\Billing\Models\OtherInvoice::query()->withoutGlobalScopes()->find($record->other_invoice_id) : null),
            'csn' => $record->consignmentNote,
            'slip' => $record->goodsReturnSlip,
            'customer' => $record->customer,
            'letterhead' => static::letterhead($record),
        ])->setPaper('a4')->stream($record->number.'.pdf');
    }

    /** Signed in, and the document is of the company being worked in. */
    private function authorise(Model $record): void
    {
        $user = Filament::auth()->user();
        abort_unless($user, 403);

        $currentTenant = Filament::getTenant() ?? CurrentCompany::get();
        if ($currentTenant && $record->company_id && (int) $record->company_id !== (int) $currentTenant->getKey()) {
            abort(404);
        }

        if (method_exists($user, 'canAccessTenant') && $record->company) {
            abort_unless($user->canAccessTenant($record->company), 403);
        }
    }

    /** The company's details, as the invoice prints them. @return array<string, ?string> */
    public static function letterhead(Model $record): array
    {
        $company = $record->company;
        $branch = $record->sourceBranch ?: $company?->branch;

        return [
            'company_name' => $company?->name ?: $branch?->company_name ?: 'O&G Transport',
            'reg_no' => $company?->brn ?: $branch?->company_no,
            'address' => $company?->address ?: $branch?->address,
            'phone' => $company?->phone ?: $branch?->phone,
            'email' => $company?->email ?: $branch?->email,
            'sst_no' => $company?->tin ?: $branch?->sst_no,
        ];
    }
}
