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
     * The month shown (client via user, 3 Jan 2027: "so that user know currently is showing which month data"): a
     * box beside Month-end Term Billing, YYYY-MM or "all". It starts on the current month; a list opened with
     * filters already picked (a customer's "View all") starts on all months.
     */
    #[\Livewire\Attributes\Url(as: 'month')]
    public ?string $month = null;

    public function mount(): void
    {
        // before the tabs are made: their counts are of the month shown
        if (! preg_match('/^(\d{4}-\d{2}|all)$/', (string) $this->month)) {
            $this->month = request()->has('tableFilters') ? 'all' : now()->format('Y-m');
        }

        parent::mount();
    }

    public function updatedMonth(): void
    {
        unset($this->cachedTabs);
        $this->resetPage();
    }

    protected function getTableQuery(): ?\Illuminate\Database\Eloquent\Builder
    {
        return static::inMonth(parent::getTableQuery(), $this->month);
    }

    /**
     * An invoice's month is what shows under its number: the billing month of a Term invoice, the date of a Cash
     * Bill / COD invoice (and of any invoice without a billing month).
     */
    public static function inMonth(\Illuminate\Database\Eloquent\Builder $query, ?string $month): \Illuminate\Database\Eloquent\Builder
    {
        if (! preg_match('/^\d{4}-\d{2}$/', (string) $month)) {
            return $query;
        }

        $from = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $to = $from->copy()->addMonth();
        $byDate = fn ($q) => $q
            ->where(fn ($d) => $d->where('invoices.invoice_date', '>=', $from->toDateString())->where('invoices.invoice_date', '<', $to->toDateString()))
            ->orWhere(fn ($d) => $d->whereNull('invoices.invoice_date')->where('invoices.created_at', '>=', $from)->where('invoices.created_at', '<', $to));

        return $query->where(fn ($q) => $q
            ->where(fn ($dated) => $dated->where(fn ($t) => $t->whereIn('invoices.type', ['cash_bill', 'cod'])->orWhereNull('invoices.billing_month')->orWhere('invoices.billing_month', ''))->where($byDate))
            ->orWhere(fn ($billed) => $billed->whereNotIn('invoices.type', ['cash_bill', 'cod'])->where('invoices.billing_month', $month)));
    }

    /** The months offered: from this month back to the first invoice (3 years at most), newest first. @return array<string, string> */
    public static function monthOptions(): array
    {
        $first = InvoiceResource::getEloquentQuery()->reorder()->min('invoice_date');
        $start = now()->startOfMonth();
        $end = $first ? \Illuminate\Support\Carbon::parse($first)->startOfMonth() : $start->copy();
        $end = $end->lt($start->copy()->subMonths(35)) ? $start->copy()->subMonths(35) : $end;
        $options = ['all' => 'All months'];

        for ($at = $start->copy(); $at->gte($end); $at->subMonth()) {
            $options[$at->format('Y-m')] = $at->format('M Y');
        }

        return $options;
    }

    /**
     * Tags over the list to show one type of invoice (user, 10 Dec 2026): All, then each type that has invoices,
     * with its count.
     *
     * @return array<string, \Filament\Resources\Components\Tab>
     */
    public function getTabs(): array
    {
        $labels = ['cash_bill' => 'Cash Bill', 'cod' => 'COD', 'term' => 'Term', 'forfeit' => 'Forfeit', 'additional' => 'Additional'];
        // the counts are of the month shown
        $counts = static::inMonth(InvoiceResource::getEloquentQuery(), $this->month)->whereNull('debit_of_invoice_id')->reorder()->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');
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
            Actions\SelectAction::make('month')
                ->label('Month')
                ->options(static::monthOptions()),
            Actions\Action::make('consolidateTerm')
                ->label('Month-end Term Billing')
                ->icon('heroicon-o-calendar')
                ->form([
                    Forms\Components\TextInput::make('billing_month')
                        ->label('Billing month (YYYY-MM)')
                        // the month shown on the list (3 Jan 2027), else this month
                        ->default(fn () => preg_match('/^\d{4}-\d{2}$/', (string) $this->month) ? $this->month : now()->format('Y-m'))
                        ->required(),
                    Forms\Components\Select::make('branch_id')
                        ->label('Company (optional)')
                        ->options(Branch::query()->pluck('name', 'id'))
                        ->searchable(),
                    // only these customers' delivered Term CSNs (blank = every customer)
                    Forms\Components\Select::make('customer_ids')
                        ->label('Customers (optional)')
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
