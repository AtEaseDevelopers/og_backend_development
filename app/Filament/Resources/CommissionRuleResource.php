<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\CommissionRule;
use App\Filament\Resources\CommissionRuleResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CommissionRuleResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "commission.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = CommissionRule::class;

    protected static bool $isScopedToTenant = false;


    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationGroup = 'Commission';

    protected static ?string $navigationLabel = 'Commission Rules';

    protected static ?int $navigationSort = 31;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('source_branch_id')
                ->relationship('sourceBranch', 'name')
                ->nullable()
                ->helperText('Leave empty for all companies'),
            Forms\Components\TextInput::make('name')->required(),
            // lorry type and route removed from the rule (user, 15 Oct 2026); rules match by branch only
            Forms\Components\Select::make('split_type')
                ->options([
                    'single' => 'Single driver',
                    'split_2' => 'Split 2',
                    'split_3' => 'Split 3',
                    'split_4' => 'Split 4',
                ])
                ->required()
                ->live()
                ->default('single'),
            // the drivers' commission (80%: the other 20% is O&G's); shared equally by the drivers after any
            // Pickup driver's fixed amount (user, 20 Oct 2026)
            Forms\Components\TextInput::make('rate_percent')
                ->numeric()
                ->required()
                ->default(80)
                ->suffix('% of freight')
                ->helperText('The drivers\' commission. A Pickup driver\'s fixed amount is taken first; the rest is shared equally (e.g. 2 drivers: half each).'),
            Forms\Components\Toggle::make('is_active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable(),
                Tables\Columns\TextColumn::make('sourceBranch.code')->label('Company')->placeholder('All'),
                Tables\Columns\TextColumn::make('split_type')->badge(),
                Tables\Columns\TextColumn::make('rate_percent')->suffix('%'),
                // what the rule applies, in plain figures (user, 8 Dec 2026): the drivers' share and O&G's share of
                // the freight, and each driver's part when it is shared
                Tables\Columns\TextColumn::make('applies')
                    ->label('Applies')
                    ->state(fn (CommissionRule $record): string => 'Drivers '.static::percent((float) $record->rate_percent).' · O&G '.static::percent(100 - (float) $record->rate_percent))
                    ->description(function (CommissionRule $record): ?string {
                        $drivers = match ($record->split_type) { 'split_2' => 2, 'split_3' => 3, 'split_4' => 4, default => 1 };

                        return $drivers > 1 ? $drivers.' drivers: '.static::percent((float) $record->rate_percent / $drivers).' each' : null;
                    }),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ]);
    }

    /** 72% / 12.5%: no needless decimals. */
    protected static function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'%';
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getEloquentQuery();
        $companyId = \App\Support\CurrentCompany::id();
        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->whereNull('company_id')->orWhere('company_id', $companyId);
            });
        }

        return $query;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCommissionRules::route('/'),
        ];
    }
}
