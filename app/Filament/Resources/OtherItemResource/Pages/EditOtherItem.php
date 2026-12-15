<?php

namespace App\Filament\Resources\OtherItemResource\Pages;

use App\Filament\Resources\OtherItemResource;
use Filament\Resources\Pages\EditRecord;

class EditOtherItem extends EditRecord
{
    // its address opens the view page in edit mode: one layout to edit a record (client, 18 Dec 2026)
    use \App\Filament\Concerns\EditsOnViewPage;

    use \App\Filament\Concerns\FormActionsInHeader;
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = OtherItemResource::class;

    protected function getRedirectUrl(): string
    {
        return OtherItemResource::getUrl('index');
    }
}
