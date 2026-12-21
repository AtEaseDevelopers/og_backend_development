<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\Models\CodHandIn;
use App\Http\Controllers\Controller;
use App\Support\CurrentCompany;
use App\Support\Permissions;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Symfony\Component\HttpFoundation\Response;

/**
 * COD Reconciliation PDF (client, via user 19 Dec 2026): the lorries of one hand-in session, each with its CSNs, what
 * they should bring, what was received and the Payment Voucher of a shortage.
 */
class CodHandInPdfController extends Controller
{
    public function __invoke(string $tenant, string $session): Response
    {
        abort_unless(Filament::auth()->user(), 403);
        abort_unless(Permissions::allows('billing.view'), 403);

        $handIns = CodHandIn::query()->withoutGlobalScopes()
            ->where('session_code', $session)
            ->with(['driver', 'paymentVoucher', 'receiver', 'company.branch', 'sourceBranch', 'payments.consignmentNote' => fn ($q) => $q->withoutGlobalScopes()->with(['fromLocation' => fn ($l) => $l->withTrashed(), 'toLocation' => fn ($l) => $l->withTrashed()]), 'payments.customer', 'payments.quotation.portalEnquiry'])
            ->orderBy('id')
            ->get();
        abort_if($handIns->isEmpty(), 404);

        $company = Filament::getTenant() ?? CurrentCompany::get();
        abort_if($company && (int) $handIns->first()->company_id !== (int) $company->getKey(), 404);

        return Pdf::loadView('pdf.cod-hand-in', [
            'handIns' => $handIns,
            'letterhead' => GoodsReturnPdfController::letterhead($handIns->first()),
        ])->setPaper('a4')->stream('COD-Reconciliation-'.$handIns->first()->created_at?->format('Ymd-His').'.pdf');
    }
}
