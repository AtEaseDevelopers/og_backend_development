<?php

namespace App\Filament\Resources\LorryCompanyResource\Pages;

use App\Filament\Resources\LorryCompanyResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own, read-only (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewLorryCompany extends ViewRecord
{
    // the cards of the record, one Edit at the top that edits them all on this page, as the customer's (user, 12 Dec
    // 2026: Edit opened the edit page)
    use \App\Filament\Concerns\EditsCardsInPlace;
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = LorryCompanyResource::class;

}
