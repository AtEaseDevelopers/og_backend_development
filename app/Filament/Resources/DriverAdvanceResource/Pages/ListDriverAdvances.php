<?php

namespace App\Filament\Resources\DriverAdvanceResource\Pages;

use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\DriverAdvanceResource;
use App\Support\CurrentCompany;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;

class ListDriverAdvances extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = DriverAdvanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('exportExcel')
                ->label('Export Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->url(fn (): string => route('filament.admin.advances.export', ['tenant' => Filament::getTenant()]))
                ->openUrlInNewTab(),
            Actions\CreateAction::make()
                ->label('New advance')
                ->modalWidth('2xl')
                ->mutateFormDataUsing(fn (array $data): array => $data + [
                    'company_id' => CurrentCompany::id(),
                    'source_branch_id' => CurrentCompany::branchId(),
                    'created_by' => auth()->id(),
                ]),
        ];
    }
}
