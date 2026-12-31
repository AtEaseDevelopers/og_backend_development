<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Store;
use App\Filament\Resources\StoreResource\Pages;
use App\Support\CurrentCompany;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Stores of each branch (Create order → Consignor → Store). */
class StoreResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "masterdata.transfer_stores" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = Store::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page (user, 21 Oct 2026), not the menu
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $navigationLabel = 'Stores';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'store';

    /** The current company's stores. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->when(CurrentCompany::id(), fn (Builder $q, $id) => $q->where('company_id', $id));
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Store')->schema([
                Forms\Components\Select::make('branch_id')
                    ->label('Company')
                    ->options(fn () => Branch::query()->where('is_active', true)->orderBy('code')->get()->mapWithKeys(fn (Branch $b) => [$b->id => $b->code.' — '.$b->name]))
                    ->default(fn () => CurrentCompany::branchId())
                    ->live()
                    ->required(),
                // a branch has several stores (user, 28 Oct 2026)
                Forms\Components\Select::make('sa_location_id')
                    ->label('Branch')
                    ->options(fn (Forms\Get $get) => \App\Domains\MasterData\Models\SaLocation::query()->where('is_active', true)
                        ->when($get('branch_id'), fn ($q, $id) => $q->where('branch_id', $id))
                        ->orderBy('code')->get()->mapWithKeys(fn ($l) => [$l->id => $l->csn_prefix.' — '.$l->name]))
                    ->searchable()
                    ->required(),
                Forms\Components\TextInput::make('code')->maxLength(30),
                Forms\Components\TextInput::make('name')->label('Store name')->required()->maxLength(255),
                Forms\Components\Select::make('location_id')
                    ->label('From (price list location)')
                    ->options(fn () => Location::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                Forms\Components\Textarea::make('address')->label('Address (pickup location)')->rows(3)->columnSpanFull(),
                Forms\Components\TextInput::make('pic_name')->label('PIC name')->maxLength(255),
                Forms\Components\TextInput::make('pic_phone')->label('Contact number')->tel()->maxLength(50),
                // the transfer code a Self Collection order to this store takes (client, 31 Dec 2026: JB Store JO ...);
                // empty = code O
                Forms\Components\Select::make('own_collection_code')
                    ->label('Own collection code')
                    ->options(fn () => \App\Domains\MasterData\Models\TransferCode::query()->withoutGlobalScopes()->where('is_active', true)->orderBy('code')->pluck('code', 'code')->all())
                    ->searchable()
                    ->placeholder('O'),
                Forms\Components\Toggle::make('is_active')->label('Active')->default(true),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // a click on a row opens its view page (user, 9 Dec 2026); Edit stays in the row's menu
            ->recordUrl(fn ($record): string => static::getUrl('view', ['record' => $record]))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Store')->description(fn (Store $s) => $s->code)->searchable(['name', 'code'])->sortable(),
                Tables\Columns\TextColumn::make('saLocation.name')->label('Branch')->badge()->sortable()->placeholder('—'),
                Tables\Columns\TextColumn::make('branch.name')->label('Company')->badge()->sortable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('address')->wrap()->limit(80)->placeholder('—'),
                Tables\Columns\TextColumn::make('pic_name')->label('PIC')->placeholder('—')->sortable(),
                Tables\Columns\TextColumn::make('pic_phone')->label('Contact number')->placeholder('—'),
                Tables\Columns\TextColumn::make('location.name')->label('From')->placeholder('—')->sortable(),
                Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('name')
            ->actions([Tables\Actions\ViewAction::make(), Tables\Actions\EditAction::make(), \App\Support\RecordUsage::deleteAction()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStores::route('/'),
            'create' => Pages\CreateStore::route('/create'),
            'view' => Pages\ViewStore::route('/{record}'),
            'edit' => Pages\EditStore::route('/{record}/edit'),
        ];
    }
}
