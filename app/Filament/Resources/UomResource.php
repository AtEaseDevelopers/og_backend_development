<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Enums\DropOffType;
use App\Filament\Resources\UomResource\Pages;
use App\Services\Imports\ClientPriceListImporter;
use App\Support\UomPriceRows;
use App\Domains\MasterData\Models\CharteredLorry;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class UomResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "masterdata.products" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = Uom::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $navigationIcon = 'heroicon-o-scale';

    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page (user, 21 Oct 2026), not the menu
    protected static bool $shouldRegisterNavigation = false;

    // Master Data → Measurements (user, 25 Oct 2026; was UOM)
    protected static ?string $navigationLabel = 'Measurements';

    protected static ?string $modelLabel = 'measurement product';

    protected static ?string $pluralModelLabel = 'measurements';

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'name';

    /** The largest quantity / size / weight (decimal 10,2) and amount (fixed charge decimal 12,2) the price table holds. */
    public const MAX_QUANTITY = 99999999.99;

    public const MAX_MONEY = 9999999999.99;

    /**
     * The menu's category (user, 21 Oct 2026, as the price list template's Category): UOM = Measurement, Items =
     * Item (ItemProductResource), Lorries = Chartered Lorry (LorryProductResource). All are priced the same way.
     */
    public static function category(): string
    {
        return Uom::MEASUREMENT;
    }

    public static function getEloquentQuery(): Builder
    {
        $category = static::category();

        // the old price list's products (no category) are measurement products
        return parent::getEloquentQuery()->where(fn (Builder $query) => $query
            ->where('category', $category)
            ->when($category === Uom::MEASUREMENT, fn (Builder $q) => $q->orWhereNull('category')));
    }

    /** The size and weight limit columns of the price list template. */
    public const LIMITS = [
        'min_lwh' => 'Min L+W+H (CM)',
        'max_lwh' => 'Max L+W+H (CM)',
        'min_length' => 'Min Length, L (CM)',
        'max_length' => 'Max Length, L (CM)',
        'max_width' => 'Max Width, W (CM)',
        'max_height' => 'Max Height, H (CM)',
        'min_weight' => 'Min Weight (KG)',
        'max_weight' => 'Max Weight (KG)',
    ];

    /** The limits on the product's form: Create quotation's order and words (user, 10 Dec 2026). */
    public const LIMIT_FIELDS = [
        'min_length' => 'L (cm) from',
        'max_length' => 'L (cm) to',
        'max_width' => 'W (cm) to',
        'max_height' => 'H (cm) to',
        'min_weight' => 'Weight (kg) from',
        'max_weight' => 'Weight (kg) to',
        'min_lwh' => 'L+W+H (cm) from',
        'max_lwh' => 'L+W+H (cm) to',
    ];

    /**
     * The template columns a category's rows have data in (both price list files, 21 Oct 2026): Measurement and Item
     * rows use every column (some Item rows have a length, width or L+W+H too); Chartered Lorry rows only the item,
     * maximum weight, pickup and drop-off location, drop-off type, pick-up and construction site minimum charges,
     * effective date and one quantity with its price.
     *
     * @return array{limits: list<string>, minimums: list<string>, expiry: bool, ranges: int, quantity_to: bool, sub_category: bool}
     */
    public static function columns(): array
    {
        return static::columnsFor(static::category());
    }

    /** The same for a category (the Create quotation page's special price fields follow it). */
    public static function columnsFor(string $category): array
    {
        return $category === Uom::LORRY
            ? ['limits' => ['max_weight'], 'minimums' => ['pickup_min_charge', 'construction_min_charge'], 'expiry' => false, 'ranges' => 1, 'quantity_to' => false, 'sub_category' => false]
            : ['limits' => array_keys(self::LIMITS), 'minimums' => ['pickup_min_charge', 'construction_min_charge', 'drop_off_min_charge'], 'expiry' => true, 'ranges' => 5, 'quantity_to' => true, 'sub_category' => true];
    }

    /**
     * The form follows the client's price list template (user, 21 Oct 2026): the product (sub-category, item and its
     * limits), then its default price rows, each a condition with its quantity ranges, with the columns its category
     * uses in the template.
     */
    public static function form(Form $form): Form
    {
        $columns = static::columns();
        $lorry = static::category() === Uom::LORRY;

        return $form->schema([
            Forms\Components\Section::make(Uom::CATEGORIES[static::category()])
                ->schema(array_values(array_filter([
                    Forms\Components\Hidden::make('category')->default(static::category()),
                    $columns['sub_category'] ? Forms\Components\TextInput::make('sub_category')
                        ->label('Sub-Category')
                        ->required()
                        ->maxLength(100)
                        ->datalist(fn () => Uom::query()->where('category', static::category())->whereNotNull('sub_category')->distinct()->orderBy('sub_category')->pluck('sub_category')->all()) : null,
                    Forms\Components\TextInput::make('base_item')
                        ->label('Item')
                        ->maxLength(150)
                        ->required($lorry),
                    $lorry ? null : Forms\Components\TextInput::make('name')
                        ->label('Name on orders')
                        ->maxLength(255),
                    Forms\Components\Toggle::make('is_active')->label('Active')->default(true)->inline(false),
                    $lorry ? null : Forms\Components\Toggle::make('priced_per_kg')
                        ->label('Priced per kg')
                        ->live()
                        ->default(false)->inline(false),
                    // the rate is keyed in per ton (client, 16 Dec 2026): RM 130 / ton, price = weight in kg ÷ 1000 × rate
                    $lorry ? null : Forms\Components\Toggle::make('priced_per_ton')
                        ->label('Rate is per ton')
                        ->helperText('The prices below are RM per ton (1,500 kg at RM 130 = RM 195), not RM per kg.')
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('priced_per_kg'))
                        ->default(false)->inline(false),
                    // a cable drum (client, 16 Dec 2026, Question 6): the minimum of its diameter is for each drum
                    $lorry ? null : Forms\Components\Toggle::make('min_charge_per_piece')
                        ->label('Minimum is per piece')
                        ->helperText('The Drop-off minimum of the prices below is the least ONE piece costs (a cable drum, by its diameter), not the least of the whole order.')
                        ->default(false)->inline(false),
                ])))->columns(3),
            Forms\Components\Section::make($lorry ? 'Weight limit' : 'Size and weight limits')
                // one row, in the order and the words of Create quotation's product line (user, 10 Dec 2026): L, W, H,
                // Weight, then L+W+H
                ->schema(array_map(
                    fn (string $column) => Forms\Components\TextInput::make($column)->label(self::LIMIT_FIELDS[$column])
                        ->validationAttribute(self::LIMITS[$column])->numeric()->minValue(0)->maxValue(self::MAX_QUANTITY),
                    array_values(array_intersect(array_keys(self::LIMIT_FIELDS), $columns['limits'])),
                ))
                // one number, not a set per screen size: the view page's card puts its fields one under the other with
                // columns(1), which replaces this only when it is given the same way (user, 10 Dec 2026: the card's boxes were squeezed)
                ->columns(8),
            Forms\Components\Section::make('Default price')
                ->schema([
                    Forms\Components\Repeater::make('price_rows')
                        ->hiddenLabel()
                        ->schema(static::priceRowFields())
                        ->itemLabel(fn (array $state): ?string => static::priceRowLabel($state))
                        ->addActionLabel('Add price row')
                        // saved rows show as one line each (location · drop-off type · prices); a new row opens
                        ->collapsed(fn (?Forms\ComponentContainer $item) => filled($item?->getRawState()['source'] ?? null))
                        ->reorderable(false)
                        ->defaultItems(1)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    /** @return array<int, Forms\Components\Component> */
    protected static function priceRowFields(): array
    {
        $columns = static::columns();
        // upper limits as the database columns hold (user, 10 Nov 2026: a larger number stopped the save with an error page)
        $money = fn (string $name, string $label) => Forms\Components\TextInput::make($name)->label($label)->numeric()->minValue(0)->maxValue(self::MAX_MONEY)->prefix('RM');
        $ranges = [];
        // the quantity ranges as on Create quotation (user, 10 Dec 2026): a table of Qty from, Qty to, Price - the
        // headings once on top, a line per range, the next line showing once the one before it is filled
        $asTable = $columns['ranges'] > 1;

        foreach (array_slice(UomPriceRows::RANGES, 0, $columns['ranges']) as $i => $letter) {
            $upper = strtoupper($letter);
            $previous = $i > 0 ? UomPriceRows::RANGES[$i - 1] : null;

            $from = Forms\Components\TextInput::make("range_{$letter}_from")
                ->label("Quantity From {$upper}")
                ->numeric()
                ->minValue(0)
                ->maxValue(self::MAX_QUANTITY)
                ->requiredWith("range_{$letter}_price");
            $to = $columns['quantity_to'] ? Forms\Components\TextInput::make("range_{$letter}_to")
                ->label("Quantity To {$upper}")
                ->numeric()
                ->minValue(0)
                ->maxValue(self::MAX_QUANTITY)
                ->placeholder('and above')
                ->rules([fn (Forms\Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get, $letter) {
                    $start = $get("range_{$letter}_from");

                    if (is_numeric($value) && is_numeric($start) && (float) $value < (float) $start) {
                        $fail('Must not be less than Quantity From.');
                    }
                }]) : null;
            $price = $money("range_{$letter}_price", "Price for This Range (RM) {$upper}");
            // the first range's Qty from is always 1 by default: its price is a must with a drop-off location instead
            $previous === null ?: $price->requiredWith("range_{$letter}_from");
            // a fixed amount on top of price × quantity (user, 29 Oct 2026): the client's "(250+4.0X)"
            $fixed = $money("range_{$letter}_fixed", "Fixed Charge (RM) {$upper}");

            if ($asTable) {
                $shown = fn (Forms\Get $get): bool => $previous === null
                    || filled($get("range_{$previous}_price"))
                    || collect(['from', 'to', 'price', 'fixed'])->contains(fn (string $part) => filled($get("range_{$letter}_{$part}")));

                foreach ([[$from, 'Qty from'], [$to, 'Qty to'], [$price, 'Price (RM)'], [$fixed, 'Fixed charge (RM)']] as [$field, $heading]) {
                    if ($field === null) {
                        continue;
                    }

                    // the message of a wrong value still names its range ("Quantity From B")
                    $field->validationAttribute($field->getLabel())->label($heading)->hiddenLabel($previous !== null)
                        ->visible($shown)->dehydratedWhenHidden();
                }

                $price->live(onBlur: true);
            }

            if ($previous === null) {
                // a price row is optional (user, 19 Dec 2026): its drop-off location and price are a must only
                // together - a row with neither is left out on save
                $from->required(fn (Forms\Get $get): bool => filled($get('location_id')))->default(1);
                $price->required(fn (Forms\Get $get): bool => filled($get('location_id')));
            } else {
                $prevUpper = strtoupper($previous);
                $from->rules([fn (Forms\Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get, $previous, $prevUpper) {
                    if (! is_numeric($value)) {
                        return;
                    }

                    $prevTo = $get("range_{$previous}_to");

                    if (! is_numeric($get("range_{$previous}_from"))) {
                        $fail("Fill range {$prevUpper} first.");
                    } elseif (! is_numeric($prevTo)) {
                        $fail("Range {$prevUpper} has no Quantity To (and above), so no range can follow it.");
                    } elseif ((float) $value <= (float) $prevTo) {
                        $fail("Must be more than Quantity To {$prevUpper} ({$prevTo}).");
                    }
                }]);
            }

            array_push($ranges, ...array_filter([$from, $to, $price, $fixed]));
        }

        $minimumLabels = [
            // the words of Create quotation (user, 10 Dec 2026)
            'pickup_min_charge' => 'Pick-up minimum (RM)',
            'construction_min_charge' => 'Construction site minimum (RM)',
            'drop_off_min_charge' => 'Drop-off minimum (RM)',
        ];
        $hasDropOffMinimum = in_array('drop_off_min_charge', $columns['minimums'], true);

        return [
            Forms\Components\Grid::make(['default' => 2, 'lg' => 4])->schema([
                Forms\Components\Select::make('branch_id')
                    ->label('Company')
                    ->options(fn () => Branch::query()->orderBy('name')->pluck('name', 'id')->all())
                    // a company is open (KL, JB ...): the row is that company's and the field is not shown (user,
                    // 10 Dec 2026); it shows only on a saved row that belongs to another company
                    ->default(fn () => \App\Support\CurrentCompany::branchId())
                    ->hidden(fn (Forms\Get $get): bool => ($open = \App\Support\CurrentCompany::branchId()) !== null
                        && (blank($get('branch_id')) || (int) $get('branch_id') === (int) $open))
                    ->dehydratedWhenHidden()
                    ->dehydrateStateUsing(fn ($state) => filled($state) ? $state : \App\Support\CurrentCompany::branchId())
                    ->required(),
                Forms\Components\TextInput::make('pickup_location')
                    ->label('Pickup location')
                    ->maxLength(100)
                    ->datalist(fn () => UomRateTier::query()->whereNotNull('pickup_location')->distinct()->orderBy('pickup_location')->pluck('pickup_location')->all()),
                Forms\Components\Select::make('location_id')
                    ->label('Drop-off location')
                    ->options(fn () => static::locationNames())
                    ->searchable()
                    ->live()
                    // optional (user, 19 Dec 2026): a must only once the row has a price
                    ->required(fn (Forms\Get $get): bool => filled($get('range_a_price'))),
                // beside its location, as on Create quotation's drop-off card
                ...($hasDropOffMinimum ? [$money('drop_off_min_charge', $minimumLabels['drop_off_min_charge'])->placeholder('None')] : []),
                Forms\Components\Select::make('drop_off_type')
                    ->label('Drop-off type')
                    ->options(\App\Support\DropOffTypes::options())
                    ->default(DropOffType::Default->value)
                    ->selectablePlaceholder(false)
                    ->live()
                    ->required(),
            ]),
            Forms\Components\Fieldset::make($columns['ranges'] > 1 ? 'Quantity ranges' : 'Quantity and price')
                ->schema($asTable ? [
                    ...$ranges,
                    Forms\Components\Placeholder::make('ranges_note')->hiddenLabel()->columnSpanFull()
                        ->content('A line per quantity range; fill a line and the next one shows. Qty to empty = and above. Fixed charge is optional: added once on top of the price × quantity, printed as "(250+4.0X)".'),
                ] : $ranges)
                ->columns($asTable ? array_fill_keys(['default', 'sm', 'md', 'lg', 'xl', '2xl'], $columns['quantity_to'] ? 4 : 3) : ($columns['quantity_to'] ? 3 : 2))
                ->extraAttributes($asTable ? ['class' => 'og-range-table'] : []),
            Forms\Components\Grid::make(['default' => 2, 'md' => 3, 'xl' => 6])->schema(array_values(array_filter([
                // the construction site minimum shows only on a Construction Site row (user, 10 Dec 2026: it showed on a
                // Default row too); a value already saved on another row is kept, not shown
                ...array_map(fn (string $column) => $column === 'construction_min_charge'
                    ? $money($column, $minimumLabels[$column])
                        ->visible(fn (Forms\Get $get): bool => (string) $get('drop_off_type') === DropOffType::Construction->value)
                        ->dehydratedWhenHidden()
                    : $money($column, $minimumLabels[$column]), array_values(array_diff($columns['minimums'], ['drop_off_min_charge']))),
                // per extra consignee of an order with Multiple consignees (user, 10 Nov 2026); empty = none
                $money('extra_drop_charge', 'Extra drop-off charge (RM)'),
                Forms\Components\DatePicker::make('effective_from')->label('Effective date')->native(false)->displayFormat('d/m/Y'),
                $columns['expiry'] ? Forms\Components\DatePicker::make('expires_on')->label('Expiry date')->native(false)->displayFormat('d/m/Y')->afterOrEqual('effective_from') : null,
            ]))),
            Forms\Components\Hidden::make('source'),
        ];
    }

    /** "Seremban · Default · 1 → RM 14.00, 2–9 → RM 11.00, …" */
    protected static function priceRowLabel(array $state): ?string
    {
        $location = static::locationNames()[$state['location_id'] ?? 0] ?? null;

        if (! $location) {
            return 'New price row';
        }

        $type = \App\Support\DropOffTypes::label((string) ($state['drop_off_type'] ?? ''));

        return implode(' · ', array_filter([$location, $type, implode(', ', UomPriceRows::rangeLines($state))]));
    }

    /** @return array<int, string> */
    protected static function locationNames(): array
    {
        static $names = null;

        return $names ??= Location::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * The product fields to save: the menu's category, only the limits its category has; a blank name is built
     * from the item and its limits (a lorry is named as its item, "10 FT Lorry").
     */
    public static function productData(array $data): array
    {
        $data['category'] = ($data['category'] ?? null) ?: static::category();
        $columns = static::columns();

        foreach (array_keys(self::LIMITS) as $column) {
            if (! in_array($column, $columns['limits'], true)) {
                $data[$column] = null;
            }
        }

        $data['sub_category'] = $columns['sub_category']
            ? (trim((string) ($data['sub_category'] ?? '')) ?: null)
            : 'Chartered Lorry';
        $data['base_item'] = trim((string) ($data['base_item'] ?? '')) ?: $data['sub_category'];

        if ($data['category'] === Uom::LORRY) {
            $data['name'] = $data['base_item'];
        } elseif (blank($data['name'] ?? null)) {
            $bands = [];

            foreach (array_keys(self::LIMITS) as $column) {
                $bands[$column] = is_numeric($data[$column] ?? null) ? (float) $data[$column] : null;
            }

            $data['name'] = app(ClientPriceListImporter::class)->productName((string) ($data['base_item'] ?? 'Product'), $bands);
        }

        return $data;
    }

    /** A new product's code (not shown: products are known by their name; older order records keep the code). */
    public static function uniqueCode(string $name, mixed $ignoreId = null): string
    {
        $base = Str::upper(Str::limit(Str::slug($name, '_'), 45, '')) ?: 'PRODUCT';
        $code = $base;
        $n = 2;

        while (Uom::query()->where('code', $code)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            $code = $base.'_'.$n++;
        }

        return $code;
    }

    /** A chartered lorry product is also a lorry size the fleet vehicles can use (Fleet → vehicles). */
    public static function productSaved(Uom $uom): void
    {
        if ($uom->category !== Uom::LORRY || CharteredLorry::query()->where('name', $uom->name)->exists()) {
            return;
        }

        CharteredLorry::query()->create([
            'name' => $uom->name,
            'code' => Str::upper(Str::limit(Str::slug($uom->name, '_'), 50, '')),
            'max_weight' => $uom->max_weight,
            'is_active' => $uom->is_active,
            'priced_per_kg' => (bool) $uom->priced_per_kg,
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable()->wrap(),
                // every product of a menu has its category; a lorry has no sub-category
                Tables\Columns\TextColumn::make('sub_category')->label('Sub-category')->placeholder('—')->searchable()->sortable()->toggleable()
                    ->visible(fn () => static::columns()['sub_category']),
                // a chartered lorry's weight (user, 30 Nov 2026): the form's Weight (kg), shown in brackets in the dropdowns
                Tables\Columns\TextColumn::make('max_weight')->label('Weight (kg)')->numeric(decimalPlaces: 0)->placeholder('—')->sortable()->toggleable()
                    ->visible(fn () => static::category() === Uom::LORRY),
                Tables\Columns\TextColumn::make('rate_tiers_count')
                    ->counts('rateTiers')
                    ->label('Price ranges'),
                Tables\Columns\IconColumn::make('priced_per_kg')->label('Per kg')->boolean()->toggleable()->visible(fn () => static::category() !== Uom::LORRY),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
            ])
            // Measurements (client, 7 Dec 2026): a heading per product (Carton, Big Carton...), the products and their
            // sizes from the smallest to the biggest, as the size dropdown of Create quotation (Uom::groupedSizes)
            ->when(static::category() === Uom::MEASUREMENT, fn (Table $table) => $table
                ->groups([
                    Tables\Grouping\Group::make('base_item')->label('Product')->titlePrefixedWithLabel(false)
                        ->getTitleFromRecordUsing(fn (Uom $record) => trim((string) $record->base_item) ?: '—')
                        ->orderQueryUsing(function (Builder $query) {
                            $table = $query->getModel()->getTable();
                            $same = "g.base_item = {$table}.base_item and g.category = {$table}.category and (g.branch_id = {$table}.branch_id or (g.branch_id is null and {$table}.branch_id is null))";

                            return $query
                                ->orderBy('sub_category')
                                ->orderByRaw("(select min(coalesce(g.max_length, 999999999)) from {$table} g where {$same})")
                                ->orderByRaw("(select min(coalesce(g.max_lwh, 999999999)) from {$table} g where {$same})")
                                ->orderBy('base_item');
                        }),
                ])
                ->defaultGroup('base_item')
                ->defaultSort(fn (Builder $query) => $query
                    ->orderByRaw('coalesce(max_lwh, 999999999)')->orderByRaw('coalesce(min_lwh, 0)')
                    ->orderByRaw('coalesce(max_length, 999999999)')->orderByRaw('coalesce(max_width, 999999999)')->orderByRaw('coalesce(max_height, 999999999)')
                    ->orderByRaw('coalesce(max_weight, 999999999)')->orderByRaw('coalesce(min_weight, 0)')->orderBy('name')))
            // Items (user, 19 Dec 2026: tidy like Measurements): a heading per sub-category (Tyre, Pipe, Air Compressor...),
            // inside it the sized items from the smallest to the biggest, then by the number a name starts with
            // (2 HP, 3 HP, 10 HP - not 10, 2, 3), then by name
            ->when(static::category() === Uom::ITEM, fn (Table $table) => $table
                ->groups([
                    Tables\Grouping\Group::make('sub_category')->label('Sub-category')->titlePrefixedWithLabel(false)
                        ->getTitleFromRecordUsing(fn (Uom $record) => trim((string) $record->sub_category) ?: 'Other'),
                ])
                ->defaultGroup('sub_category')
                ->defaultSort(fn (Builder $query) => $query
                    ->orderByRaw('cast(base_item as decimal(12,3))')->orderBy('base_item')
                    ->orderByRaw('coalesce(max_lwh, 999999999)')->orderByRaw('coalesce(max_length, 999999999)')
                    ->orderByRaw('coalesce(max_weight, 999999999)')->orderBy('name')))
            ->when(! in_array(static::category(), [Uom::MEASUREMENT, Uom::ITEM], true), fn (Table $table) => $table->defaultSort('name'))
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                // Delete only for a record without history (client, 16 Nov 2026); a used one is set Inactive instead
                \App\Support\RecordUsage::deleteAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUoms::route('/'),
            'create' => Pages\CreateUom::route('/create'),
            'view' => Pages\ViewUom::route('/{record}'),
            'edit' => Pages\EditUom::route('/{record}/edit'),
        ];
    }
}
