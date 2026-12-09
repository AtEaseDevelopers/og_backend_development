<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\DropOffMinCharge;
use App\Enums\DropOffType;
use App\Filament\Resources\DropOffMinChargeResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Section B: minimum charge per destination drop-off type (formula pending O&G confirmation). */
class DropOffMinChargeResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "masterdata.products" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = DropOffMinCharge::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page (user, 21 Oct 2026), not the menu
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $navigationLabel = 'Drop-off Min Charges';

    protected static ?int $navigationSort = 13;

    protected static ?string $modelLabel = 'drop-off minimum charge';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->schema([
                // per company (user, 28 Oct 2026): the row belongs to the company switched to at the top
                Forms\Components\Hidden::make('branch_id')->default(fn () => \App\Support\CurrentCompany::branchId()),
                Forms\Components\Select::make('drop_off_type')
                    ->options(DropOffType::options())
                    ->required(),
                Forms\Components\TextInput::make('minimum_charge')->numeric()->prefix('RM')->required(),
                Forms\Components\Toggle::make('is_active')->default(true),
                Forms\Components\TextInput::make('remarks')->columnSpanFull(),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // a click on a row opens its view page (user, 9 Dec 2026); Edit stays in the row's menu
            ->recordUrl(fn ($record): string => static::getUrl('view', ['record' => $record]))
            ->columns([
                // no Company column (the list is already the company's own rows) and no Remarks column (user, 9 Dec 2026)
                Tables\Columns\TextColumn::make('drop_off_type')->badge(),
                Tables\Columns\TextColumn::make('minimum_charge')->money('MYR'),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
            ])
            ->actions([Tables\Actions\ViewAction::make(), Tables\Actions\EditAction::make(), \App\Support\RecordUsage::deleteAction()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDropOffMinCharges::route('/'),
            'create' => Pages\CreateDropOffMinCharge::route('/create'),
            'view' => Pages\ViewDropOffMinCharge::route('/{record}'),
            'edit' => Pages\EditDropOffMinCharge::route('/{record}/edit'),
        ];
    }
}
