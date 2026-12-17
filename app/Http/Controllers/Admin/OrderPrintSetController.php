<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Quotation\Models\Quotation;
use App\Support\CurrentCompany;
use App\Support\OrderPrintSet;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The documents of an order in one PDF to print at the counter (client, 23 Nov 2026) - see OrderPrintSet. */
class OrderPrintSetController
{
    public function __invoke(Request $request, string $tenant): Response
    {
        $user = Filament::auth()->user();
        abort_unless($user, 403);
        abort_unless(OrderPrintSet::available(), 404);

        // ?csns=1,2: those CSNs, each once (Bulk order processing, client 26 Nov 2026)
        if (filled($request->query('csns'))) {
            return $this->csns($request, $user);
        }

        $ids = collect(explode(',', (string) $request->query('records')))->map(fn (string $id) => (int) $id)->filter()->unique()->take(50);
        abort_if($ids->isEmpty(), 404);

        $records = Quotation::query()->whereIn('id', $ids)->orderBy('id')->get();
        abort_if($records->isEmpty(), 404);

        $currentTenant = Filament::getTenant() ?? CurrentCompany::get();

        foreach ($records as $record) {
            if ($currentTenant && (int) $record->company_id !== (int) $currentTenant->getKey()) {
                abort(404);
            }

            if (method_exists($user, 'canAccessTenant') && $record->company) {
                abort_unless($user->canAccessTenant($record->company), 403);
            }
        }

        $documents = OrderPrintSet::documents($records);
        abort_if($documents === [], 404);

        $name = ($records->first()->orderNumber() ?: 'order').'-documents.pdf';

        return response(OrderPrintSet::pdf($documents), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $name).'"',
        ]);
    }

    private function csns(Request $request, $user): Response
    {
        $ids = collect(explode(',', (string) $request->query('csns')))->map(fn (string $id) => (int) $id)->filter()->unique()->take(200);
        $csns = \App\Domains\Consignment\Models\ConsignmentNote::query()->whereIn('id', $ids)->orderBy('id')->get();
        abort_if($csns->isEmpty(), 404);

        $currentTenant = Filament::getTenant() ?? CurrentCompany::get();

        foreach ($csns as $csn) {
            if ($currentTenant && (int) $csn->company_id !== (int) $currentTenant->getKey()) {
                abort(404);
            }

            if (method_exists($user, 'canAccessTenant') && $csn->company) {
                abort_unless($user->canAccessTenant($csn->company), 403);
            }
        }

        // the counter's set for each CSN (client, 17 Dec 2026: Bulk order processing printed the CSN only):
        // Cash = Cash Bill (customer) + CSN (office) · COD = Proforma Invoice (customer) + CSN (office) · Credit / Term =
        // the CSN twice (customer, office)
        $documents = OrderPrintSet::documentsOfCsns($csns);
        $name = 'CSN-'.$csns->first()->number.($csns->count() > 1 ? '-and-'.($csns->count() - 1).'-more' : '').'.pdf';

        return response(OrderPrintSet::pdf($documents), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $name).'"',
        ]);
    }
}
