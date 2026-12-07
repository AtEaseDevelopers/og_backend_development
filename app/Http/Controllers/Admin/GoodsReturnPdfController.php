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
        $record = GoodsReturnSlip::query()->with(['consignmentNote', 'customer', 'company.branch', 'sourceBranch', 'creator'])->findOrFail($slip);
        $this->authorise($record);

        return Pdf::loadView('pdf.goods-return-slip', [
            'slip' => $record,
            'csn' => $record->consignmentNote,
            'customer' => $record->customer,
            'letterhead' => static::letterhead($record),
        ])->setPaper('a4')->stream($record->number.'.pdf');
    }

    public function creditNote(string $tenant, int|string $creditNote): Response
    {
        $record = CreditNote::query()->with(['invoice', 'consignmentNote', 'goodsReturnSlip', 'customer', 'company.branch', 'sourceBranch'])->findOrFail($creditNote);
        $this->authorise($record);

        return Pdf::loadView('pdf.credit-note', [
            'note' => $record,
            'invoice' => $record->invoice,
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
