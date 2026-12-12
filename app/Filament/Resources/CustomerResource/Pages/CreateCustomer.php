<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\CustomerResource\Pages\Concerns\CreatesCustomerPortalUser;
use App\Filament\Resources\CustomerResource\Pages\Concerns\SyncsCustomerFormData;
use Filament\Resources\Pages\CreateRecord;

class CreateCustomer extends CreateRecord
{
    use \App\Filament\Concerns\FormActionsInHeader;

    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    use CreatesCustomerPortalUser;
    use SyncsCustomerFormData;

    protected static string $resource = CustomerResource::class;

    /** The attention rows of the Account card, saved after the customer is. @var list<array<string, mixed>> */
    private array $picRows = [];

    // the same cards as the customer page in edit mode (user, 12 Dec 2026), not the wide one-panel form
    public function form(\Filament\Forms\Form $form): \Filament\Forms\Form
    {
        return \App\Filament\Resources\CustomerResource\Schemas\CustomerForm::createCards($form);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->picRows = array_values((array) ($data['pics'] ?? []));
        unset($data['pics']);

        if (blank($data['code'] ?? null)) {
            $data['code'] = \App\Filament\Resources\CustomerResource\Schemas\CustomerForm::generateDebtorCode($data['company_name'] ?? null);
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        CustomerResource::savePics($this->getRecord(), $this->picRows);
        $this->afterSave();
        $this->createPortalUser($this->getRecord());
    }
}
