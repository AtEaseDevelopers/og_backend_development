<?php

namespace App\Filament\Resources\VehicleMaintenanceResource\Pages;

use App\Filament\Resources\VehicleMaintenanceResource;
use Filament\Resources\Pages\ManageRecords;
use App\Filament\Concerns\HasExcelColumnFilters;

class ManageVehicleMaintenance extends ManageRecords
{
    /** Under Master Data now (user, 12 Dec 2026): Master Data > Vehicle Maintenance. */
    public function getBreadcrumbs(): array
    {
        return [\App\Filament\Pages\MasterDataHub::getUrl() => 'Master Data', static::getResource()::getUrl() => 'Vehicle Maintenance'];
    }

    use HasExcelColumnFilters;

    protected static string $resource = VehicleMaintenanceResource::class;

    /** The lorry companies the list is narrowed to (Master Data > Lorry Companies; one or several), none = all (user, 12 Dec 2026). */
    /** @var list<int> */
    public array $lorryCompanyIds = [];

    /** The lorry company picked stays picked each time the page is opened (user, 12 Dec 2026), per user and company. */
    private function lorryCompanyKey(): string
    {
        return 'vehicle_maintenance.lorry_company.'.(\App\Support\CurrentCompany::id() ?? 0);
    }

    public function mount(): void
    {
        parent::mount();

        $saved = \Illuminate\Support\Facades\Cache::get($this->lorryCompanyKey().'.'.auth()->id());
        $this->lorryCompanyIds = array_values(array_intersect(array_map('intval', (array) $saved), array_keys($this->lorryCompanies())));
    }

    protected function getTableQuery(): ?\Illuminate\Database\Eloquent\Builder
    {
        return parent::getTableQuery()?->when($this->lorryCompanyIds !== [], fn ($query) => $query->whereIn('lorry_company_id', $this->lorryCompanyIds));
    }

    /** @return array<int, string> */
    private function lorryCompanies(): array
    {
        return \App\Filament\Resources\LorryCompanyResource::getEloquentQuery()->orderBy('name')->pluck('name', 'id')->all();
    }

    // always shown at the top right: which lorry company the list is for; pressed, another is picked
    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('lorryCompany')
                ->label(fn (): string => 'Lorry company: '.match (count($this->lorryCompanyIds)) {
                    0 => 'All',
                    1 => $this->lorryCompanies()[$this->lorryCompanyIds[0]] ?? 'All',
                    default => count($this->lorryCompanyIds).' selected',
                })
                ->icon('heroicon-m-funnel')
                ->color('gray')
                ->modalHeading('Lorry company')
                ->modalWidth('md')
                ->modalSubmitActionLabel('Show')
                ->fillForm(fn (): array => ['lorry_company_ids' => $this->lorryCompanyIds])
                ->form([
                    \Filament\Forms\Components\Select::make('lorry_company_ids')->label('Lorry company')
                        ->multiple()
                        ->options(fn (): array => $this->lorryCompanies())
                        ->searchable()
                        ->placeholder('All lorry companies'),
                ])
                ->action(function (array $data): void {
                    $this->lorryCompanyIds = array_values(array_map('intval', (array) ($data['lorry_company_ids'] ?? [])));
                    \Illuminate\Support\Facades\Cache::forever($this->lorryCompanyKey().'.'.auth()->id(), $this->lorryCompanyIds);
                    $this->resetPage();
                }),
        ];
    }
}
