<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Domains\Billing\Actions\ConsolidateTermInvoices;
use App\Domains\MasterData\Models\Branch;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Customer;
use App\Enums\CsnBillingType;
use App\Support\CurrentCompany;
use App\Filament\Resources\InvoiceResource;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use App\Filament\Concerns\HasExcelColumnFilters;

class ListInvoices extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = InvoiceResource::class;

    /**
     * Tags over the list to show one type of invoice (user, 10 Dec 2026): All, then each type that has invoices,
     * with its count.
     *
     * @return array<string, \Filament\Resources\Components\Tab>
     */
    public function getTabs(): array
    {
        $labels = ['cash_bill' => 'Cash Bill', 'cod' => 'COD', 'term' => 'Term', 'forfeit' => 'Forfeit', 'additional' => 'Additional'];
        $counts = InvoiceResource::getEloquentQuery()->reorder()->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');
        $tabs = ['all' => \Filament\Resources\Components\Tab::make('All')->badge((int) $counts->sum())->badgeColor('gray')];

        foreach ($labels as $type => $label) {
            if ($type === 'cash_bill' || $type === 'cod' || $type === 'term' || ($counts[$type] ?? 0) > 0) {
                $tabs[$type] = \Filament\Resources\Components\Tab::make($label)
                    ->badge((int) ($counts[$type] ?? 0))
                    ->badgeColor('gray')
                    ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) => $query->where('invoices.type', $type));
            }
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('consolidateTerm')
                ->label('Month-end Term Billing')
                ->icon('heroicon-o-calendar')
                ->form([
                    Forms\Components\TextInput::make('billing_month')
                        ->label('Billing month (YYYY-MM)')
                        ->default(now()->format('Y-m'))
                        ->required(),
                    Forms\Components\Select::make('branch_id')
                        ->label('Company (optional)')
                        ->options(Branch::query()->pluck('name', 'id'))
                        ->searchable(),
                    // only these customers' delivered Term CSNs (blank = every customer)
                    Forms\Components\Select::make('customer_ids')
                        ->label('Customers (optional)')
                        ->helperText('Leave blank to bill every customer.')
                        // credit customers, and any customer with Term-billed CSNs
                        ->options(fn () => Customer::query()
                            ->where(fn ($q) => $q->where('is_credit', true)
                                ->orWhereIn('id', ConsignmentNote::query()->where('billing_type', CsnBillingType::Term)->select('customer_id')))
                            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                            ->orderBy('company_name')
                            ->get()
                            ->mapWithKeys(fn (Customer $c) => [$c->id => trim(($c->code ? $c->code.' — ' : '').$c->company_name)]))
                        ->multiple()
                        ->searchable(),
                ])
                ->action(function (array $data) {
                    $invoices = app(ConsolidateTermInvoices::class)->execute(
                        $data['billing_month'],
                        filled($data['branch_id'] ?? null) ? (int) $data['branch_id'] : null,
                        $data['customer_ids'] ?? [],
                    );
                    Notification::make()
                        ->title('Generated '.$invoices->count().' term invoice(s)')
                        ->success()
                        ->send();
                }),
        ];
    }
}
