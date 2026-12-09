<?php

namespace App\Filament\Resources\SaLocationResource\Pages;

use App\Filament\Resources\SaLocationResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own, read-only (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewSaLocation extends ViewRecord
{
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = SaLocationResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\EditAction::make()];
    }
}
