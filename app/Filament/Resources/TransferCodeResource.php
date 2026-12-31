<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\TransferCode;
use App\Filament\Resources\TransferCodeResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TransferCodeResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "masterdata.transfer_stores" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = TransferCode::class;

    protected static bool $isScopedToTenant = false;


    protected static ?string $navigationIcon = 'heroicon-o-qr-code';

    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page (user, 21 Oct 2026), not the menu
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $navigationLabel = 'Transfer Codes';

    protected static ?int $navigationSort = 54;

    public static function form(Form $form): Form
    {
        return $form->schema([
            // unique within the opened company (each company has its own codes, user 26 Nov 2026)
            Forms\Components\TextInput::make('code')->required()->maxLength(50)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (\Illuminate\Validation\Rules\Unique $rule) => $rule->where('company_id', \App\Support\CurrentCompany::id())),
            Forms\Components\TextInput::make('name')->required()->maxLength(120),
            // no Destination branch field (user, 9 Dec 2026: not used); a value saved before is kept
            Forms\Components\Select::make('type')
                ->options(\App\Domains\MasterData\Models\TransferCode::TYPES)
                ->required()
                ->default('transfer'),
            // the commission share of the code (client's sheet, user 2 Dec 2026): of the CSN amount before tax
            Forms\Components\TextInput::make('main_lorry_percent')
                ->label('Main lorry %')
                ->numeric()->minValue(0)->maxValue(100)->suffix('%'),
            Forms\Components\TextInput::make('sub_lorry_percent')
                ->label('Sub lorry / agency %')
                ->numeric()->minValue(0)->maxValue(100)->suffix('%'),
            // the company's share on the client's sheet (user, 9 Dec 2026); with the two lorry shares at most 100
            Forms\Components\TextInput::make('company_percent')
                ->label('Company %')
                ->numeric()->minValue(0)->maxValue(100)->suffix('%')
                ->rule(fn (Forms\Get $get) => function (string $attribute, $value, \Closure $fail) use ($get): void {
                    if ((float) $value + (float) $get('main_lorry_percent') + (float) $get('sub_lorry_percent') > 100.005) {
                        $fail('Main lorry %, Sub lorry / agency % and Company % are more than 100 together.');
                    }
                }),
            // a second set of shares for a CSN whose sales amount is more than an amount (client's sheet, 31 Dec 2026:
            // JO 40 / 40 / 20, more than RM 200 80 / 20 / -)
            Forms\Components\TextInput::make('over_amount')
                ->label('Sales amount more than')
                ->numeric()->minValue(0)->prefix('RM')->live(onBlur: true),
            Forms\Components\TextInput::make('over_main_lorry_percent')
                ->label('Then main lorry %')
                ->numeric()->minValue(0)->maxValue(100)->suffix('%')
                ->visible(fn (Forms\Get $get) => filled($get('over_amount')))
                ->required(fn (Forms\Get $get) => filled($get('over_amount'))),
            Forms\Components\TextInput::make('over_sub_lorry_percent')
                ->label('Then sub lorry / agency %')
                ->numeric()->minValue(0)->maxValue(100)->suffix('%')
                ->visible(fn (Forms\Get $get) => filled($get('over_amount'))),
            Forms\Components\TextInput::make('over_company_percent')
                ->label('Then company %')
                ->numeric()->minValue(0)->maxValue(100)->suffix('%')
                ->visible(fn (Forms\Get $get) => filled($get('over_amount')))
                ->rule(fn (Forms\Get $get) => function (string $attribute, $value, \Closure $fail) use ($get): void {
                    if ((float) $value + (float) $get('over_main_lorry_percent') + (float) $get('over_sub_lorry_percent') > 100.005) {
                        $fail('The three percentages are more than 100 together.');
                    }
                }),
            Forms\Components\Toggle::make('goods_rate_applies')
                ->label('Main lorry: then × the goods rate')
                ->default(true),
            // not every code needs a subsheet (client, 8 Dec 2026): ticked = a CSN given this code and put on a lorry
            // gets one subsheet of the code by itself, waiting for its own lorry
            Forms\Components\Toggle::make('auto_subsheet')
                ->label('Auto create subsheet')
                ->visible(fn (Forms\Get $get) => $get('type') !== 'incoming')
                ->default(false),
            // the staff of this code: they assign its subsheets to a lorry (CSN page → Assign subsheets to lorry)
            Forms\Components\Select::make('staff')
                ->label('Staff')
                ->relationship('staff', 'name', fn (Builder $query) => $query
                    ->where('is_active', true)
                    ->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('name', ['customer', 'driver']))
                    ->orderBy('name'))
                ->multiple()
                ->searchable()
                ->preload()
                ->columnSpanFull(),
            Forms\Components\Toggle::make('is_active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // a click on a row opens its view page (user, 9 Dec 2026); Edit stays in the row's menu
            ->recordUrl(fn ($record): string => static::getUrl('view', ['record' => $record]))
            ->columns([
                // values stacked in a cell so the table needs no sideways scroll at laptop width (user, 19 Dec 2026: as Lorry Database)
                Tables\Columns\TextColumn::make('code')->searchable(['code', 'name'])->sortable()->wrap()
                    ->description(fn ($record) => $record->name),
                // no Company column (user, 26 Nov 2026); the destination company stays on the form
                Tables\Columns\TextColumn::make('type')->badge()->formatStateUsing(fn ($state) => \App\Domains\MasterData\Models\TransferCode::TYPES[$state] ?? ucfirst((string) $state)),
                Tables\Columns\TextColumn::make('main_lorry_percent')->label('Main lorry %')->suffix('%')->placeholder('—')
                    ->description(fn ($record) => collect(['Sub lorry' => $record->sub_lorry_percent, 'Company' => $record->company_percent])
                        ->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v, $k) => $k.' '.rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.').'%')->implode(' · ') ?: null),
                Tables\Columns\IconColumn::make('auto_subsheet')->label('Auto subsheet')->boolean()->toggleable(),
                Tables\Columns\TextColumn::make('staff.name')->label('Staff')->listWithLineBreaks()->limitList(3)->expandableLimitedList()->wrap()->placeholder('—'),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
            ])
            ->actions([
                // View beside Edit on every Master Data list (user, 16 Nov 2026): the record in a window, read-only
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                // Delete only for a record without history (client, 16 Nov 2026); a used one is set Inactive instead
                \App\Support\RecordUsage::deleteAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageTransferCodes::route('/'),
            'view' => Pages\ViewTransferCode::route('/{record}'),
        ];
    }
}
