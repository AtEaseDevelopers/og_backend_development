<?php

namespace App\Filament\Resources\JobSheetResource\Pages;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Enums\JobSheetStatus;
use App\Filament\Resources\JobSheetResource;
use App\Support\CurrentCompany;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use App\Filament\Concerns\HasExcelColumnFilters;

class ListJobSheets extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = JobSheetResource::class;

    protected static string $view = 'filament.resources.job-sheet-resource.pages.list-job-sheets';

    public ?string $filterNumber = null;

    public ?string $filterTripNo = null;

    /** Operating date range ends (Y-m-d, empty = open); both start on today, so the list opens on today's sheets. */
    public ?string $filterOperatingFrom = null;

    public ?string $filterOperatingTo = null;

    public ?string $filterBranchId = null;

    public ?string $filterLorryId = null;

    public ?string $filterDriverId = null;

    /** '' any, 'none' = no delivery orders, 'some' = at least one */
    public ?string $filterTaskCount = null;

    public ?string $filterStatus = null;

    /** '' any, 'main' = lorries' own trips, 'transfer' = transfer job sheets, 'unassigned' = transfer sheets nobody picked up */
    public ?string $filterKind = null;

    public function mount(): void
    {
        parent::mount();

        $this->filterOperatingFrom = $this->filterOperatingTo = now()->format('Y-m-d');
    }

    /**
     * Create a job by hand (user, 26 Nov 2026): the job number is free text (it need not follow the job number
     * format), in a modal; the lorry's driver, attendant and branch fill in as for any job.
     */
    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('manualCreateJob')
                ->label('Create job')
                ->icon('heroicon-o-plus')
                ->modalHeading('Create job')
                ->modalWidth('lg')
                ->modalSubmitActionLabel('Create')
                ->form([
                    \Filament\Forms\Components\TextInput::make('number')->label('Job number')->required()->maxLength(100)
                        // unique within the month of the job's date (the number restarts every month, client 8 Dec 2026)
                        ->rule(fn (\Filament\Forms\Get $get) => function (string $attribute, $value, \Closure $fail) use ($get): void {
                            if (\App\Domains\Dispatch\Models\JobSheet::query()->withoutGlobalScopes()->numberedInMonth(trim((string) $value), $get('operating_date') ?: now())->exists()) {
                                $fail('This job number is already used that month.');
                            }
                        })
                        ->helperText('Any number, it does not need to follow the job number format.'),
                    \Filament\Forms\Components\Select::make('lorry_id')->label('Lorry')->required()->searchable()
                        ->options(fn () => $this->lorryFilterOptions())
                        ->live()
                        ->afterStateUpdated(fn ($state, \Filament\Forms\Set $set) => $set('driver_id', $state ? Lorry::query()->find($state)?->default_driver_id : null)),
                    \Filament\Forms\Components\Select::make('driver_id')->label('Driver')->searchable()
                        ->options(fn () => $this->driverFilterOptions())
                        ->placeholder('The lorry\'s driver'),
                    \Filament\Forms\Components\DatePicker::make('operating_date')->label('Operating date')->required()
                        ->native(false)->displayFormat('d/m/Y')->default(now()->format('Y-m-d'))->live(),
                    // the trip it becomes: the lorry's next trip on that date (user, 26 Nov 2026)
                    \Filament\Forms\Components\Placeholder::make('trip_preview')->label('Trip')
                        ->content(fn (\Filament\Forms\Get $get): string => $get('lorry_id') && $get('operating_date')
                            ? 'Trip '.static::nextTripNo((int) $get('lorry_id'), (string) $get('operating_date'))
                            : 'Choose the lorry and date'),
                ])
                ->action(function (array $data): void {
                    $lorry = Lorry::query()->findOrFail($data['lorry_id']);
                    $tripNo = static::nextTripNo($lorry->id, $data['operating_date']);

                    $job = \App\Domains\Dispatch\Models\JobSheet::query()->create([
                        'number' => trim($data['number']),
                        'kind' => 'main',
                        'company_id' => $lorry->company_id ?? CurrentCompany::id(),
                        'operating_branch_id' => $lorry->branch_id ?? \App\Domains\MasterData\Models\Company::query()->find(CurrentCompany::id())?->branch_id,
                        'lorry_id' => $lorry->id,
                        'driver_id' => ($data['driver_id'] ?? null) ?: $lorry->default_driver_id,
                        'operating_date' => $data['operating_date'],
                        'trip_no' => $tripNo,
                        'status' => JobSheetStatus::Draft,
                    ]);

                    \Filament\Notifications\Notification::make()->success()->title('Job '.$job->number.' created')->send();
                    $this->redirect(JobSheetResource::getUrl('view', ['record' => $job]));
                }),
        ];
    }

    /** The lorry's next trip number on a date (its own trips, completed or not). */
    public static function nextTripNo(int $lorryId, string $date): int
    {
        return (int) \App\Domains\Dispatch\Models\JobSheet::query()->where('kind', 'main')
            ->where('lorry_id', $lorryId)->whereDate('operating_date', \Illuminate\Support\Carbon::parse($date)->toDateString())->max('trip_no') + 1;
    }

    public function getHeading(): string
    {
        return 'Job Management';
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function applyFilters(): void
    {
        $this->resetTable();
    }

    public function resetFilters(): void
    {
        $this->filterNumber = null;
        $this->filterTripNo = null;
        $this->filterOperatingFrom = $this->filterOperatingTo = now()->format('Y-m-d');
        $this->filterBranchId = null;
        $this->filterLorryId = null;
        $this->filterDriverId = null;
        $this->filterTaskCount = null;
        $this->filterStatus = null;
        $this->filterKind = null;
        $this->resetTable();
    }

    protected function getJobSheetListingQuery(): Builder
    {
        return $this->applyJobSheetFilters(
            JobSheetResource::getEloquentQuery()
        );
    }

    protected function applyJobSheetFilters(Builder $query): Builder
    {
        [$operatingFrom, $operatingTo] = $this->operatingDateRange();
        $tripNo = $this->tripNoSearch();

        // The Task Count column adds the delivery order count to the table query itself, so no withCount here
        return $query
            ->with(['operatingBranch', 'lorry', 'driver', 'parent'])
            ->when($this->filterKind === 'main', fn (Builder $builder) => $builder->where('kind', 'main'))
            ->when($this->filterKind === 'transfer', fn (Builder $builder) => $builder->where('kind', 'transfer'))
            ->when($this->filterKind === 'unassigned', fn (Builder $builder) => $builder->where('kind', 'transfer')->whereNull('lorry_id'))
            ->when(filled($this->filterNumber), fn (Builder $builder) => $builder->where(
                'number',
                'like',
                '%'.trim((string) $this->filterNumber).'%',
            ))
            ->when($tripNo !== '', fn (Builder $builder) => $builder->where(
                'trip_no',
                'like',
                '%'.$tripNo.'%',
            ))
            ->when($operatingFrom, fn (Builder $builder) => $builder->whereDate('operating_date', '>=', $operatingFrom))
            ->when($operatingTo, fn (Builder $builder) => $builder->whereDate('operating_date', '<=', $operatingTo))
            ->when(filled($this->filterBranchId), fn (Builder $builder) => $builder->where(
                'operating_branch_id',
                $this->filterBranchId,
            ))
            ->when(filled($this->filterLorryId), fn (Builder $builder) => $builder->where(
                'lorry_id',
                $this->filterLorryId,
            ))
            ->when(filled($this->filterDriverId), fn (Builder $builder) => $builder->where(
                'driver_id',
                $this->filterDriverId,
            ))
            ->when($this->filterTaskCount === 'none', fn (Builder $builder) => $builder->doesntHave('deliveryOrders'))
            ->when($this->filterTaskCount === 'some', fn (Builder $builder) => $builder->has('deliveryOrders'))
            ->when(filled($this->filterStatus), fn (Builder $builder) => $builder->where(
                'status',
                $this->filterStatus,
            ));
    }

    /**
     * Valid Y-m-d ends of the operating date filter (null = open end), swapped when typed the wrong way round.
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected function operatingDateRange(): array
    {
        $valid = function (?string $value): ?string {
            $value = trim((string) $value);
            $date = $value !== '' ? rescue(fn () => Carbon::createFromFormat('!Y-m-d', $value), null, false) : null;

            return $date && $date->format('Y-m-d') === $value ? $value : null;
        };

        $from = $valid($this->filterOperatingFrom);
        $to = $valid($this->filterOperatingTo);

        return $from && $to && $from > $to ? [$to, $from] : [$from, $to];
    }

    /** The trip filter text without a typed "Trip" prefix, so "Trip 2" and "2" both match trip 2. */
    protected function tripNoSearch(): string
    {
        return trim((string) preg_replace('/^\s*trip\s*/i', '', (string) $this->filterTripNo));
    }

    /** Header badge text for the operating date filter, e.g. "07/10/2026" or "01/10/2026 – 07/10/2026". */
    public function getOperatingDateLabel(): string
    {
        [$from, $to] = $this->operatingDateRange();
        $format = fn (string $date): string => Carbon::createFromFormat('!Y-m-d', $date)->format('d/m/Y');

        return match (true) {
            $from && $to && $from === $to => $format($from),
            $from && $to => $format($from).' – '.$format($to),
            (bool) $from => 'From '.$format($from),
            (bool) $to => 'Until '.$format($to),
            default => 'All dates',
        };
    }

    public function getFilteredJobSheetCount(): int
    {
        return (int) $this->getJobSheetListingQuery()->count();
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
    public function lorryFilterOptions(): array
    {
        return Lorry::query()
            ->when($companyId = CurrentCompany::id(), fn (Builder $q) => $q->where('company_id', $companyId))
            ->where('is_active', true)
            ->orderBy('registration_no')
            ->pluck('registration_no', 'id')
            ->all();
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

    /** @return array<string, string> */
    public function taskCountFilterOptions(): array
    {
        return [
            'none' => 'None',
            'some' => '1 or more',
        ];
    }

    /** @return array<string, string> */
    public function statusFilterOptions(): array
    {
        return collect(JobSheetStatus::cases())
            ->mapWithKeys(fn (JobSheetStatus $status) => [$status->value => $status->getLabel()])
            ->all();
    }

    protected function getTableQuery(): Builder
    {
        return $this->getJobSheetListingQuery();
    }

    /** The id tie-breaker keeps column sorts with equal values (status, driver...) stable from page to page. */
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->searchable(false)
            ->filters([])
            ->defaultSort('id', 'desc')
            ->defaultKeySort()
            // a row opens the job sheet (the side preview was removed)
            ->recordUrl(fn ($record) => JobSheetResource::getUrl('view', ['record' => $record]));
    }
}
