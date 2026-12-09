<?php

namespace App\Filament\Resources\DropOffMinChargeResource\Pages;

use App\Filament\Resources\DropOffMinChargeResource;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own, read-only (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewDropOffMinCharge extends ViewRecord
{
    // compact cards, each with its own Edit on the page (user, 10 Dec 2026)
    use \App\Filament\Concerns\EditsCardsInPlace;
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = DropOffMinChargeResource::class;
}
