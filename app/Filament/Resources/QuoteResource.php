<?php

namespace App\Filament\Resources;

use App\Domains\Quotation\Actions\AcceptQuote;
use App\Domains\Quotation\Models\Quote;
use App\Filament\Pages\CreateQuotation;
use App\Filament\Resources\QuoteResource\Pages;
use App\Support\CurrentCompany;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * Operations → Quotation (user, 20 Oct 2026): quotations on their own table. Created with Create quotation
 * (the Create order page). "Accept by customer" records who accepted it and makes its prices the customer's special
 * prices (user, 21 Oct 2026: no order; the order is created afterwards with these prices); "Duplicate" copies a
 * quotation into a new one to change.
 */
class QuoteResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "quotations.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = Quote::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'quotations';

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Quotation';

    protected static ?string $modelLabel = 'quotation';

    // above Orders
    protected static ?int $navigationSort = -1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['customer:id,code,company_name', 'lead:id,name'])
            ->when(CurrentCompany::id(), fn (Builder $q, $id) => $q->where('company_id', $id));
    }

    /** @var array<string, bool> by customer code, for the rows of one page */
    protected static array $ogSpecialPriced = [];

    /** The row's customer has special prices: "Edit special price" has something to fill the new quotation with. */
    public static function hasSpecialPrices(Quote|\App\Domains\MasterData\Models\Customer $record): bool
    {
        $code = trim((string) ($record instanceof Quote ? $record->customer?->code : $record->code));

        if ($code === '') {
            return false;
        }

        return static::$ogSpecialPriced[$code] ??= \App\Domains\MasterData\Models\UomRateTier::query()->where('customer_code', $code)->exists();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Quotation no.')->weight('semibold')->sortable(),
                Tables\Columns\TextColumn::make('party')
                    ->label('Customer / lead')
                    ->state(fn (Quote $record) => $record->customer
                        ? trim(($record->customer->code ? $record->customer->code.' — ' : '').$record->customer->company_name)
                        : $record->partyName())
                    ->description(fn (Quote $record) => $record->customer || $record->isPriceList() ? null : 'Lead')
                    ->wrap(),
                // who created it (client, 6 Nov 2026); Type, PIC, Contact person, Products and Total are off the list (user, 26 Nov 2026)
                Tables\Columns\TextColumn::make('creator.name')->label('Created by')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('quote_date')->label('Quotation date')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (Quote $record) => $record->statusLabel())
                    ->color(fn (string $state) => $state === Quote::ACCEPTED ? 'success' : 'warning')
                    ->description(fn (Quote $record) => filled($record->accepted_by)
                        ? 'Accepted by '.$record->accepted_by.($record->accepted_at ? ' · '.$record->accepted_at->format('d/m/Y') : '')
                        : null),
            ])
            // the latest quotation first (user, 26 Nov 2026): sorting by number put L3 / GENERAL above the newer customer
            // numbers (QKL/3000-...), as the number is text
            ->defaultSort(fn (\Illuminate\Database\Eloquent\Builder $query) => $query->orderByDesc('quotes.created_at')->orderByDesc('quotes.id'))
            // every row opens its quotation (user, 26 Nov 2026): a pending one to edit, an accepted one to read - it
            // opened the customer's page before; the customer's special prices are 'Special price' in the row's menu
            ->recordUrl(fn (Quote $record) => CreateQuotation::getUrl(['quote' => $record->id]))
            ->actions([
                // the rest behind the three dots, as on every table (GroupedActionsTable leaves a table that groups its own)
                Tables\Actions\ActionGroup::make([
                // the customer agreed: who accepted it; its prices become the customer's special prices (no order:
                // the order is created afterwards and takes these prices)
                Tables\Actions\Action::make('accept')
                    ->label('Accept by customer')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    // a price list is a document only (user, 29 Oct 2026): nothing to accept, no special price
                    ->visible(fn (Quote $record) => $record->isPending() && ! $record->isPriceList())
                    ->modalHeading(fn (Quote $record) => 'Customer accepted quotation '.$record->number)
                    ->modalDescription(static::acceptText())
                    ->form([
                        Forms\Components\TextInput::make('accepted_by')
                            ->label('Accepted by (customer contact)')
                            ->default(fn (Quote $record) => $record->form['customer_pic_name'] ?? null)
                            ->required()
                            ->maxLength(255),
                    ])
                    ->modalSubmitActionLabel('Accept')
                    ->action(fn (Quote $record, array $data) => static::accept(collect([$record]), $data['accepted_by'] ?? null)),
                Tables\Actions\Action::make('duplicate')
                    ->label('Duplicate')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading(fn (Quote $record) => 'Duplicate quotation '.$record->number)
                    ->modalDescription('A new quotation with the same customer / lead, consignor & consignee, products and prices, dated today. It opens to be changed (e.g. another lead).')
                    ->modalSubmitActionLabel('Duplicate')
                    ->action(function (Quote $record, $livewire): void {
                        $copy = $record->duplicate(auth()->id());
                        Notification::make()->title('Quotation '.$copy->number.' created from '.$record->number)->success()->send();
                        $livewire->redirect(CreateQuotation::getUrl(['quote' => $copy->id]), navigate: false);
                    }),
                // the quotation in the earlier quotation PDF layout (QuotePdfController)
                Tables\Actions\Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('gray')
                    ->url(fn (Quote $record) => static::pdfUrl($record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil-square')
                    ->url(fn (Quote $record) => CreateQuotation::getUrl(['quote' => $record->id]))
                    ->visible(fn (Quote $record) => $record->isPending()),
                Tables\Actions\Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->url(fn (Quote $record) => CreateQuotation::getUrl(['quote' => $record->id]))
                    ->visible(fn (Quote $record) => ! $record->isPending()),
                Tables\Actions\Action::make('prices')
                    ->label('Special price')
                    ->icon('heroicon-o-tag')
                    ->color('gray')
                    ->url(fn (Quote $record) => $record->customer ? CustomerResource::specialPriceUrl($record->customer) : null)
                    ->visible(fn (Quote $record) => ! $record->isPending() && $record->customer !== null),
                // a quotation with no customer (user, 10 Dec 2026): Accept asks which customer accepted it, then it
                // is that customer's accepted quotation as any other (number, special prices)
                Tables\Actions\Action::make('acceptFor')
                    ->label('Accept by customer')
                    ->icon('heroicon-o-check-badge')
                    ->color('primary')
                    ->visible(fn (Quote $record) => $record->isPending() && ! $record->customer_id && ! $record->lead_id)
                    ->modalHeading(fn (Quote $record) => 'Customer accepted '.$record->number)
                    ->modalDescription(static::acceptText())
                    ->modalSubmitActionLabel('Accept')
                    ->modalWidth('lg')
                    ->form([
                        Forms\Components\Select::make('customer_id')
                            ->label('Customer')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => \App\Domains\MasterData\Models\Customer::query()
                                ->when(\App\Support\CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                                ->where(fn ($q) => $q->where('company_name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                                ->orderBy('company_name')->limit(30)->get()
                                ->mapWithKeys(fn (\App\Domains\MasterData\Models\Customer $c) => [$c->id => trim(($c->code ? $c->code.' — ' : '').$c->company_name)])->all())
                            ->getOptionLabelUsing(fn ($value): ?string => ($c = \App\Domains\MasterData\Models\Customer::query()->find($value)) ? trim(($c->code ? $c->code.' — ' : '').$c->company_name) : null)
                            ->required(),
                        Forms\Components\TextInput::make('accepted_by')->label('Accepted by (customer contact)')->required()->maxLength(255),
                    ])
                    ->action(fn (Quote $record, array $data) => static::accept(collect([$record]), $data['accepted_by'] ?? null, \App\Domains\MasterData\Models\Customer::query()
                        ->when(\App\Support\CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                        ->find($data['customer_id'] ?? null))),
                Tables\Actions\DeleteAction::make()->visible(fn (Quote $record) => $record->isPending()),
                ])->icon('heroicon-m-ellipsis-vertical')->tooltip('Actions')->dropdownPlacement('bottom-end'),
            ])
            ->checkIfRecordIsSelectableUsing(fn (Quote $record) => $record->isPending() && ! $record->isPriceList())
            ->bulkActions([
                // the customer agreed: each ticked quotation's prices become the customer's special prices
                Tables\Actions\BulkAction::make('accept')
                    ->label('Accept by customer')
                    ->icon('heroicon-o-check-badge')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Customer accepted the ticked quotations')
                    ->modalDescription(static::acceptText())
                    ->form([
                        Forms\Components\TextInput::make('accepted_by')->label('Accepted by (customer contact)')->required()->maxLength(255),
                    ])
                    ->modalSubmitActionLabel('Accept')
                    ->action(fn (Collection $records, array $data) => static::accept($records, $data['accepted_by'] ?? null))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function pdfUrl(Quote $record): string
    {
        return route('filament.admin.quotes.pdf', ['tenant' => Filament::getTenant(), 'quote' => $record]);
    }

    public static function acceptText(): string
    {
        return 'The quoted products and prices become the customer\'s special prices (a lead becomes a customer first). No order is created: create the order afterwards and it takes these prices.';
    }

    /** Each quotation is accepted (by the customer contact given): its prices become the customer's special prices. */
    public static function accept(\Illuminate\Support\Collection $records, ?string $acceptedBy, ?\App\Domains\MasterData\Models\Customer $chosen = null): void
    {
        $done = [];
        $failed = [];

        foreach ($records as $quote) {
            try {
                $result = app(AcceptQuote::class)->execute($quote, (string) $acceptedBy, $chosen);
                $done[] = $quote->number.' → '.$result['prices'].' special price row(s) for '.$result['customer']->company_name;
            } catch (Throwable $e) {
                $failed[] = $quote->number.': '.$e->getMessage();
            }
        }

        Notification::make()
            ->title(count($done).' quotation(s) accepted')
            ->body(implode("\n", array_merge($done, $failed)))
            ->{$failed === [] ? 'success' : 'warning'}()
            ->persistent()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListQuotes::route('/'),
        ];
    }
}
