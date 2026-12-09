<?php

namespace App\Filament\Resources\TransferCodeResource\Pages;

use App\Filament\Resources\TransferCodeResource;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewTransferCode extends ViewRecord
{
    // compact cards, each with its own Edit on the page (user, 10 Dec 2026: no edit window over the view page)
    use \App\Filament\Concerns\EditsCardsInPlace;
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = TransferCodeResource::class;
}
