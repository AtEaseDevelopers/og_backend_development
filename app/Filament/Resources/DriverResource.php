<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\Driver;
use App\Filament\Resources\DriverResource\Pages;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Hash;

class DriverResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "masterdata.fleet" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = Driver::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-user';
    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page (user, 21 Oct 2026), not the menu
    protected static bool $shouldRegisterNavigation = false;
    protected static ?int $navigationSort = 3;

    /**
     * Another driver of the company with the same IC (dashes and spaces aside), or with the same name.
     * Two drivers may share a name only when both have an IC and the ICs differ: they are two people.
     */
    public static function duplicate(string $by, ?string $name, ?string $ic, $companyId, ?int $ignoreId = null): ?Driver
    {
        $plain = fn (?string $v) => mb_strtoupper(str_replace(['-', ' '], '', (string) $v));
        $name = mb_strtoupper(trim((string) $name));
        $ic = $plain($ic);
        if ($by === 'ic' ? $ic === '' : $name === '') {
            return null;
        }

        return Driver::query()
            ->when($companyId, fn ($q, $id) => $q->where('company_id', $id))
            ->when($ignoreId, fn ($q, $id) => $q->whereKeyNot($id))
            ->get(['id', 'code', 'name', 'ic_number'])
            ->first(fn (Driver $d) => $by === 'ic'
                ? $plain($d->ic_number) === $ic
                : mb_strtoupper(trim($d->name)) === $name && ($ic === '' || $plain($d->ic_number) === '' || $plain($d->ic_number) === $ic));
    }

    public static function form(Form $form): Form
    {
        // the driver list's columns (user, 21 Oct 2026): driver, lorry company and lorry, attendant
        return $form->schema([
            Forms\Components\Hidden::make('company_id')->default(fn () => \App\Support\CurrentCompany::id())->required(),
            Forms\Components\Hidden::make('branch_id')->default(fn () => \App\Support\CurrentCompany::branchId()),
            Forms\Components\Section::make('Driver')->schema([
                Forms\Components\Placeholder::make('branch_label')->label('Company')
                    ->content(fn () => \App\Support\CurrentBranch::get()?->getFilamentName() ?? '—'),
                Forms\Components\TextInput::make('code')->maxLength(50),
                // a driver keyed in twice is caught on its name and its IC (client, 17 Nov 2026)
                Forms\Components\TextInput::make('name')->label('Driver Name')->required()->maxLength(255)
                    ->rule(fn (Get $get, ?Driver $record) => function ($attribute, $value, $fail) use ($get, $record) {
                        if ($same = static::duplicate('name', $value, $get('ic_number'), $get('company_id'), $record?->id)) {
                            $fail('This driver name is already in the list'.($same->code ? " (code {$same->code})" : '').'. Open that driver instead of adding it again.');
                        }
                    }),
                Forms\Components\TextInput::make('ic_number')->label('Driver IC')->maxLength(30)
                    ->rule(fn (Get $get, ?Driver $record) => function ($attribute, $value, $fail) use ($get, $record) {
                        if ($same = static::duplicate('ic', $get('name'), $value, $get('company_id'), $record?->id)) {
                            $fail("This IC is already used by the driver {$same->name}.");
                        }
                    }),
                Forms\Components\TextInput::make('phone')->label('Driver Phone Number')->tel()->maxLength(50),
                Forms\Components\TextInput::make('emergency_contact')->label('Driver Emergency Contact')->maxLength(150)->placeholder('e.g. 0197878888 (WIFE)'),
                Forms\Components\Textarea::make('address')->label('Driver Address')->rows(2)->columnSpanFull(),
                Forms\Components\Select::make('type')->options([
                    'internal' => 'Internal',
                    'external' => 'External',
                    'subcontractor' => 'Subcontractor',
                ])->default('internal'),
                Forms\Components\Toggle::make('is_active')->default(true)->inline(false),
            ])->columns(3),
            Forms\Components\Section::make('Lorry')
                ->description('The lorry number, type and tonne also fill the lorry in Master Data → Lorry Database (created if new) with this driver as its default driver.')
                ->schema([
                    // picked from Master Data → Lorry Companies (user, 28 Oct 2026); lorry groups are no longer used (13 Nov 2026)
                    Forms\Components\Select::make('lorry_company_id')
                        ->label('Lorry Company')
                        ->options(fn () => \App\Domains\MasterData\Models\LorryCompany::query()->where('is_active', true)
                            ->when(\App\Support\CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                            ->orderBy('name')->get()->mapWithKeys(fn ($c) => [$c->id => $c->label()]))
                        ->searchable()
                        ->helperText('Add one in Master Data → Lorry Companies.'),
                    Forms\Components\TextInput::make('lorry_number')->label('Lorry Number')->maxLength(30)->placeholder('e.g. JCM 6456'),
                    Forms\Components\TextInput::make('lorry_type')->label('Lorry Type')->maxLength(50)->placeholder('e.g. 24FT'),
                    Forms\Components\TextInput::make('tonnage')->label('Tonne')->numeric()->minValue(0),
                ])->columns(4),
            Forms\Components\Section::make('Attendant')
                ->description('Leave blank when the lorry has no attendant.')
                ->schema([
                    Forms\Components\TextInput::make('attendant_name')->label('Attendant Name')->maxLength(150),
                    Forms\Components\TextInput::make('attendant_ic')->label('Attendant IC')->maxLength(30),
                    Forms\Components\TextInput::make('attendant_phone')->label('Attendant Phone Number')->tel()->maxLength(50),
                    Forms\Components\TextInput::make('attendant_emergency_contact')->label('Attendant Emergency Contact')->maxLength(150),
                    Forms\Components\Textarea::make('attendant_address')->label('Attendant Address')->rows(2)->columnSpanFull(),
                ])->columns(4),
            Forms\Components\Section::make('Driver app login')
                ->description('Email and password for the driver mobile app. Leave the password blank when editing to keep the current one.')
                ->schema([
                    Forms\Components\TextInput::make('login_email')
                        ->label('Email')
                        ->email()
                        ->maxLength(255)
                        ->dehydrated(false)
                        ->unique(
                            table: 'users',
                            column: 'email',
                            ignorable: fn (?Driver $record) => $record
                                ? User::query()->where('driver_id', $record->id)->first()
                                : null,
                        ),
                    Forms\Components\TextInput::make('login_password')
                        ->label('Password')
                        ->password()
                        ->revealable()
                        ->dehydrated(false)
                        ->required(fn (Get $get, string $operation): bool => $operation === 'create' && filled($get('login_email')))
                        ->helperText('Required when an email is entered on a new driver.'),
                ])->columns(2),
        ]);
    }

    public static function syncLogin(Driver $driver, ?string $email, ?string $password): void
    {
        $email = trim((string) $email);

        if ($email === '') {
            return;
        }

        $user = User::query()->where('driver_id', $driver->id)->first()
            ?? User::query()->where('email', $email)->first()
            ?? new User();

        if ($user->exists && $user->driver_id && (int) $user->driver_id !== (int) $driver->id) {
            return;
        }

        $user->fill([
            'name' => $driver->name,
            'email' => $email,
            'is_active' => (bool) $driver->is_active,
            'phone' => $driver->phone,
            'driver_id' => $driver->id,
        ]);

        if (filled($password)) {
            $user->password = Hash::make($password);
        }

        if (! $user->exists && blank($user->password)) {
            return;
        }

        $user->save();

        if (! $user->hasRole('driver')) {
            $user->assignRole('driver');
        }

        if ($driver->branch) {
            $user->assignToBranch($driver->branch, true);
        }
    }

    /**
     * The driver's lorry (number, type, tonne) in Master Data → Lorries: the lorry with that number (spaces and case
     * ignored) is updated, else created; this driver is its default driver. Tonne is kept as capacity in kg.
     */
    public static function syncLorry(\App\Domains\MasterData\Models\Driver $driver): void
    {
        $number = trim((string) $driver->lorry_number);

        if ($number === '') {
            return;
        }

        $lorry = \App\Domains\MasterData\Models\Lorry::query()
            ->whereRaw("REPLACE(UPPER(registration_no), ' ', '') = ?", [strtoupper(preg_replace('/\s+/', '', $number))])
            ->first();
        $fields = array_filter([
            'type' => filled($driver->lorry_type) ? (string) $driver->lorry_type : null,
            'capacity' => $driver->tonnage !== null ? round((float) $driver->tonnage * 1000, 2) : null,
            'lorry_company_id' => $driver->lorry_company_id ?: null,
        ], fn ($value) => $value !== null) + ['default_driver_id' => $driver->id];

        if ($lorry) {
            $lorry->update($fields);

            return;
        }

        \App\Domains\MasterData\Models\Lorry::query()->create($fields + [
            'company_id' => $driver->company_id,
            'branch_id' => $driver->branch_id,
            'registration_no' => $number,
            'status' => 'available',
            'is_active' => true,
        ]);
    }

    public static function table(Table $table): Table
    {
        // a click on a row opens its view page (user, 9 Dec 2026); Edit stays in the row's menu
        return $table->recordUrl(fn ($record): string => static::getUrl('view', ['record' => $record]))->columns([
            // one search box finds a driver by any of these (client, 16 Nov 2026): code, name, phone, IC, lorry no.,
            // lorry company (name or code), attendant name or phone
            Tables\Columns\TextColumn::make('code')->searchable(),
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('phone')->searchable(),
            Tables\Columns\TextColumn::make('ic_number')->label('IC')->searchable()->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('lorry_number')->label('Lorry')->searchable()->description(fn ($record) => collect([$record->lorry_type, $record->tonnage !== null ? rtrim(rtrim(number_format((float) $record->tonnage, 2), '0'), '.').' t' : null])->filter()->implode(' · ') ?: null)->placeholder('—')->searchable(),
            Tables\Columns\TextColumn::make('lorry_company')->label('Lorry company')->searchable(['lorry_company', 'lorry_company_code'])->description(fn ($record) => $record->lorry_company_code)->placeholder('—')->toggleable(),
            Tables\Columns\TextColumn::make('attendant_name')->label('Attendant')->searchable(['attendant_name', 'attendant_phone'])->description(fn ($record) => $record->attendant_phone)->placeholder('—')->toggleable(),
            Tables\Columns\TextColumn::make('type')->badge(),
            Tables\Columns\IconColumn::make('is_active')->boolean(),
        ])->actions([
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
            'index' => Pages\ListDrivers::route('/'),
            'create' => Pages\CreateDriver::route('/create'),
            'view' => Pages\ViewDriver::route('/{record}'),
            'edit' => Pages\EditDriver::route('/{record}/edit'),
        ];
    }
}
