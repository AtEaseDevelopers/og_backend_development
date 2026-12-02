<?php

namespace App\Filament\Resources\QuoteResource\Pages;

use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Lead;
use App\Domains\Quotation\Models\Quote;
use App\Filament\Pages\CreateQuotation;
use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\QuoteResource;
use Filament\Tables;
use App\Support\CurrentCompany;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * The quotation list with the filter card of the CSN list (user, 20 Oct 2026): search, quotation date, customer /
 * lead and status (the day strip was removed, user 21 Oct 2026).
 */
class ListQuotes extends ListRecords
{
    // a funnel on every column header (user, 25 Nov 2026): sort, and a checklist of the column's values or a date range
    use \App\Filament\Concerns\HasExcelColumnFilters;

    protected static string $resource = QuoteResource::class;

    protected static string $view = 'filament.resources.quote-resource.pages.list-quotes';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'until', except: '')]
    public string $dateTo = '';

    /** '' = all, "customer:12" or "lead:3" */
    #[Url(as: 'party', except: '')]
    public string $party = '';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    public function getTitle(): string
    {
        return 'Quotation';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('create')->label('+ Create quotation')->url(CreateQuotation::getUrl()),
        ];
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->modifyQueryUsing(fn (Builder $query) => $this->applyFilterBar($query))
            // "Edit special price" in a row of its own above the quotations (user, 2 Dec 2026), when the list is of
            // one customer only: a search that matches more than one customer has none
            ->header(fn () => ($customer = $this->specialPriceCustomer())
                ? view('filament.resources.quote-resource.special-price-row', ['customer' => $customer, 'url' => CreateQuotation::getUrl(['from_customer' => $customer->id])])
                : null)
            // a customer searched for without any quotation (user, 26 Nov 2026 - e.g. one from the old system, whose
            // prices came in with the special price list): say so, and lead to its special prices
            ->emptyStateHeading(fn () => match (count($found = $this->customersWithoutQuotation())) {
                0 => 'No quotations',
                1 => $found[0]->company_name.' has no quotation',
                default => count($found).' customers found, none has a quotation',
            })
            ->emptyStateDescription(fn () => $this->customersWithoutQuotation() !== []
                ? 'This customer has no quotation in the system.'
                : null)
            // the actions are fixed (Filament takes an array): one per customer found, up to 5, shown when there is one
            ->emptyStateActions([
                ...array_map(fn (int $n) => Tables\Actions\Action::make('special_price_'.$n)
                    ->label(fn () => count($this->customersWithoutQuotation()) > 1
                        ? ($this->customersWithoutQuotation()[$n]->code ?: $this->customersWithoutQuotation()[$n]->company_name).' · special price'
                        : 'View special price')
                    ->icon('heroicon-o-tag')
                    ->url(fn () => isset($this->customersWithoutQuotation()[$n]) ? CustomerResource::specialPriceUrl($this->customersWithoutQuotation()[$n]) : null)
                    ->visible(fn () => isset($this->customersWithoutQuotation()[$n])), range(0, 4)),
                // make up the quotation from the customer's special prices (user, 26 Nov 2026), in place of a new tab
                Tables\Actions\Action::make('special_price_edit')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil-square')
                    ->color('gray')
                    ->tooltip('A new quotation for this customer, filled with its special prices: change what is needed and save')
                    ->url(fn () => count($this->customersWithoutQuotation()) === 1 ? \App\Filament\Pages\CreateQuotation::getUrl(['from_customer' => $this->customersWithoutQuotation()[0]->id]) : null)
                    ->visible(fn () => count($this->customersWithoutQuotation()) === 1),
            ]);
    }

    /**
     * The one customer every quotation of the list (as searched and filtered) is of, when it has special prices to
     * fill a new quotation with: null when the list has another customer, a lead or a price list in it.
     */
    public function specialPriceCustomer(): ?Customer
    {
        $ids = $this->getFilteredTableQuery()->reorder()->distinct()->limit(2)->pluck('customer_id');
        $customer = $ids->count() === 1 && $ids[0] ? Customer::query()->find($ids[0]) : null;

        return $customer && QuoteResource::hasSpecialPrices($customer) ? $customer : null;
    }

    /** @var list<Customer>|null */
    protected ?array $ogNoQuoteCustomers = null;

    /**
     * The customers the search names (name or debtor code), when the list is empty: up to 5 of this company.
     *
     * @return list<Customer>
     */
    public function customersWithoutQuotation(): array
    {
        $term = trim($this->search);

        if (mb_strlen($term) < 2) {
            return [];
        }

        return $this->ogNoQuoteCustomers ??= Customer::query()
            ->when(CurrentCompany::id(), fn (Builder $q, $id) => $q->where('company_id', $id))
            ->where(fn (Builder $q) => $q->where('company_name', 'like', '%'.$term.'%')->orWhere('code', 'like', '%'.$term.'%'))
            ->whereNotIn('id', QuoteResource::getEloquentQuery()->whereNotNull('customer_id')->select('customer_id'))
            ->orderBy('company_name')
            ->limit(5)
            ->get()
            ->all();
    }

    protected function applyFilterBar(Builder $query, bool $withDate = true): Builder
    {
        $term = trim($this->search);
        [$type, $id] = array_pad(explode(':', $this->party, 2), 2, '');

        return $query
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $inner) => $inner
                ->where('number', 'like', '%'.$term.'%')
                ->orWhereHas('customer', fn (Builder $c) => $c->where('company_name', 'like', '%'.$term.'%')->orWhere('code', 'like', '%'.$term.'%'))
                ->orWhereHas('lead', fn (Builder $l) => $l->where('name', 'like', '%'.$term.'%'))))
            ->when($withDate ? $this->date($this->dateFrom) : null, fn (Builder $q, $day) => $q->whereDate('quote_date', '>=', $day))
            ->when($withDate ? $this->date($this->dateTo) : null, fn (Builder $q, $day) => $q->whereDate('quote_date', '<=', $day))
            ->when($type === 'customer' && $id !== '', fn (Builder $q) => $q->where('customer_id', (int) $id))
            ->when($type === 'lead' && $id !== '', fn (Builder $q) => $q->where('lead_id', (int) $id))
            ->when(array_key_exists($this->status, Quote::STATUSES), fn (Builder $q) => $q->where('status', $this->status));
    }

    public function updated(string $property): void
    {
        $this->ogNoQuoteCustomers = null;

        if (in_array($property, ['search', 'dateFrom', 'dateTo', 'party', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->search = $this->dateFrom = $this->dateTo = $this->party = $this->status = '';
        $this->resetPage();
    }

    /** @return array<string, string> customers and leads that have quotations */
    public function partyOptions(): array
    {
        $base = QuoteResource::getEloquentQuery();
        $customers = Customer::query()->whereIn('id', (clone $base)->whereNotNull('customer_id')->select('customer_id'))->orderBy('company_name')->pluck('company_name', 'id')
            ->mapWithKeys(fn ($name, $id) => ['customer:'.$id => $name]);
        $leads = Lead::query()->whereIn('id', (clone $base)->whereNotNull('lead_id')->select('lead_id'))->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => ['lead:'.$id => $name.' (lead)']);

        return ['' => 'All'] + $customers->all() + $leads->all();
    }

    /** @return array<string, string> */
    public function statusOptions(): array
    {
        return ['' => 'All'] + Quote::STATUSES;
    }

    protected function date(?string $value): ?string
    {
        if ($value === null || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
