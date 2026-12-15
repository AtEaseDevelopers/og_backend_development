<?php

namespace App\Filament\Resources\UomResource\Pages;

use App\Filament\Resources\UomResource;
use App\Support\UomPriceRows;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditUom extends EditRecord
{
    // its address opens the view page in edit mode: one layout to edit a record (client, 18 Dec 2026)
    use \App\Filament\Concerns\EditsOnViewPage;

    use \App\Filament\Concerns\FormActionsInHeader;

    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = UomResource::class;

    /** The default price rows from the form, saved after the product. */
    protected array $priceRows = [];

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make()->visible(fn ($record) => ! \App\Support\RecordUsage::isUsed($record)),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['price_rows'] = UomPriceRows::fromTiers(
            $this->getRecord()->rateTiers()->whereNull('customer_code')->with('location:id,name')->get()
        );

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->priceRows = array_values($data['price_rows'] ?? []);
        unset($data['price_rows']);

        return static::getResource()::productData($data);
    }

    protected function afterSave(): void
    {
        UomPriceRows::sync($this->getRecord(), $this->priceRows);
        static::getResource()::productSaved($this->getRecord());
    }
}
