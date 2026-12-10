<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\SaLocation;
use App\Filament\Resources\SaLocationResource\Pages;
use App\Support\CurrentCompany;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Section A / H: SA locations with their CSN prefix. */
class SaLocationResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    protected static ?string $model = SaLocation::class;

    protected static bool $isScopedToTenant = false;

    // Master Data → Company pages (user, 28 Oct 2026): super_admin every company, branch_admin their companies only
    /** Open to the roles ticked for "masterdata.company" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()->when($user?->isBranchAdmin(), fn ($q) => $q->whereIn('branch_id', $user->accessibleBranchIds()));
    }

    protected static ?string $navigationIcon = 'heroicon-o-map-pin';

    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page (user, 21 Oct 2026), not the menu
    protected static bool $shouldRegisterNavigation = false;

    // a company's branches (user, 25 Oct 2026: called Branch, no longer SA location)
    protected static ?string $navigationLabel = 'Branches';

    protected static ?int $navigationSort = 12;

    protected static ?string $modelLabel = 'branch';

    protected static ?string $pluralModelLabel = 'branches';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->schema([
                Forms\Components\Select::make('branch_id')
                    ->label('Company')
                    ->options(fn () => Branch::query()->where('is_active', true)->orderBy('code')->get()->mapWithKeys(fn (Branch $b) => [$b->id => $b->code.' — '.$b->name]))
                    ->default(fn () => CurrentCompany::branchId())
                    ->required(),
                Forms\Components\TextInput::make('code')->required()->maxLength(20)->helperText('Unique within the company'),
                Forms\Components\TextInput::make('name')->required()->maxLength(120),
                Forms\Components\TextInput::make('csn_prefix')
                    ->label('CSN location code')
                    ->required()
                    ->maxLength(4)
                    ->helperText('2 letters (KL, SA, MK, KG, PK, PP, PA, JB) · CSN numbers: KL → KL-261000001 (year, month, running number)'),
                // the branch is the store a consignor brings the goods to: this address is the Store order's pickup location
                Forms\Components\Textarea::make('address')
                    ->helperText('Also the store address: a Store order from this branch uses it as the pickup location.')
                    ->columnSpanFull(),
                // the branch's own letterhead (user, 10 Dec 2026): the top of the Job Sheet PDF only
                Forms\Components\Textarea::make('letterhead')
                    ->label('Letterhead')
                    ->rows(4)
                    ->helperText('Printed at the top of the Job Sheet PDF only, for a job of this branch. First line = the name in bold; the next lines (registration no., address, tel) under it. Empty = the company name, as before.')
                    ->columnSpanFull(),
                Forms\Components\Toggle::make('is_active')->default(true),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // a click on a row opens its view page (user, 9 Dec 2026); Edit stays in the row's menu
            ->recordUrl(fn ($record): string => static::getUrl('view', ['record' => $record]))
            ->columns([
                Tables\Columns\TextColumn::make('code')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->searchable(),
                Tables\Columns\TextColumn::make('branch.code')->label('Company')->badge(),
                Tables\Columns\TextColumn::make('csn_prefix')->label('CSN prefix')->badge()->color('info'),
                Tables\Columns\TextColumn::make('salespersons_count')->counts('salespersons')->label('Salespersons'),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
            ])
            ->defaultSort('code')
            ->filters([
                Tables\Filters\SelectFilter::make('branch_id')->label('Company')->relationship('branch', 'name'),
            ])
            ->actions([Tables\Actions\ViewAction::make(), Tables\Actions\EditAction::make(), \App\Support\RecordUsage::deleteAction()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSaLocations::route('/'),
            'create' => Pages\CreateSaLocation::route('/create'),
            'view' => Pages\ViewSaLocation::route('/{record}'),
            'edit' => Pages\EditSaLocation::route('/{record}/edit'),
        ];
    }
}
