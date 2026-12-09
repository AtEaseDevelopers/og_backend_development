<?php

namespace App\Filament\Resources\BranchResource\Pages;

use App\Filament\Resources\BranchResource;
use Filament\Resources\Pages\ViewRecord;

class ViewBranch extends ViewRecord
{
    // compact cards, each with its own Edit on the page (user, 10 Dec 2026)
    use \App\Filament\Concerns\EditsCardsInPlace;
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = BranchResource::class;
}
