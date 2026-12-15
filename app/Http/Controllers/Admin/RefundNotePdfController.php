<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\Models\RefundNote;
use App\Http\Controllers\Controller;
use App\Support\CurrentCompany;
use App\Support\Permissions;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Symfony\Component\HttpFoundation\Response;

/** The Refund Note as a PDF, to view and to print again from Billing -> Refund Notes (client, 18 Dec 2026). */
class RefundNotePdfController extends Controller
{
    public function __invoke(string $tenant, int|string $refundNote): Response
    {
        abort_unless(Filament::auth()->user(), 403);
        abort_unless(Permissions::allows('billing.view'), 403);

        $note = RefundNote::query()
            ->with(['company.branch', 'sourceBranch', 'customer', 'quotation', 'invoice', 'payment', 'creator'])
            ->findOrFail($refundNote);

        $company = Filament::getTenant() ?? CurrentCompany::get();
        abort_if($company && $note->company_id && (int) $note->company_id !== (int) $company->getKey(), 404);

        return Pdf::loadView('pdf.refund-note', [
            'note' => $note,
            'letterhead' => GoodsReturnPdfController::letterhead($note),
        ])->setPaper('a4')->stream($note->number.'.pdf');
    }
}
