<?php

namespace App\Filament\Resources\DropOffMinChargeResource\Pages;

use App\Filament\Resources\DropOffMinChargeResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use App\Filament\Concerns\HasExcelColumnFilters;

class ListDropOffMinCharges extends ListRecords
{
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    use HasExcelColumnFilters;

    protected static string $resource = DropOffMinChargeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // the company's default pick-up minimum (user, 10 Dec 2026): the RM 250 a quotation starts with
            Actions\Action::make('pickupMinimum')
                ->label(fn (): string => 'Pick-up minimum: RM '.number_format(\App\Support\QuoteExtraCharges::companyPickupMinimum(), 2))
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->visible(fn (): bool => \App\Support\CurrentCompany::branch() !== null && \App\Support\Permissions::can(DropOffMinChargeResource::class, 'edit'))
                ->modalHeading('Default pick-up minimum')
                ->modalDescription('The pick-up minimum a new quotation starts with. A price row with its own pick-up minimum keeps its own.')
                ->modalWidth('md')
                ->fillForm(fn (): array => ['pickup_min_charge' => number_format(\App\Support\QuoteExtraCharges::companyPickupMinimum(), 2, '.', '')])
                ->form([
                    \Filament\Forms\Components\TextInput::make('pickup_min_charge')->label('Pick-up minimum')->numeric()->minValue(0.01)->prefix('RM')->required(),
                ])
                ->action(function (array $data): void {
                    \App\Support\CurrentCompany::branch()?->forceFill(['pickup_min_charge' => round((float) $data['pickup_min_charge'], 2)])->save();
                    \Filament\Notifications\Notification::make()->title('Pick-up minimum saved')->success()->send();
                }),
            Actions\CreateAction::make(),
        ];
    }
}
