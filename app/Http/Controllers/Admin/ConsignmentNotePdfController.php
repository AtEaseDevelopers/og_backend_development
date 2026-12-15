<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Support\CsnDocumentData;
use App\Support\CurrentCompany;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Symfony\Component\HttpFoundation\Response;

class ConsignmentNotePdfController
{
    public function __invoke(string $tenant, int|string $consignmentNote): Response
    {
        $user = Filament::auth()->user();
        abort_unless($user, 403);

        $record = ConsignmentNote::query()->findOrFail($consignmentNote);

        $currentTenant = Filament::getTenant() ?? CurrentCompany::get();
        // a CSN transferred to this company (Company transfer) is in its list and on its view page: its PDF opens too
        $movedHere = $currentTenant && $record->moved_to_company_id !== null
            && (int) $record->moved_to_company_id === (int) $currentTenant->getKey();

        if ($currentTenant && ! $movedHere && (int) $record->company_id !== (int) $currentTenant->getKey()) {
            abort(404);
        }

        $company = $movedHere ? $currentTenant : $record->company;

        if (method_exists($user, 'canAccessTenant') && $company) {
            abort_unless($user->canAccessTenant($company), 403);
        }

        $filename = ($record->number ?: 'consignment-note').'.pdf';

        // two layouts (client, 6 Nov 2026): the consignees at the bottom, or beside the consignor (?layout=side)
        // every CSN PDF names its copy (client, 18 Dec 2026): Cash / COD one page 'OFFICE USE'; Credit / Term two
        // copies, page 1 'CUSTOMER USE' and page 2 'OFFICE USE' (OrderPrintSet::csnCopies)
        return response(\App\Support\OrderPrintSet::csnPdf($record, request()->query('layout') === 'side' ? 'side' : 'stack'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename).'"',
        ]);
    }

    /** The CSN as a PDF with its page numbers (also a page of the order's print set). */
    public static function build(ConsignmentNote $record, string $layout = 'stack', ?string $copyLabel = null): \Barryvdh\DomPDF\PDF
    {
        $document = app(CsnDocumentData::class)->fromConsignmentNote($record);
        $document['layout'] = $layout;
        // which copy this print is (the counter's print set): shown above the barcode
        $document['copyLabel'] = $copyLabel;

        $pdf = Pdf::loadView('pdf.consignment-note', [
            'document' => $document,
            'meta' => $document['meta'],
        ])->setPaper('a4');

        return \App\Support\PdfPageNumbers::stamp($pdf); // Page X of Y bottom right (client, 5 Nov 2026)
    }
}
