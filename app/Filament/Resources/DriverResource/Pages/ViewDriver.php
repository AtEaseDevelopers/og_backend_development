<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\Filament\Resources\DriverResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own, read-only (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewDriver extends ViewRecord
{
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = DriverResource::class;

    /** The driver's app login email, as the Edit page shows it. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['login_email'] = \App\Models\User::query()->where('driver_id', $this->getRecord()->id)->value('email');

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [Actions\EditAction::make()];
    }
}
