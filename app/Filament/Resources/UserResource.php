<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\Branch;
use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;

class UserResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page (user, 21 Oct 2026), not the menu
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Users';

    protected static bool $isScopedToTenant = false;

    /** Open to the roles ticked for "settings.users" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()
            ->whereDoesntHave('roles', fn (Builder $query) => $query->where('name', 'customer'))
            // a branch admin sees the staff of their companies only (user, 28 Oct 2026)
            ->when($user?->isBranchAdmin(), fn (Builder $q) => $q->whereHas('branches', fn (Builder $b) => $b->whereIn('branches.id', $user->accessibleBranchIds())));
    }

    /**
     * "Company access": the user works in exactly the companies picked. A branch admin changes only the companies
     * they manage themselves; the user's other companies stay.
     */
    public static function syncBranches(User $user, array $ids): void
    {
        $ids = array_map('intval', $ids);
        $mine = auth()->user()?->isBranchAdmin() ? auth()->user()->accessibleBranchIds() : null;
        $has = $user->branches()->pluck('branches.id')->map(fn ($id) => (int) $id);

        $removed = $has->reject(fn ($id) => in_array($id, $ids, true))
            ->when($mine !== null, fn ($c) => $c->intersect($mine))->values()->all();
        if ($removed) {
            $user->branches()->detach($removed);
            $user->companies()->detach(\App\Domains\MasterData\Models\Company::query()->whereIn('branch_id', $removed)->pluck('id')->all());
        }

        $hasDefault = $user->branches()->wherePivot('is_default', true)->exists();
        foreach (Branch::query()->whereIn('id', array_diff($ids, $has->all()))->orderBy('code')->get() as $branch) {
            $user->assignToBranch($branch, isDefault: ! $hasDefault);
            $hasDefault = true;
        }
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->required()->maxLength(255),
            // what the user types to sign in to the admin panel (user, 16 Nov 2026: the Staff ID, not the email)
            Forms\Components\TextInput::make('login_id')
                ->label('Staff ID')
                ->required()
                ->maxLength(60)
                ->regex('/^[A-Za-z0-9._-]+$/')
                ->validationMessages(['regex' => 'Use letters, numbers, dot, dash or underscore only (no spaces).'])
                ->dehydrateStateUsing(fn (?string $state) => User::normaliseLoginId((string) $state))
                ->unique(ignoreRecord: true)
                ->autocomplete('off'),
            Forms\Components\TextInput::make('email')->email()->maxLength(255)->unique(ignoreRecord: true),
            // Edit (user, 16 Nov 2026): the current password is shown as text with a "Change password" tick box; ticked,
            // the box to type a new one opens (shown as typed, not dots). The password is stored hashed; what is shown
            // is the encrypted copy kept when it was set on this page (password_readable) — none for an older one.
            Forms\Components\Group::make([
                // the current password in a read-only box, in the form's normal text (user, 16 Nov 2026)
                Forms\Components\TextInput::make('current_password')
                    ->label('Password')
                    ->readOnly()
                    ->dehydrated(false)
                    ->formatStateUsing(fn (?User $record) => $record?->password_readable)
                    ->placeholder('Not recorded · tick "Change password" to set a new one')
                    ->visible(fn (Forms\Get $get) => ! $get('change_password')),
                Forms\Components\TextInput::make('password')
                    ->label('New password')
                    ->autocomplete('off')
                    ->required()
                    ->dehydrated(fn (?string $state) => filled($state))
                    ->dehydrateStateUsing(fn (?string $state) => filled($state) ? Hash::make($state) : null)
                    ->visible(fn (Forms\Get $get) => (bool) $get('change_password')),
                Forms\Components\Checkbox::make('change_password')
                    ->label('Change password')
                    ->live()
                    ->dehydrated(false),
            ])->visible(fn (string $operation) => $operation === 'edit'),
            Forms\Components\TextInput::make('password')
                ->autocomplete('off')
                ->visible(fn (string $operation) => $operation === 'create')
                ->required(fn (string $operation) => $operation === 'create')
                ->dehydrated(fn (?string $state) => filled($state))
                ->dehydrateStateUsing(fn (?string $state) => filled($state) ? Hash::make($state) : null),
            Forms\Components\TextInput::make('phone')->tel()->maxLength(50),
            // the companies the user works in, on New and on Edit (client, 17 Nov 2026: the one picked on a new user
            // was not saved, and there was no place to change it). The pages load and save it (syncBranches).
            Forms\Components\Select::make('branch_ids')
                ->label('Company access')
                ->options(fn () => Branch::query()->where('is_active', true)
                    ->when(auth()->user()?->isBranchAdmin(), fn ($q) => $q->whereIn('id', auth()->user()->accessibleBranchIds()))
                    ->orderBy('code')->pluck('name', 'id'))
                ->multiple()
                // one company a user (user, 17 Nov 2026); only a super admin, who sees every company and branch, is
                // not held to one
                ->maxItems(fn (Forms\Get $get, ?User $record): ?int => static::picksSuperAdmin($get('role_id'), $record) ? null : 1)
                ->validationMessages(['max' => 'A user has one company only. Only a Super Admin can have more.'])
                ->searchable()
                // a super admin works in every company without one being picked
                ->required(fn (Forms\Get $get, ?User $record): bool => ! static::picksSuperAdmin($get('role_id'), $record))
                ->dehydrated(false),
            // the user's branch, a normal field beside the company (user, 17 Nov 2026: no "Sales ownership" box); it
            // carries the prefix of the documents. Compulsory, as the company, for everyone but a super admin
            Forms\Components\Select::make('sa_location_id')
                ->label('Branch')
                ->options(fn () => \App\Domains\MasterData\Models\SaLocation::query()->where('is_active', true)->orderBy('code')->get()
                    ->mapWithKeys(fn ($l) => [$l->id => $l->code.' — '.$l->name]))
                ->searchable()
                ->required(fn (Forms\Get $get, ?User $record): bool => ! static::picksSuperAdmin($get('role_id'), $record)),
            // one role a user (user, 16 Nov 2026: no more several roles). The field is not the relationship itself:
            // the pages load and save it (UserResource::staffRoleId / syncStaffRole), keeping a hidden role (driver,
            // customer) the account also has. Only a super admin gives the super admin role.
            Forms\Components\Select::make('role_id')
                ->label('Role')
                ->options(fn () => static::staffRoleOptions())
                ->native(false)
                // the role decides how many companies may be picked
                ->live()
                ->dehydrated(false)
                // an account that is only a driver or a portal customer has no staff role to pick
                ->required(fn (?User $record): bool => ! $record?->hasAnyRole(['customer', 'driver'])),
            // a user on a chart role that is not a sales one who also sells (user, 19 Dec 2026: sales staff sit on
            // logistics positions of the chart): still offered as a salesperson, with their customers and commission
            Forms\Components\Toggle::make('also_salesperson')
                ->label('Also a salesperson')
                ->dehydrated(false)
                ->visible(fn (Forms\Get $get): bool => filled($get('role_id'))
                    && ! in_array(\Spatie\Permission\Models\Role::query()->whereKey($get('role_id'))->value('name'), \App\Support\Permissions::actingAs(['salesperson', 'super_admin']), true)),
            // where the user shows on the Organisation Chart (user, 15 Dec 2026: no more typing names on the chart) -
            // picked here, the name is in that box by itself, and gone once the user is inactive
            Forms\Components\Select::make('org_chart_position')
                ->label('Organisation chart position')
                ->options(fn () => \App\Domains\MasterData\Models\OrgChart::positionOptions(\App\Domains\MasterData\Models\Company::query()->where('is_active', true)
                    ->when(! auth()->user()?->isSuperadmin(), fn ($q) => $q->whereIn('id', auth()->user()?->companies()->pluck('companies.id') ?? []))
                    ->orderBy('code')->get(['id', 'name'])))
                ->searchable()
                ->helperText('The user shows in this box of the Organisation Chart. Leave empty for a user who is not on the chart.'),
            Forms\Components\Toggle::make('is_active')->default(true),
            static::permissionsSection(),
        ]);
    }

    /**
     * "Permissions (this user only)" on the edit page (user, 13 Nov 2026): every action of Roles & Permission in a row,
     * as that page's grid, with a tick box — ticked = this user may do it. A box starts at what the user's roles give;
     * one that is changed is this user's own exception (allowed although the role is not, or removed although the role
     * is). Shown to those who may change roles and permissions; a super admin can always do everything, so there is
     * nothing to set. Loaded and saved by the EditUser page (the boxes are not columns of the user).
     */
    public static function permissionsSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('Permissions (this user only)')
            ->schema(fn (?User $record) => $record?->isSuperadmin() ? [] : [
                Forms\Components\ViewField::make('permission_effective')
                    ->hiddenLabel()
                    ->view('filament.forms.components.user-permissions')
                    ->viewData(['roleGrants' => $record ? \App\Support\Permissions::fromRoles($record) : []])
                    ->dehydrated(false),
            ])
            ->collapsible()
            ->collapsed(fn (?User $record) => ! $record || count(\App\Support\Permissions::overridesFor($record)) === 0)
            ->visible(fn (string $operation, ?User $record) => $operation === 'edit' && $record && \App\Support\Permissions::allows('settings.roles')
                && ! $record->hasAnyRole(['customer', 'driver']));
    }

    /** The Role picked on the form is the super admin's (or, with none picked yet, the account already is one). */
    public static function picksSuperAdmin(mixed $roleId, ?User $record = null): bool
    {
        if (filled($roleId)) {
            return \Spatie\Permission\Models\Role::query()->whereKey($roleId)->value('name') === 'super_admin';
        }

        return (bool) $record?->isSuperadmin();
    }

    /** The roles of the Role field: id => name as shown; never the hidden ones, the super admin only for a super admin. @return array<int, string> */
    public static function staffRoleOptions(): array
    {
        return \Spatie\Permission\Models\Role::query()
            ->whereNotIn('name', ['customer', 'driver', ...\App\Support\Permissions::retiredRoles()])
            ->when(! auth()->user()?->isSuperadmin(), fn ($q) => $q->where('name', '!=', 'super_admin'))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->map(fn (string $name) => \Illuminate\Support\Str::headline($name))
            ->all();
    }

    /** The user's staff role (the first, for an older account that has several). */
    public static function staffRoleId(User $user): ?int
    {
        // the salesperson role held next to another one is the "Also a salesperson" switch, not the user's role
        $id = $user->roles()->whereNotIn('name', ['customer', 'driver'])->orderByRaw("case when roles.name in ('salesperson', 'sales_team') then 1 else 0 end")->orderBy('roles.id')->value('roles.id');

        return $id ? (int) $id : null;
    }

    /** The user holds the salesperson role next to their own role. */
    public static function alsoSalesperson(User $user): bool
    {
        return $user->roles()->whereIn('name', self::SALES_ROLES)->exists() && $user->roles()->whereNotIn('name', ['customer', 'driver', ...self::SALES_ROLES])->exists();
    }

    /** The sales role held next to another role for "Also a salesperson": Sales Team of the client's list (30 Dec 2026), else the built-in one. */
    public const SALES_ROLES = ['sales_team', 'salesperson'];

    /** Gives the user the one staff role picked; their hidden roles (driver, customer) stay; no pick leaves the roles alone. */
    public static function syncStaffRole(User $user, mixed $roleId, bool $alsoSalesperson = false): void
    {
        if (blank($roleId) || ! array_key_exists((int) $roleId, static::staffRoleOptions())) {
            return;
        }

        $hidden = $user->roles()->whereIn('name', ['customer', 'driver'])->pluck('roles.id')->all();
        $wasHandler = $user->roles()->exists() ? $user->hasRole(User::ORDER_HANDLER_ROLES) : null;

        if ($alsoSalesperson) {
            $hidden[] = \Spatie\Permission\Models\Role::query()->where('guard_name', 'web')->where('name', 'sales_team')->value('id')
                ?? \Spatie\Permission\Models\Role::findOrCreate('salesperson', 'web')->id;
        }
        $user->roles()->sync(array_values(array_unique([...$hidden, (int) $roleId])));
        $user->unsetRelation('roles');
        \App\Support\Permissions::flush();

        // "Show in salesperson list" starts with the role (user, 28 Dec 2026): on for a salesperson or storekeeper,
        // off for any other role; it follows only when the role changes kind, so the admin's own choice is kept
        $isHandler = $user->hasRole(User::ORDER_HANDLER_ROLES);

        if ($wasHandler !== $isHandler) {
            $user->forceFill(['in_salesperson_list' => $isHandler])->saveQuietly();
        }
    }

    public static function table(Table $table): Table
    {
        // a click on a row opens its view page (user, 9 Dec 2026); Edit stays in the row's menu
        return $table->recordUrl(fn ($record): string => static::getUrl('view', ['record' => $record]))->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable()->wrap(),
            Tables\Columns\TextColumn::make('login_id')->label('Staff ID')->searchable()->sortable()->copyable()->weight('semibold')->placeholder('—'),
            // the password an admin set on this page, beside the Staff ID (user, 16 Nov 2026); "—" for one with no copy
            // (set before 16 Nov, or changed elsewhere). Only for those who may edit users, as on the edit form.
            Tables\Columns\TextColumn::make('password_readable')
                ->label('Password')
                ->getStateUsing(fn (User $record) => $record->password_readable)
                ->copyable()
                ->placeholder('—')
                ->visible(fn () => \App\Support\Permissions::allows('users.edit')),
            // the branch under the companies, the long switch labels on two lines: no sideways scroll at laptop width
            // (user, 19 Dec 2026: as Lorry Database)
            Tables\Columns\TextColumn::make('branches.code')
                ->label('Companies')
                ->badge()
                ->separator(',')
                ->description(fn (User $record) => $record->saLocation?->code ? 'Branch '.$record->saLocation->code : null),
            Tables\Columns\TextColumn::make('roles.name')
                ->label('Role')
                ->formatStateUsing(fn (?string $state) => \Illuminate\Support\Str::headline((string) $state))
                ->badge()
                ->separator(',')
                ->listWithLineBreaks(),
            Tables\Columns\IconColumn::make('is_active')->label(new \Illuminate\Support\HtmlString('Is<br>active'))->boolean(),
            // the Register Link user by user (user, 17 Nov 2026): a super admin allows or disables it — disabled, the user
            // has no "Register Link" button at the top of the page; and a button that copies a salesperson's own link
            Tables\Columns\ToggleColumn::make('register_link_enabled')
                ->label(new \Illuminate\Support\HtmlString('Allow<br>register link'))
                // a short message says it was saved (user, 24 Dec 2026)
                ->afterStateUpdated(fn (User $record, $state) => \Filament\Notifications\Notification::make()
                    ->title($record->name.': register link '.($state ? 'allowed' : 'not allowed'))->success()->send())
                ->visible(fn () => (bool) auth()->user()?->isSuperadmin()),
            // offered in the Salesperson selection fields or not (user, 19 Dec 2026). The switch works for every user,
            // whatever the role (user, 24 Dec 2026: it was locked for the roles that are not salespersons)
            Tables\Columns\ToggleColumn::make('in_salesperson_list')
                ->label(new \Illuminate\Support\HtmlString('Show in<br>salesperson list'))
                ->afterStateUpdated(fn (User $record, $state) => \Filament\Notifications\Notification::make()
                    ->title($record->name.': '.($state ? 'shown in' : 'hidden from').' the salesperson list')->success()->send())
                ->visible(fn () => (bool) auth()->user()?->isSuperadmin()),
            Tables\Columns\ViewColumn::make('register_link')
                ->label(new \Illuminate\Support\HtmlString('Register<br>link'))
                ->view('filament.tables.columns.user-register-link'),
        ])
            // the drivers are not listed: they have their own page, Drivers (user, 24 Dec 2026). Only the list leaves
            // them out; a driver's account still opens by its address
            ->modifyQueryUsing(fn (Builder $query) => $query->whereDoesntHave('roles', fn (Builder $q) => $q->where('name', 'driver')))
            // the Role filter is a dropdown beside the search box (ListUsers), not a filter card
            ->actions([
            // View beside Edit on every Master Data list (user, 16 Nov 2026): the record in a window, read-only
            Tables\Actions\ViewAction::make(),
            Tables\Actions\EditAction::make(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'view' => Pages\ViewUser::route('/{record}'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
