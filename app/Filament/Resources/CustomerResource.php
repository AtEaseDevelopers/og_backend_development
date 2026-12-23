<?php

namespace App\Filament\Resources;

use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Enums\DropOffType;
use App\Support\UomPriceRows;
use Illuminate\Support\Carbon;
use App\Filament\Resources\CustomerResource\Pages;
use App\Filament\Resources\CustomerResource\Schemas\CustomerForm;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CustomerResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "customers.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = Customer::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page (user, 21 Oct 2026), not the menu
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'company_name';

    public static function form(Form $form): Form
    {
        return CustomerForm::configure($form);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            // the details on one tab, a section per part as on the form (user, 25 Oct 2026); special prices on their own tab
            // ?tab=special-price opens the Special price tab (user, 26 Nov 2026: from the Quotation list's search)
            Infolists\Components\Tabs::make('Customer')->activeTab(fn () => request()->query('tab') === 'special-price' ? 2 : 1)->tabs([
                Infolists\Components\Tabs\Tab::make('Details')->schema([
                    // compact cards side by side, label beside value (user, 25 Oct 2026), so the page needs little scrolling
                    Infolists\Components\ViewEntry::make('compact_style')->hiddenLabel()->view('filament.infolists.customer-compact-style')->columnSpanFull(),
                    // the view page keeps its cards (user, 16 Nov 2026: one panel read as confusing here; the one-panel layout
                    // is the edit form's only)
                    // left and right, as the client's document (user, 26 Nov 2026): Account on the left, its fields one under
                    // the other in the document's order; Credit term and Notes on the right
                    Infolists\Components\Grid::make(['default' => 1, 'lg' => 2])->extraAttributes(['class' => 'cv-compact'])->schema([
                    // the cards follow the client's Customer Master Data V2 (user, 16 Nov 2026): Account (with the billing
                    // address, contact and tax of the account), Credit term, Notes
                    // THREE cards, as the client's Customer Master Data V2 (client, 23 Nov 2026: it still showed six): the
                    // billing address, contact and tax fields are in Account; no E-invoice buyer card (it repeated the
                    // billing address and TIN) and no Charge SST (it follows the SST tax code)
                    Infolists\Components\Group::make([
                    Infolists\Components\Section::make('Account')->icon('heroicon-o-identification')->schema(static::cardSchema('account', [
                        Infolists\Components\TextEntry::make('code')->label('Debtor account code'),
                        Infolists\Components\TextEntry::make('default_order_type')->label('Debtor type')->badge()
                            ->state(fn (Customer $record) => CustomerForm::debtorTypes()[$record->default_order_type] ?? ($record->is_credit ? 'Credit' : 'Cash')),
                        Infolists\Components\TextEntry::make('company_name')->label('Company name'),
                        Infolists\Components\TextEntry::make('brn')->label('Company registration no.')->placeholder('—'),
                        Infolists\Components\TextEntry::make('address')->label('Billing address')->placeholder('—'),
                        Infolists\Components\TextEntry::make('postcode')->label('Postcode')->placeholder('—'),
                        Infolists\Components\TextEntry::make('city')->label('City')->placeholder('—'),
                        Infolists\Components\TextEntry::make('state')->label('State')->placeholder('—'),
                        // the attention list: "name · phone", the default first (row 1 = Attention and Phone 1, row 2 = Phone 2)
                        Infolists\Components\TextEntry::make('pic_list')->label('Attention & phone')
                            ->state(fn (Customer $record) => $record->pics()->orderByDesc('is_default')->orderBy('id')->get()
                                ->map(fn ($pic) => ($pic->name ?: '—').' · '.($pic->phone ?: '—'))->all())
                            ->listWithLineBreaks()
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('mobile')->label('Mobile no.')->placeholder('—'),
                        Infolists\Components\TextEntry::make('email')->label('Email address')->placeholder('—'),
                        Infolists\Components\TextEntry::make('gst_no')->label('GST no.')->placeholder('—'),
                        Infolists\Components\TextEntry::make('sst_registration_no')->label('SST no.')->placeholder('—'),
                        Infolists\Components\TextEntry::make('tax_type')->label('SST tax code')->placeholder('—'),
                        Infolists\Components\IconEntry::make('charges_sst')->label('Charge SST')->boolean(),
                        Infolists\Components\TextEntry::make('tin')->label('TIN no.')->placeholder('—'),
                        Infolists\Components\TextEntry::make('msic_code')->label('MSIC 1')->placeholder('—'),
                        Infolists\Components\TextEntry::make('msic_code_2')->label('MSIC 2')->placeholder('—'),
                        Infolists\Components\TextEntry::make('msic_code_3')->label('MSIC 3')->placeholder('—'),
                        Infolists\Components\TextEntry::make('status')->label('Status')->badge()
                            ->formatStateUsing(fn (?string $state) => $state === 'active' ? 'Active' : 'Inactive')
                            ->color(fn (?string $state) => $state === 'active' ? 'success' : 'gray'),
                        Infolists\Components\TextEntry::make('salesperson.name')->label('Salesperson')->placeholder('—'),
                    ]))->compact()->inlineLabel()->columns(1),
                    Infolists\Components\Section::make('Notes')->icon('heroicon-o-chat-bubble-bottom-center-text')->schema(static::cardSchema('notes', [
                        Infolists\Components\TextEntry::make('account_opening_date')->label('Account opening date')->date('d/m/Y')->placeholder('—'),
                        Infolists\Components\TextEntry::make('mailing_address')->label('Mailing address')->placeholder('—'),
                        Infolists\Components\TextEntry::make('mailing_statement_remark')->label('Mailing statement remarks')->placeholder('—'),
                        Infolists\Components\TextEntry::make('own_note')->label('Internal office note')->placeholder('—'),
                    ]))->compact()->inlineLabel()->columns(1),
                    Infolists\Components\Section::make('Pricing consent')->icon('heroicon-o-document-check')->schema(static::cardSchema('consent', [
                        Infolists\Components\TextEntry::make('consent_letter_type')->label('Consent letter')
                            ->formatStateUsing(fn (?string $state) => Customer::consentOptions()[$state] ?? $state)
                            ->default(Customer::CONSENT_NONE),
                        Infolists\Components\TextEntry::make('pricing_reconfirmation_required')->label('Pricing reconfirmation required')
                            ->formatStateUsing(fn ($state) => $state ? 'Yes' : 'No'),
                        Infolists\Components\TextEntry::make('consent_valid_from')->label('Consent valid from')->date('d/m/Y')->placeholder('—')
                            ->visible(fn (Customer $record) => filled($record->consent_letter_type) && $record->consent_letter_type !== Customer::CONSENT_NONE),
                        Infolists\Components\TextEntry::make('consent_valid_until')->label('Consent valid until')->date('d/m/Y')->placeholder('—')
                            ->visible(fn (Customer $record) => filled($record->consent_letter_type) && $record->consent_letter_type !== Customer::CONSENT_NONE),
                        Infolists\Components\TextEntry::make('consent_document_path')->label('Consent letter document')
                            ->formatStateUsing(fn () => 'Open')
                            ->url(fn (Customer $record) => filled($record->consent_document_path) ? \Illuminate\Support\Facades\Storage::disk('public')->url($record->consent_document_path) : null, shouldOpenInNewTab: true)
                            ->visible(fn (Customer $record) => filled($record->consent_document_path)),
                    ]))->compact()->inlineLabel()->columns(1),
                    Infolists\Components\Section::make('Customer branch / delivery locations')->icon('heroicon-o-users')->schema(static::cardSchema('locations', [
                        Infolists\Components\TextEntry::make('location_list')->hiddenLabel()
                            ->state(fn (Customer $record) => $record->addresses()->where('type', 'branch')->orderByDesc('is_default')->orderBy('id')->get()
                                ->map(fn ($a) => $a->label.($a->is_default ? ' (default)' : '').' · '.Customer::addressLine($a->address, $a->postcode, $a->city, $a->state))->all())
                            ->listWithLineBreaks()
                            ->placeholder('No location yet.'),
                    ]))->compact()->columns(1),
                    ])->columnSpan(1),
                    Infolists\Components\Group::make([
                    Infolists\Components\Section::make('Credit term')->icon('heroicon-o-banknotes')->schema(static::cardSchema('credit', [
                        Infolists\Components\TextEntry::make('credit_term_days')->label('Credit term')
                            ->formatStateUsing(fn ($state) => CustomerForm::creditTermOptions()[$state] ?? "{$state} days"),
                        Infolists\Components\TextEntry::make('credit_limit')->label('Credit limit')->money('MYR'),
                        Infolists\Components\TextEntry::make('aging_on')->label('Aging on')->placeholder('—')
                            ->formatStateUsing(fn (?string $state) => ['invoice_date' => 'Invoice date (I)', 'due_date' => 'Due date (D)'][$state] ?? $state),
                        Infolists\Components\TextEntry::make('statement_type')->label('Statement type')->placeholder('—')
                            ->formatStateUsing(fn (?string $state) => ['open_item' => 'Open item (O)', 'balance_forward' => 'Balance forward (B)', 'no_statement' => 'No statement (N)'][$state] ?? $state),
                    ]))->compact()->inlineLabel()->columns(1),
                    // the credit limit now (user, 10 Dec 2026): the limit, what is used and what is left, and the
                    // documents the used amount comes from; worked out each time the page opens, so a voided CSN
                    // is off it at once
                    Infolists\Components\Section::make('Credit limit now')->icon('heroicon-o-scale')->schema([
                        Infolists\Components\ViewEntry::make('credit_usage')->hiddenLabel()->view('filament.infolists.customer-credit-usage'),
                    ])->compact(),
                    // cash received on Cash Bills, a card of its own (user, 10 Dec 2026); shown when there is any
                    Infolists\Components\Section::make('Cash received')->icon('heroicon-o-banknotes')
                        ->visible(fn (Customer $record) => \App\Domains\Billing\Models\Invoice::query()->where('customer_id', $record->id)->where('type', 'cash_bill')->where('status', '!=', 'cancelled')->whereHas('payments', fn ($q) => $q->where('status', 'completed'))->exists())
                        ->schema([
                            Infolists\Components\ViewEntry::make('cash_received')->hiddenLabel()->view('filament.infolists.customer-cash-received'),
                        ])->compact(),
                    // the customer's extra money (user, 14 Dec 2026): paid and not refunded, kept for a new order; shown
                    // when there is any
                    Infolists\Components\Section::make('Extra money')->icon('heroicon-o-wallet')
                        ->visible(fn (Customer $record) => \App\Domains\Billing\Models\CustomerCredit::query()->withoutGlobalScopes()->where('customer_id', $record->id)->where('amount', '>', 0)->exists())
                        ->schema([
                            Infolists\Components\ViewEntry::make('extra_money')->hiddenLabel()->view('filament.infolists.customer-extra-money'),
                        ])->compact(),
                    // the portal logins of the customer (user, 14 Dec 2026): the login email only, and for a customer who
                    // forgot the password "Send reset link" (the email the portal sends) and "Set new password" (typed by
                    // staff, hidden with an eye). A password is saved one-way, so the one in use cannot be shown.
                    Infolists\Components\Section::make('Customer portal access')->icon('heroicon-o-key')->schema([
                        Infolists\Components\TextEntry::make('no_portal_login')->hiddenLabel()->state('No portal login yet.')
                            ->visible(fn (Customer $record) => ! $record->portalLinks()->exists()),
                        Infolists\Components\RepeatableEntry::make('portalLinks')->hiddenLabel()->contained(false)
                            ->visible(fn (Customer $record) => $record->portalLinks()->exists())
                            ->columns(['default' => 1, 'sm' => 2])
                            ->schema([
                                Infolists\Components\TextEntry::make('user.email')->hiddenLabel()->placeholder('—')->copyable()
                                    ->badge(false)
                                    ->helperText(fn ($record) => ($status = (string) (is_object($record->status) ? $record->status->value : $record->status)) === 'approved' ? null : str($status)->headline()),
                                Infolists\Components\Actions::make([
                                    Infolists\Components\Actions\Action::make('sendPortalResetLink')
                                        ->label('Send reset link')->icon('heroicon-o-envelope')->button()->outlined()->color('gray')->size('xs')
                                        ->requiresConfirmation()
                                        ->modalHeading('Send reset link')
                                        ->modalDescription(fn ($record) => 'An email with a link to choose a new password goes to '.$record->user?->email.'.')
                                        ->modalSubmitActionLabel('Send')
                                        ->action(function ($record) {
                                            $sent = \App\Http\Controllers\Portal\PasswordResetController::mailLink($record->user);
                                            $ok = $sent === \Illuminate\Support\Facades\Password::RESET_LINK_SENT;
                                            $note = \Filament\Notifications\Notification::make()
                                                ->title($ok ? 'Reset link sent' : 'Reset link not sent')
                                                ->body($ok ? $record->user->email : ($sent === \Illuminate\Support\Facades\Password::RESET_THROTTLED ? 'A link was sent a moment ago. Try again in a minute.' : $record->user->email));
                                            ($ok ? $note->success() : $note->warning())->send();
                                        }),
                                    Infolists\Components\Actions\Action::make('setPortalPassword')
                                        ->label('Set new password')->icon('heroicon-o-key')->button()->outlined()->color('gray')->size('xs')
                                        ->modalHeading(fn ($record) => 'New password for '.$record->user?->email)
                                        ->modalWidth('md')
                                        ->modalSubmitActionLabel('Save')
                                        ->form([
                                            \Filament\Forms\Components\TextInput::make('password')->label('New password')
                                                ->password()->revealable()->required()->minLength(8)->maxLength(255)
                                                ->autocomplete('new-password'),
                                        ])
                                        ->action(function ($record, array $data) {
                                            $record->user->forceFill(['password' => \Illuminate\Support\Facades\Hash::make($data['password'])])->save();
                                            \Filament\Notifications\Notification::make()->title('Password changed')->body($record->user->email)->success()->send();
                                        }),
                                ])->visible(fn ($record) => $record->user !== null && static::canEdit($record->customer)),
                            ]),
                    ])->compact(),
                    ]),
                    ]),
                ]),
                // read only: special prices come from the price-list import and accepted quotations only
                Infolists\Components\Tabs\Tab::make('Special price')
                    ->badge(fn (Customer $record) => static::specialPriceCount($record) ?: null)
                    ->schema([
                        // the customer's special prices as an Excel file in the client's template layout (user, 10 Nov 2026)
                        Infolists\Components\Actions::make([
                            Infolists\Components\Actions\Action::make('exportSpecialPrice')
                                ->label('Export special price (Excel)')
                                ->icon('heroicon-o-arrow-down-tray')
                                ->color('gray')
                                ->action(fn (Customer $record) => \App\Support\SpecialPriceExport::download($record)),
                            // the same prices as a PDF, to print or send (user, 26 Nov 2026)
                            Infolists\Components\Actions\Action::make('exportSpecialPricePdf')
                                ->label('Export special price (PDF)')
                                ->icon('heroicon-o-document-arrow-down')
                                ->color('gray')
                                ->action(fn (Customer $record) => \App\Support\SpecialPriceExport::downloadPdf($record)),
                        ])->alignEnd()->visible(fn (Customer $record) => static::specialPriceCount($record) > 0)->columnSpanFull(),
                        Infolists\Components\ViewEntry::make('special_prices')
                            ->hiddenLabel()
                            ->view('filament.infolists.customer-special-prices')
                            // laid out as the quotation PDF (client, 8 Dec 2026): items down, a column per location
                            ->state(fn (Customer $record) => static::specialPriceCount($record) > 0 ? app(\App\Http\Controllers\Admin\QuotePdfController::class)->specialPriceLayout($record) : [])
                            ->columnSpanFull(),
                    ]),
            ])->columnSpanFull(),
        ]);
    }

    /**
     * Edit one card of the customer view in a modal (user, 25 Oct 2026), instead of the whole customer on the edit page.
     *
     * @param  list<\Filament\Forms\Components\Component>  $fields
     */
    /**
     * The Contact card's PIC list saved (user, 10 Nov 2026): rows changed, added or removed, blank ones skipped; the
     * first is the default (the customer's attention / phone follow it).
     *
     * @param  list<array{id?: ?int, name?: ?string, phone?: ?string}>  $rows
     */
    public static function savePics(Customer $record, array $rows): void
    {
        $keep = [];

        foreach (array_values($rows) as $index => $row) {
            $values = ['name' => trim((string) ($row['name'] ?? '')) ?: null, 'phone' => trim((string) ($row['phone'] ?? '')) ?: null];

            if ($values['name'] === null && $values['phone'] === null) {
                continue;
            }

            $pic = filled($row['id'] ?? null) ? $record->pics()->find($row['id']) : null;
            $pic ? $pic->update($values) : $pic = $record->pics()->create($values);
            $keep[] = $pic->id;
        }

        $record->pics()->whereNotIn('id', $keep)->get()->each->delete();
        // the first row of the list is the default, whatever the saves above chose on the way
        $record->pics()->update(['is_default' => false]);
        if ($keep !== []) {
            $record->pics()->whereKey($keep[0])->update(['is_default' => true]);
        }
        $record->syncContactFromPics();
        \App\Domains\MasterData\Models\ConsignorConsignee::syncFromCustomer($record->fresh());
    }

    /** The cards of the customer view that are edited in place, and their headings. */
    public const CARDS = ['account' => 'Account', 'credit' => 'Credit term', 'notes' => 'Notes',
        // on the customer page too (user, 12 Dec 2026: they were on New customer only)
        'consent' => 'Pricing consent', 'locations' => 'Customer branch / delivery locations'];

    /** The card's entries, or its form while it is being edited. */
    private static function cardSchema(string $key, array $entries): \Closure
    {
        // the page's Edit at the top turns every card into its boxes (user, 12 Dec 2026)
        return fn ($livewire) => ($livewire->editing ?? false)
            ? [Infolists\Components\ViewEntry::make('card_form_'.$key)->hiddenLabel()->view('filament.infolists.customer-card-form')->viewData(['cardKey' => $key])]
            : $entries;
    }

    /** @return list<\Filament\Forms\Components\Component> */
    public static function cardFields(string $key): array
    {
        // these two keep their own layout (a part shown only with a consent letter; the rows of locations)
        if ($key === 'consent') {
            return CustomerForm::consentFields();
        }

        if ($key === 'locations') {
            return array_map(fn ($field) => $field->hiddenLabel(), CustomerForm::listFields());
        }

        $fields = static::flatFields(match ($key) {
            'account' => [...CustomerForm::accountFields(), ...CustomerForm::contactFields(relationship: false), ...CustomerForm::taxFields()],
            'credit' => CustomerForm::creditFields(),
            'notes' => CustomerForm::noteFields(),
            default => [],
        });
        // the card's own order; a field the card does not list (email notifications, portal approved) comes after
        $order = array_flip(['code', 'default_order_type', 'company_name', 'brn', 'address', 'postcode', 'city', 'state', 'pics', 'mobile', 'email', 'gst_no',
            'sst_registration_no', 'tax_type', 'charges_sst', 'tin', 'msic_code', 'msic_code_2', 'msic_code_3', 'status', 'salesperson_id']);
        $name = fn ($field): string => method_exists($field, 'getName') ? (string) $field->getName() : '';
        // the heading over the attention rows carries their style: kept with them, not shown (the card's CSS)
        $positions = array_map(fn ($field, int $n) => [$name($field) === 'pic_table_head' ? $order['pics'] - 0.5 : ($order[$name($field)] ?? 100 + $n), $field], $fields, array_keys($fields));
        usort($positions, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return array_map(function (array $one) use ($name) {
            $field = $one[1]->columnSpan(array_fill_keys(['default', 'sm', 'md', 'lg', 'xl', '2xl'], 'full'));

            if ($name($field) === 'pics') {
                $field->hiddenLabel(false)->label('Attention & phone');
            }

            return method_exists($field, 'inlineLabel') && $name($field) !== 'pic_table_head' ? $field->inlineLabel() : $field;
        }, $positions);
    }

    /**
     * The fields of a form without its grids and groups, in their order.
     *
     * @return list<\Filament\Forms\Components\Component>
     */
    private static function flatFields(array $components): array
    {
        $flat = [];

        foreach ($components as $component) {
            if ($component instanceof \Filament\Forms\Components\Grid || $component instanceof \Filament\Forms\Components\Group) {
                $flat = [...$flat, ...static::flatFields($component->getChildComponents())];
            } else {
                $flat[] = $component;
            }
        }

        return $flat;
    }

    /** @return array<string, mixed> */
    public static function cardFill(Customer $record, string $key): array
    {
        $data = $record->attributesToArray();

        if ($key === 'account') {
            $data['pics'] = $record->pics()->orderByDesc('is_default')->orderBy('id')->get(['id', 'name', 'phone'])->toArray() ?: [['id' => null, 'name' => '', 'phone' => '']];

            // Debtor type: an older customer without one shows what it is
            if (! array_key_exists((string) ($data['default_order_type'] ?? ''), CustomerForm::debtorTypes())) {
                $data['default_order_type'] = $record->is_credit ? 'term' : 'cash';
            }
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    public static function saveCard(Customer $record, string $key, array $data, bool $notify = true): void
    {
        if ($key === 'account') {
            static::savePics($record, (array) ($data['pics'] ?? []));
            unset($data['pics']);
        }

        $record->update($data);

        if ($notify) {
            \Filament\Notifications\Notification::make()->title((self::CARDS[$key] ?? 'Customer').' saved')->success()->send();
        }
    }

    /** The customer page, opened on its Special price tab. */
    public static function specialPriceUrl(Customer $customer): string
    {
        return static::getUrl('view', ['record' => $customer, 'tab' => 'special-price']);
    }

    /** The customer's special price rows (one per product and condition, as the price list template's rows). */
    public static function specialPriceCount(Customer $customer): int
    {
        return count(static::specialPrices($customer));
    }

    /**
     * The customer's special prices (by debtor code), as the price list template lays them out: per product, one row
     * per condition (drop-off location and type, pickup location, minimum charges, dates) with its quantity ranges.
     * Same products and conditions as the default price; only the price is the customer's.
     *
     * @return list<array<string, mixed>>
     */
    public static function specialPrices(Customer $customer): array
    {
        static $cache = [];
        $code = trim((string) $customer->code);

        if ($code === '') {
            return [];
        }

        return $cache[$code] ??= static::priceRows(UomRateTier::query()->where('customer_code', $code)->with(['uom:id,name,category', 'location:id,name'])->get());
    }

    /** The company's default prices (every product), laid out as the special prices. @return list<array<string, mixed>> */
    public static function defaultPrices(): array
    {
        return static::priceRows(UomRateTier::query()->whereNull('customer_code')->whereHas('uom')->with(['uom:id,name,category', 'location:id,name'])->get());
    }

    /** Price rows (one per product and condition) from rate tiers, as the price list template lays them out. */
    public static function priceRows(\Illuminate\Support\Collection $tiers): array
    {
        return collect(UomPriceRows::fromTiers($tiers))->map(function (array $row): array {
            $uom = Uom::query()->find($row['uom_id'], ['id', 'category', 'sub_category']);
            $category = $uom?->category ?: Uom::MEASUREMENT;
            $money = fn ($value) => 'RM '.number_format((float) $value, 2);

            return $row + [
                'category' => $category,
                'category_label' => Uom::CATEGORIES[$category] ?? 'Measurement',
                'sub_category' => (string) ($uom?->sub_category ?? ''),
                'drop_off' => \App\Support\DropOffTypes::label((string) $row['drop_off_type']),
                'ranges' => UomPriceRows::rangeLines($row),
                'minimums' => array_values(array_filter([
                    $row['pickup_min_charge'] !== null ? 'Pick-up '.$money($row['pickup_min_charge']) : null,
                    $row['construction_min_charge'] !== null ? 'Construction site '.$money($row['construction_min_charge']) : null,
                    $row['drop_off_min_charge'] !== null ? 'Drop-off '.$money($row['drop_off_min_charge']) : null,
                    ($row['extra_drop_charge'] ?? null) !== null ? 'Extra drop-off '.$money($row['extra_drop_charge']).' / consignee' : null,
                ])),
                'effective' => match (true) {
                    filled($row['effective_from']) && filled($row['expires_on']) => Carbon::parse($row['effective_from'])->format('d/m/Y').' – '.Carbon::parse($row['expires_on'])->format('d/m/Y'),
                    filled($row['effective_from']) => 'From '.Carbon::parse($row['effective_from'])->format('d/m/Y'),
                    filled($row['expires_on']) => 'Until '.Carbon::parse($row['expires_on'])->format('d/m/Y'),
                    default => null,
                },
                // "<file> · <debtor code> row N" = the price list import; "Quotation Q…" = an accepted quotation
                'from' => str_starts_with((string) $row['source'], 'Quotation') ? (string) $row['source'] : 'Special price list',
            ];
        })
            ->sortBy([
                fn (array $a, array $b) => array_search($a['category'], array_keys(Uom::CATEGORIES)) <=> array_search($b['category'], array_keys(Uom::CATEGORIES)),
                fn (array $a, array $b) => strcmp((string) $a['product'], (string) $b['product']),
                fn (array $a, array $b) => strcmp((string) $a['location'], (string) $b['location']),
                fn (array $a, array $b) => strcmp((string) $a['drop_off_type'], (string) $b['drop_off_type']),
            ])
            ->values()
            ->all();
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('code')
                ->label('Account')
                ->searchable()
                ->sortable(),
            Tables\Columns\TextColumn::make('company_name')
                ->label('Company name')
                ->searchable()
                ->sortable()
                ->wrap(),
            Tables\Columns\TextColumn::make('branch.name')->label('O&G company')->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('area')->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('brn')->label('BRN')->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('salesperson.name')->label('Salesperson')->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\IconColumn::make('is_credit')->boolean()->label('Credit'),
            Tables\Columns\TextColumn::make('credit_term_days')
                ->label('Term')
                ->formatStateUsing(fn ($state) => CustomerForm::creditTermOptions()[$state] ?? $state),
            Tables\Columns\IconColumn::make('portal_approved')->boolean()->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('status')
                ->badge()
                ->formatStateUsing(fn (string $state) => $state === 'active' ? 'Active' : 'Inactive')
                ->color(fn (string $state) => $state === 'active' ? 'success' : 'gray'),
        ])->filters([
            Tables\Filters\SelectFilter::make('status')->options(['active' => 'Active', 'inactive' => 'Inactive']),
        ])->actions([
            Tables\Actions\ViewAction::make(),
            Tables\Actions\EditAction::make(),
            // Delete only for a record without history (client, 16 Nov 2026); a used one is set Inactive instead
            \App\Support\RecordUsage::deleteAction(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'view' => Pages\ViewCustomer::route('/{record}'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }
}
