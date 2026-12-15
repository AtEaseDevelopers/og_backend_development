<?php

namespace App\Filament\Resources\FleetVehicleResource\Pages;

use App\Filament\Resources\FleetVehicleResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditFleetVehicle extends EditRecord
{
    // its address opens the view page in edit mode: one layout to edit a record (client, 18 Dec 2026)
    use \App\Filament\Concerns\EditsOnViewPage;

    use \App\Filament\Concerns\FormActionsInHeader;

    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = FleetVehicleResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()->visible(fn ($record) => ! \App\Support\RecordUsage::isUsed($record))];
    }
}
