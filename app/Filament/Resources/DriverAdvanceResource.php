<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Models\DriverAdvance;
use App\Domains\MasterData\Models\Driver;
use App\Filament\Resources\DriverAdvanceResource\Pages;
use App\Support\CurrentCompany;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Advance (user, 12 Dec 2026): under Subcon Loans, a page to record only - which driver took how much in advance,
 * when, how it was paid out and how much was paid back. Nothing else in the system reads it. The list exports to Excel.
 */
class DriverAdvanceResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission. */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = DriverAdvance::class;

    // the company is set and filtered here
    protected static bool $isScopedToTenant = false;

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->when(CurrentCompany::id(), fn ($query, $id) => $query->where('company_id', $id));
    }

    protected static ?string $slug = 'advances';

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Advance';

    /** Hidden from the menu for now (user, 19 Dec 2026: not in use yet); the page and its records are kept. */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = 'advance';

    protected static ?string $pluralModelLabel = 'Advance';

    protected static ?int $navigationSort = 28;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\DatePicker::make('advance_date')->label('Date')->default(now())->required(),
            Forms\Components\Select::make('driver_id')
                ->label('Driver')
                ->required()
                ->options(fn () => Driver::query()
                    ->when(CurrentCompany::id(), fn ($q, $id) => $q->where(fn ($w) => $w->where('company_id', $id)->orWhereNull('company_id')))
                    ->orderBy('name')->pluck('name', 'id'))
                ->searchable(),
            Forms\Components\Hidden::make('driver_name')
                ->dehydrateStateUsing(fn (Forms\Get $get, $state) => (string) (Driver::query()->whereKey($get('driver_id'))->value('name') ?? $state)),
            Forms\Components\TextInput::make('amount')->label('Advance amount')->numeric()->minValue(0.01)->prefix('RM')->required(),
            Forms\Components\TextInput::make('repaid_amount')->label('Paid back')->numeric()->minValue(0)->prefix('RM')->default(0)->lte('amount'),
            Forms\Components\Select::make('paid_by')->label('Paid by')->options(DriverAdvance::PAID_BY)->default('cash'),
            Forms\Components\TextInput::make('reference')->label('Reference no.')->maxLength(255),
            Forms\Components\TextInput::make('reason')->maxLength(255)->columnSpanFull(),
            Forms\Components\Textarea::make('remarks')->rows(2)->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        $rm = fn ($state) => 'RM '.number_format((float) $state, 2);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['creator:id,name']))
            ->columns([
                Tables\Columns\TextColumn::make('advance_date')->label('Date')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('driver_name')->label('Driver')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('reason')->wrap()->searchable()->placeholder('—'),
                // the reference no. under how it was paid (tables stay narrow)
                Tables\Columns\TextColumn::make('paid_by')->label('Paid by')->formatStateUsing(fn ($state) => DriverAdvance::PAID_BY[$state] ?? $state)
                    ->description(fn (DriverAdvance $record) => $record->reference)->placeholder('—'),
                Tables\Columns\TextColumn::make('amount')->label('Advance')->formatStateUsing($rm)->alignEnd()->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Total')->formatStateUsing($rm)),
                Tables\Columns\TextColumn::make('repaid_amount')->label('Paid back')->formatStateUsing($rm)->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Total')->formatStateUsing($rm)),
                Tables\Columns\TextColumn::make('balance')->label('Balance')->state(fn (DriverAdvance $record) => $record->balance())->formatStateUsing($rm)->alignEnd()->weight('bold')
                    ->color(fn (DriverAdvance $record) => $record->balance() > 0 ? 'danger' : 'success'),
                Tables\Columns\TextColumn::make('remarks')->wrap()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('creator.name')->label('Recorded by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('advance_date', 'desc')
            ->actions([
                Tables\Actions\EditAction::make()->modalWidth('2xl'),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListDriverAdvances::route('/')];
    }
}
