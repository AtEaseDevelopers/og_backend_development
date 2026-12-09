<?php

namespace App\Filament\Resources\LeadResource\Pages;

use App\Filament\Resources\LeadResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own, read-only (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewLead extends ViewRecord
{
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\EditAction::make()];
    }
}
