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
}
