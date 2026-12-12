<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\Filament\Resources\DriverResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own, read-only (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewDriver extends ViewRecord
{
    // the cards of the record, one Edit at the top that edits them all on this page, as the customer's (user, 12 Dec
    // 2026: Edit opened the edit page)
    use \App\Filament\Concerns\EditsCardsInPlace;
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = DriverResource::class;

    /** The driver's app login email, as the Edit page shows it. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['login_email'] = \App\Models\User::query()->where('driver_id', $this->getRecord()->id)->value('email');

        return $data;
    }

    /** Saved as the edit page saves: then the driver's lorry and app login follow. */
    protected function saveCards(array $data): void
    {
        $this->getRecord()->update($data);
        $this->form->model($this->getRecord())->saveRelationships();

        $driver = $this->getRecord();
        DriverResource::syncLorry($driver);
        DriverResource::syncLogin($driver, $this->data['login_email'] ?? null, $this->data['login_password'] ?? null);
    }
}
