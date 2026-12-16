<?php

namespace App\Filament\Resources\UomResource\Pages;

use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Uom;
use App\Enums\DropOffType;
use Illuminate\Support\Collection;
use App\Filament\Resources\UomResource;
use Filament\Actions;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;

class ViewUom extends ViewRecord
{
    // the details and the limits are cards edited on the page, each with its own Edit, as the customer's page (user,
    // 10 Dec 2026: Edit opened another page); the prices beside them, their Edit opens the price rows on this page
    use \App\Filament\Concerns\EditsCardsInPlace {
        getForms as cardForms;
    }
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = UomResource::class;

    protected static string $view = 'filament.resources.uom-resource.pages.view-uom';

    /** The page shows the form (the cards) and the infolist (the prices) side by side: the form is filled as on a page without an infolist. */
    protected function hasInfolist(): bool
    {
        return false;
    }

    protected function getForms(): array
    {
        $forms = $this->cardForms();
        $form = $forms['form'];
        $components = $form->getComponents(withHidden: true);
        $price = $components[3] ?? null;

        // the price rows keep their own layout (the cards' fields are one under the other), full width, and show only
        // while the page is edited: read, the prices are the tables on the right
        if ($price instanceof \Filament\Forms\Components\Section) {
            $originals = static::getResource()::form($this->makeForm()->operation('edit')->model($this->getRecord())->statePath($this->getFormStatePath()))
                ->getComponents(withHidden: true);
            $original = $originals[2] ?? null;

            // the limits stay boxes in rows, as the product line of Create quotation (user, 10 Dec 2026: not one
            // label and value under the other); the boxes open with the card's Edit
            if (($limits = $components[2] ?? null) instanceof \Filament\Forms\Components\Section && isset($originals[1])) {
                $limits->schema([
                    \Filament\Forms\Components\Group::make($originals[1]->getChildComponents())
                        ->columns(array_fill_keys(['default', 'sm', 'md', 'lg', 'xl', '2xl'], 4))
                        ->disabled(fn (): bool => ! $this->editing),
                ])->extraAttributes(['class' => 'cv-compact md-card']);
            }

            $price->schema($original?->getChildComponents() ?? [])
                ->extraAttributes(['class' => 'md-card'])
                ->visible(fn (): bool => $this->editing);
        }

        // the layout does not change in edit mode (user, 12 Dec 2026): the cards on the left, the price rows on the
        // right where the price tables are
        $form->columns(['default' => 1, 'lg' => 2])->schema([
            $components[0],
            \Filament\Forms\Components\Group::make(array_values(array_filter([$components[1] ?? null, $components[2] ?? null])))
                ->columnSpan(['default' => 'full', 'lg' => fn (): int|string => $this->editing ? 1 : 'full']),
            // under the price rows, the special prices stay in view while editing (user, 12 Dec 2026), read only: they
            // come from the special price list and accepted quotations
            \Filament\Forms\Components\Group::make(array_values(array_filter([
                $price,
                \Filament\Forms\Components\Section::make('Special price')
                    ->compact()
                    ->extraAttributes(['class' => 'md-card'])
                    ->visible(fn (): bool => $this->editing && $this->specialSets() !== [])
                    ->schema([
                        \Filament\Forms\Components\View::make('filament.infolists.uom-rate-matrix')
                            ->viewData(fn (): array => ['sets' => $this->specialSets()]),
                    ]),
            ])))->columnSpan(['default' => 'full', 'lg' => 1]),
        ]);

        return $forms;
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['price_rows'] = \App\Support\UomPriceRows::fromTiers(
            $this->getRecord()->rateTiers()->whereNull('customer_code')->with('location:id,name')->get()
        );

        return $data;
    }

    /** Saved as the edit page saves: the product through productData, the price rows through UomPriceRows. */
    protected function saveCards(array $data): void
    {
        $record = $this->getRecord();
        $rows = array_values($data['price_rows'] ?? []);
        unset($data['price_rows']);

        $record->update(static::getResource()::productData(array_merge(
            array_intersect_key($record->getAttributes(), array_flip($record->getFillable())),
            $data,
        )));
        \App\Support\UomPriceRows::sync($record, $rows);
        static::getResource()::productSaved($record);
    }

    /** The price sets of customers (special prices), without the default price. @return list<array<string, mixed>> */
    protected function specialSets(): array
    {
        return array_values(array_filter(static::rateSets($this->getRecord()), fn (array $set): bool => str_starts_with((string) ($set['title'] ?? ''), 'Special price')));
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Location rate tiers')
                ->schema([
                    Infolists\Components\ViewEntry::make('rate_matrix')
                        ->hiddenLabel()
                        ->view('filament.infolists.uom-rate-matrix')
                        ->viewData(['sets' => static::rateSets($this->getRecord())])
                        ->columnSpanFull(),
                ]),
        ]);
    }

    private static function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /**
     * One price table per price set: the default price first, then each customer's special price (by debtor code)
     * and each drop-off type with its own price.
     *
     * @return list<array{title: string, special: bool, matrix: array<string, mixed>, minimums: list<string>}>
     */
    public static function rateSets(Uom $uom): array
    {
        $tiers = $uom->rateTiers()->with('location')->get();
        $codes = $tiers->pluck('customer_code')->filter()->unique()->values();
        $names = $codes->isEmpty() ? collect() : Customer::query()->whereIn('code', $codes)->pluck('company_name', 'code');

        return $tiers
            ->groupBy(fn ($tier) => (string) $tier->customer_code.'|'.($tier->drop_off_type ?: DropOffType::Default->value))
            ->sortBy(fn (Collection $set, string $key) => [str_starts_with($key, '|') ? 0 : 1, $key])
            ->map(function (Collection $set) use ($names) {
                $first = $set->first();
                $type = \App\Support\DropOffTypes::value($first->drop_off_type);
                $code = $first->customer_code;
                $title = $code
                    ? 'Special price · '.$code.' '.($names[$code] ?? '(not a customer yet)')
                    : 'Default price';

                if ($type !== DropOffType::Default->value) {
                    $title .= ' · '.\App\Support\DropOffTypes::label($type).' drop-off';
                }

                $minimums = collect([
                    'Pick-up minimum' => $set->max('pickup_min_charge'),
                    'Construction site minimum' => $set->max('construction_min_charge'),
                ])->filter(fn ($value) => (float) $value > 0)->map(fn ($value, $label) => $label.' RM '.number_format((float) $value, 2))->values();

                $dropOff = $set->filter(fn ($tier) => (float) $tier->drop_off_min_charge > 0)
                    ->groupBy(fn ($tier) => $tier->location?->name ?? 'Unknown')
                    ->map(fn (Collection $rows, string $location) => $location.' RM '.number_format((float) $rows->max('drop_off_min_charge'), 2));

                if ($dropOff->isNotEmpty()) {
                    $minimums->push('Drop-off minimum: '.$dropOff->implode(', '));
                }

                // the extra drop-off charge per consignee after the first (user, 10 Nov 2026)
                $extra = $set->filter(fn ($tier) => (float) $tier->extra_drop_charge > 0)
                    ->groupBy(fn ($tier) => $tier->location?->name ?? 'Unknown')
                    ->map(fn (Collection $rows, string $location) => $location.' RM '.number_format((float) $rows->max('extra_drop_charge'), 2));

                if ($extra->isNotEmpty()) {
                    $minimums->push('Extra drop-off per consignee: '.$extra->implode(', '));
                }

                return [
                    'title' => $title,
                    'special' => $code !== null,
                    'matrix' => static::rateMatrix($set),
                    'minimums' => $minimums->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Tiers grouped by location. When every location uses the same quantity ranges the
     * view renders one matrix (rows = ranges, columns = locations); otherwise one card per location.
     *
     * @return array{shared: bool, locations: list<string>, ranges: list<string>, cells: array<string, array<string, float>>, byLocation: array<string, list<array{range: string, price: float}>>}
     */
    public static function rateMatrix(Collection $tiers): array
    {
        $tiers = $tiers
            ->sortBy([fn ($a, $b) => strcmp($a->location?->name ?? '', $b->location?->name ?? ''), fn ($a, $b) => (float) $a->min_qty <=> (float) $b->min_qty]);

        $fmt = fn (float $n): string => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        $label = function ($tier) use ($fmt): string {
            $min = (float) $tier->min_qty;
            $max = $tier->max_qty !== null ? (float) $tier->max_qty : null;

            return match (true) {
                $max === null => $fmt($min).'+',
                $max === $min => $fmt($min),
                default => $fmt($min).' – '.$fmt($max),
            };
        };

        $byLocation = [];
        $rangeOrder = [];

        foreach ($tiers as $tier) {
            $location = $tier->location?->name ?? 'Unknown';
            $range = $label($tier);
            $byLocation[$location][] = ['range' => $range, 'price' => (float) $tier->price];
            $rangeOrder[$range] ??= (float) $tier->min_qty;
        }

        $signatures = collect($byLocation)->map(fn (array $rows) => collect($rows)->pluck('range')->implode('|'))->unique();
        asort($rangeOrder);

        $cells = [];
        foreach ($byLocation as $location => $rows) {
            foreach ($rows as $row) {
                $cells[$row['range']][$location] = $row['price'];
            }
        }

        return [
            'shared' => $signatures->count() <= 1,
            'locations' => array_keys($byLocation),
            'ranges' => array_keys($rangeOrder),
            'cells' => $cells,
            'byLocation' => $byLocation,
        ];
    }
}
