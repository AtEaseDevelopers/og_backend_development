<?php

namespace App\Filament\Resources\MissingCsnLogResource\Pages;

use App\Domains\Delivery\Actions\FlagMissingCsns;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Filament\Resources\MissingCsnLogResource;
use App\Support\CurrentCompany;
use App\Support\MissingCsnMonitoringData;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Concerns\HasExcelColumnFilters;

class ListMissingCsnLogs extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = MissingCsnLogResource::class;

    protected static string $view = 'filament.resources.missing-csn-log-resource.pages.list-missing-csn-logs';

    public ?string $filterMonitoringDate = null;

    public ?string $filterBranchId = null;

    public ?string $filterDriverId = null;

    public ?string $filterLorryId = null;

    public ?string $filterCustomerId = null;

    public ?string $filterCsnSearch = null;

    public ?string $filterJobSheetId = null;

    public ?string $filterStatus = null;

    public int $monitoringPage = 1;

    public function mount(): void
    {
        parent::mount();

        $this->filterMonitoringDate = now()->format('Y-m-d');
    }

    public function getHeading(): string
    {
        return 'Unreturned CSN Monitoring';
    }

    public function getSubheading(): ?string
    {
        // no text under the page title (user, 28 Oct 2026)
        return null;
    }

    public function applyFilters(): void
    {
        $this->monitoringPage = 1;
    }

    /** Overdue is worked out as of one day: clearing the date picker goes back to today. */
    public function updatedFilterMonitoringDate(): void
    {
        if (blank($this->filterMonitoringDate)) {
            $this->filterMonitoringDate = now()->format('Y-m-d');
        }
    }

    public function resetFilters(): void
    {
        $this->filterMonitoringDate = now()->format('Y-m-d');
        $this->filterBranchId = null;
        $this->filterDriverId = null;
        $this->filterLorryId = null;
        $this->filterCustomerId = null;
        $this->filterCsnSearch = null;
        $this->filterJobSheetId = null;
        $this->filterStatus = null;
        $this->monitoringPage = 1;
    }

    public function refreshMonitoring(): void
    {
        // the CSNs are listed from themselves; this still records them as missing (their log, for the follow-up)
        $logs = app(FlagMissingCsns::class)->execute();

        Notification::make()
            ->title('Monitoring refreshed')
            ->body($logs->count().' CSN(s) marked missing')
            ->success()
            ->send();
    }

    public function viewMissingOnly(): void
    {
        $this->filterStatus = 'missing';
        $this->monitoringPage = 1;
    }

    public function setMonitoringPage(int $page): void
    {
        $this->monitoringPage = max(1, $page);
    }

    /** @return array<string, mixed> */
    public function getMonitoringData(): array
    {
        return app(MissingCsnMonitoringData::class)->for($this->currentFilters());
    }

    /** @return array<string, mixed> */
    protected function currentFilters(): array
    {
        return [
            'monitoring_date' => $this->filterMonitoringDate,
            'branch_id' => $this->filterBranchId,
            'driver_id' => $this->filterDriverId,
            'lorry_id' => $this->filterLorryId,
            'customer_id' => $this->filterCustomerId,
            'csn_search' => $this->filterCsnSearch,
            'job_sheet_id' => $this->filterJobSheetId,
            'status' => $this->filterStatus,
            'page' => $this->monitoringPage,
        ];
    }

    /** @return array<int|string, string> */
    public function branchFilterOptions(): array
    {
        return Branch::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<int|string, string> */
    public function jobSheetFilterOptions(): array
    {
        $query = JobSheet::query()->orderByDesc('id');

        if ($companyId = CurrentCompany::id()) {
            $query->where('company_id', $companyId);
        }

        return $query->limit(100)->pluck('number', 'id')->all();
    }

    /** @return array<int|string, string> */
    public function driverFilterOptions(): array
    {
        $query = Driver::query()->where('is_active', true)->orderBy('name');

        if ($companyId = CurrentCompany::id()) {
            $query->where(function (Builder $q) use ($companyId): void {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->pluck('name', 'id')->all();
    }

    /** @return array<int|string, string> */
    public function lorryFilterOptions(): array
    {
        $query = Lorry::query()->where('is_active', true)->orderBy('registration_no');

        if ($companyId = CurrentCompany::id()) {
            $query->where('company_id', $companyId);
        }

        return $query->pluck('registration_no', 'id')->all();
    }

    /** @return array<int|string, string> */
    public function customerFilterOptions(): array
    {
        $query = Customer::query()->where('status', 'active')->orderBy('company_name');

        if ($companyId = CurrentCompany::id()) {
            $query->where('company_id', $companyId);
        }

        return $query->pluck('company_name', 'id')->all();
    }

    protected function getHeaderActions(): array
    {
        return [
            // the return period of the open company, all its branches (client, via user 12 Dec 2026)
            Actions\Action::make('returnPeriod')
                ->label(fn () => 'Return period: '.\App\Support\CsnReturnPeriod::days().' days')
                ->color('gray')
                ->icon('heroicon-o-cog-6-tooth')
                ->visible(fn () => \App\Support\Permissions::allows('csn.edit') && \App\Support\CurrentCompany::id())
                ->modalWidth('sm')
                ->modalHeading('CSN return period')
                ->form([
                    \Filament\Forms\Components\TextInput::make('days')->label('Days after the completed delivery date')
                        ->numeric()->integer()->minValue(1)->maxValue(365)->required()->suffix('days')
                        ->default(fn () => \App\Support\CsnReturnPeriod::days()),
                ])
                ->action(function (array $data): void {
                    \App\Support\CsnReturnPeriod::set((int) \App\Support\CurrentCompany::id(), (int) $data['days']);
                    \Filament\Notifications\Notification::make()->title('Return period saved')->success()->send();
                }),
            Actions\Action::make('refreshMonitoring')
                ->label('Refresh Monitoring')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->refreshMonitoring()),
            // the table lists the Missing CSNs (past the return period); this shows the ones still within it too
            Actions\Action::make('viewMissingCsns')
                ->label(fn () => $this->filterStatus === 'all' ? 'Show unreturned only' : 'Show pending return too')
                ->icon('heroicon-o-eye')
                ->action(function (): void {
                    $this->filterStatus = $this->filterStatus === 'all' ? null : 'all';
                    $this->monitoringPage = 1;
                }),
        ];
    }
}
