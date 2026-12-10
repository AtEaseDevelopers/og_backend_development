<?php

namespace App\Filament\Resources\EmployeeLoanResource\Pages;

use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\EmployeeLoanResource;
use App\Support\CurrentCompany;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;

class ListEmployeeLoans extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = EmployeeLoanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // every loan of the open company as Excel, the columns as wide as their values
            Actions\Action::make('exportExcel')
                ->label('Export Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->url(fn (): string => route('filament.admin.employee-loans.export', ['tenant' => Filament::getTenant()]))
                ->openUrlInNewTab(),
            Actions\CreateAction::make()
                ->label('New employee loan')
                ->modalWidth('2xl')
                ->mutateFormDataUsing(fn (array $data): array => $data + [
                    'company_id' => CurrentCompany::id(),
                    'source_branch_id' => CurrentCompany::branchId(),
                    'created_by' => auth()->id(),
                ]),
        ];
    }
}
