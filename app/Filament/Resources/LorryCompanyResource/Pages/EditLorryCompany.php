<?php

namespace App\Filament\Resources\LorryCompanyResource\Pages;

use App\Filament\Resources\LorryCompanyResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditLorryCompany extends EditRecord
{
    // its address opens the view page in edit mode: one layout to edit a record (client, 18 Dec 2026)
    use \App\Filament\Concerns\EditsOnViewPage;

    use \App\Filament\Concerns\FormActionsInHeader;

    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = LorryCompanyResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()->visible(fn ($record) => ! \App\Support\RecordUsage::isUsed($record))];
    }
}
