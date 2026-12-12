<?php

namespace App\Filament\Resources\VehicleMaintenanceResource\Pages;

use App\Filament\Pages\MasterDataHub;
use App\Filament\Resources\VehicleMaintenanceResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/**
 * A lorry's maintenance records on a page of their own, as the other Master Data pages (user, 12 Dec 2026; they were a
 * window): read as the table by type; Edit at the top right turns the page into the records' form, with Cancel and
 * Save in its place.
 */
class ViewVehicleMaintenance extends ViewRecord
{
    protected static string $resource = VehicleMaintenanceResource::class;

    public bool $editing = false;

    public function getTitle(): string
    {
        return 'Maintenance · '.$this->getRecord()->registration_no;
    }

    public function getBreadcrumbs(): array
    {
        return [
            MasterDataHub::getUrl() => 'Master Data',
            static::getResource()::getUrl() => 'Vehicle Maintenance',
            $this->getRecord()->registration_no,
        ];
    }

    /** Read: the records' table (the infolist). Editing: the form. */
    protected function hasInfolist(): bool
    {
        return ! $this->editing;
    }

    protected function getForms(): array
    {
        return [
            'form' => $this->form(static::getResource()::form(
                $this->makeForm()
                    ->operation('edit')
                    ->model($this->getRecord())
                    ->statePath($this->getFormStatePath())
                    ->columns(2),
            )),
        ];
    }

    public function startEditing(): void
    {
        abort_unless(static::getResource()::canEdit($this->getRecord()), 403);

        $this->editing = true;
        $this->fillForm();
    }

    public function saveEditing(): void
    {
        abort_unless($this->editing && static::getResource()::canEdit($this->getRecord()), 403);

        $this->form->getState();
        $this->form->model($this->getRecord())->saveRelationships();

        $this->editing = false;
        $this->record = $this->getRecord()->fresh();

        Notification::make()->title('Saved')->success()->send();
    }

    public function cancelEditing(): void
    {
        $this->editing = false;
        $this->resetErrorBag();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('editAll')->label('Edit')->icon('heroicon-m-pencil-square')
                ->visible(fn (): bool => ! $this->editing && static::getResource()::canEdit($this->getRecord()))
                ->action(fn () => $this->startEditing()),
            Action::make('cancelAll')->label('Cancel')->color('gray')
                ->visible(fn (): bool => $this->editing)
                ->action(fn () => $this->cancelEditing()),
            Action::make('saveAll')->label('Save')
                ->visible(fn (): bool => $this->editing)
                ->action(fn () => $this->saveEditing()),
        ];
    }
}
