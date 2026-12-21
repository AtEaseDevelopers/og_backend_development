<?php

namespace App\Filament\Pages;

use App\Domains\Billing\Actions\VerifyCodCollection;
use App\Domains\Billing\Models\Payment;
use App\Enums\PaymentMethod;
use App\Filament\Tables\Filters\DateRangeFilter;
use App\Support\CurrentCompany;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use App\Filament\Concerns\HasExcelColumnFilters;

/**
 * Every COD payment of a day (date filter, today by default): collections the driver recorded on delivery,
 * waiting for Admin to verify the amount handed over, and payments Admin recorded on a COD order (Order
 * details → Payment summary), which are approved already. Verifying the last collection of a fully paid
 * order issues its COD invoice.
 */
class CodReconciliation extends Page implements HasTable
{
    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canAccess(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    use HasExcelColumnFilters, InteractsWithTable {
        HasExcelColumnFilters::filterTableQuery insteadof InteractsWithTable;
        InteractsWithTable::filterTableQuery as filamentFilterTableQuery;
    }

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'COD Reconciliation';

    protected static ?int $navigationSort = 23;

    protected static string $view = 'filament.pages.cod-reconciliation';

    public function getTitle(): string
    {
        return 'COD Reconciliation';
    }

    /** The box a scanned (or typed) CSN number lands in. */
    public string $scanInput = '';

    /** @var array<int, array<string, mixed>> the CSNs scanned in the open window, by CSN id (RecordCodHandIn::lookup) */
    public array $scanned = [];

    /** @var array<string, array{received: string, driver_id: string}> what is keyed in for each lorry of the window */
    public array $lorryInput = [];

    public string $handInRemarks = '';

    public ?string $scanError = null;

    /** The COD Reconciliation PDF of the hand-in just saved: shown in the window. */
    public ?string $handInPdf = null;

    /** The days of the Lorry hand-ins tab (today first). */
    public string $handInFrom = '';

    public string $handInUntil = '';

    public function mount(): void
    {
        $this->handInFrom = $this->handInUntil = now()->toDateString();
    }

    /**
     * COD hand-in (client, via user 19 Dec 2026; the window was a test button until then): the drivers come back with
     * the COD money and their CSNs, staff scan each CSN, the window groups them by lorry and takes the money a lorry.
     */
    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('handIn')
                ->label('Scan COD hand-in')
                ->icon('heroicon-o-qr-code')
                ->action(fn () => $this->openHandIn()),
        ];
    }

    public function openHandIn(): void
    {
        $this->reset(['scanInput', 'scanned', 'lorryInput', 'handInRemarks', 'scanError', 'handInPdf']);
        $this->dispatch('open-modal', id: 'cod-hand-in');
    }

    /** A scanner types the CSN number and Enter: the CSN joins its lorry in the window. */
    public function scanCsn(): void
    {
        $this->scanError = null;
        $text = trim($this->scanInput);
        $this->scanInput = '';

        if ($text === '') {
            return;
        }

        try {
            $row = \App\Domains\Billing\Actions\RecordCodHandIn::lookup($text, CurrentCompany::id());
        } catch (Throwable $e) {
            $this->scanError = $e->getMessage();

            return;
        }

        if (isset($this->scanned[$row['csn_id']])) {
            $this->scanError = $row['number'].' is already scanned.';

            return;
        }

        $this->scanned[$row['csn_id']] = $row;
        $this->lorryInput[$row['lorry_key']] ??= ['received' => '', 'driver_id' => (string) ($row['driver_id'] ?? ''), 'method' => 'cash'];
    }

    public function removeScan(int $csnId): void
    {
        unset($this->scanned[$csnId]);
    }

    /**
     * The scanned CSNs by lorry, with what the lorry should bring and how what is keyed in compares.
     *
     * @return array<string, array{lorry_no: string, lorry_company: ?string, rows: list<array<string, mixed>>, due: float, received: ?float, short: float, over: float}>
     */
    public function handInGroups(): array
    {
        return collect($this->scanned)->groupBy('lorry_key')->map(function ($rows, $key): array {
            $due = round((float) $rows->sum('due'), 2);
            $typed = $this->lorryInput[$key]['received'] ?? '';
            $received = is_numeric($typed) ? round((float) $typed, 2) : null;

            return [
                'lorry_no' => (string) $rows->first()['lorry_no'],
                'lorry_company' => $rows->first()['lorry_company'] ?? null,
                'rows' => $rows->values()->all(),
                'due' => $due,
                'received' => $received,
                'short' => $received !== null ? max(0, round($due - $received, 2)) : 0.0,
                'over' => $received !== null ? max(0, round($received - $due, 2)) : 0.0,
            ];
        })->all();
    }

    /** @return array<int, string> the drivers a lorry's money can be taken from */
    public function handInDrivers(): array
    {
        return \App\Domains\MasterData\Models\Driver::query()->withoutGlobalScopes()
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where(fn ($w) => $w->where('company_id', $id)->orWhereIn('id', collect($this->scanned)->pluck('driver_id')->filter()->all())))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    public function saveHandIn(): void
    {
        $this->scanError = null;

        try {
            $lorries = collect($this->handInGroups())->map(fn (array $group, string $key): array => [
                'csn_ids' => collect($group['rows'])->pluck('csn_id')->all(),
                'received' => $this->lorryInput[$key]['received'] ?? '',
                'driver_id' => $this->lorryInput[$key]['driver_id'] ?? null,
                'method' => $this->lorryInput[$key]['method'] ?? 'cash',
            ])->values()->all();

            $records = app(\App\Domains\Billing\Actions\RecordCodHandIn::class)->execute($lorries, auth()->user(), CurrentCompany::id(), $this->handInRemarks);
        } catch (Throwable $e) {
            $this->scanError = $e->getMessage();

            return;
        }

        $vouchers = $records->filter(fn ($record) => $record->payment_voucher_id)->count();
        // the PDF opens in the window (a new browser tab opened by itself is blocked by browsers)
        $this->handInPdf = route('filament.admin.cod-hand-ins.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'session' => $records->first()->session_code]);
        $this->reset(['scanned', 'lorryInput', 'handInRemarks', 'scanInput']);
        $this->handInFrom = min($this->handInFrom, now()->toDateString());
        $this->handInUntil = max($this->handInUntil, now()->toDateString());

        Notification::make()
            ->title($records->count().' lorry hand-in'.($records->count() > 1 ? 's' : '').' saved · RM '.number_format((float) $records->sum('received_amount'), 2).' received')
            ->body($vouchers ? $vouchers.' Payment Voucher'.($vouchers > 1 ? 's' : '').' made for the shortage.' : null)
            ->success()->send();
    }

    /** @return \Illuminate\Support\Collection<int, \App\Domains\Billing\Models\CodHandIn> the lorry hand-ins of the days picked */
    public function handIns(): \Illuminate\Support\Collection
    {
        return \App\Domains\Billing\Models\CodHandIn::query()->withoutGlobalScopes()
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->when($this->handInFrom, fn ($q, $day) => $q->whereDate('created_at', '>=', $day))
            ->when($this->handInUntil, fn ($q, $day) => $q->whereDate('created_at', '<=', $day))
            ->with(['driver', 'paymentVoucher', 'receiver', 'payments.consignmentNote' => fn ($q) => $q->withoutGlobalScopes(), 'payments.customer'])
            ->orderByDesc('id')
            ->limit(300)
            ->get();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Payment::query()
                ->with(['quotation.portalEnquiry', 'consignmentNote', 'customer', 'driver', 'approver', 'receiver', 'submission', 'invoice'])
                ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                ->where('status', '!=', 'cancelled')
                // driver COD collections, and any payment recorded on a COD order
                ->where(fn ($q) => $q->where('method', 'cod')->orWhereHas('quotation', fn ($o) => $o->where('order_type', 'cod'))))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                Tables\Columns\TextColumn::make('order')
                    ->label('Order / CSN')
                    ->state(fn (Payment $p) => $p->quotation?->orderNumber() ?? '—')
                    ->description(fn (Payment $p) => $p->consignmentNote?->number)
                    ->url(fn (Payment $p) => $p->quotation_id ? OrderDetail::urlFor('order', $p->quotation_id) : null),
                Tables\Columns\TextColumn::make('customer.company_name')
                    ->label('Customer')
                    ->wrap()
                    ->sortable(),
                Tables\Columns\TextColumn::make('source')
                    ->label('Recorded by')
                    ->state(fn (Payment $p) => $p->method === 'cod' ? 'Driver · '.($p->driver?->name ?? '—') : 'Admin · '.($p->receiver?->name ?? '—'))
                    ->description(fn (Payment $p) => PaymentMethod::tryFrom((string) $p->method)?->getLabel() ?? ($p->method === 'cod' ? 'Cash on delivery' : ucfirst((string) $p->method))),
                Tables\Columns\TextColumn::make('expected_amount')
                    ->label('Expected')
                    ->formatStateUsing(fn ($state) => filled($state) ? 'RM '.number_format((float) $state, 2) : null)
                    ->alignEnd()
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('amount')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state) => filled($state) ? 'RM '.number_format((float) $state, 2) : null)
                    ->alignEnd()
                    ->sortable()
                    ->description(fn (Payment $p) => (float) $p->shortage_amount > 0 ? 'Short RM '.number_format((float) $p->shortage_amount, 2) : null)
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Total')->formatStateUsing(fn ($state) => filled($state) ? 'RM '.number_format((float) $state, 2) : null)),
                Tables\Columns\TextColumn::make('verification')
                    ->label('Status')
                    ->badge()
                    ->state(fn (Payment $p) => match (true) {
                        VerifyCodCollection::isPending($p) => 'Pending verification',
                        $p->method === 'cod' => 'Verified',
                        default => 'Approved by admin',
                    })
                    ->color(fn (string $state) => $state === 'Pending verification' ? 'warning' : 'success')
                    ->description(fn (Payment $p) => $p->approver ? $p->approver->name.' · '.$p->approved_at?->format('d/m H:i') : null),
                Tables\Columns\TextColumn::make('invoice_no')
                    ->label('Invoice')
                    ->state(fn (Payment $p) => $p->invoice?->number ?? $p->quotation?->invoices()->where('type', 'cod')->where('status', '!=', 'cancelled')->value('number'))
                    ->placeholder('Not issued'),
            ])
            ->filters([
                // search sits in the filter row, beside the date
                Tables\Filters\Filter::make('search')
                    ->form([
                        Forms\Components\TextInput::make('q')
                            ->label('Search')
                            ->placeholder('Order, CSN or customer')
                            ->prefixIcon('heroicon-m-magnifying-glass')
                            ->live(debounce: 500),
                    ])
                    ->query(function (Builder $q, array $data): void {
                        $search = trim((string) ($data['q'] ?? ''));

                        if ($search === '') {
                            return;
                        }

                        $q->where(fn ($w) => $w
                            ->whereHas('quotation', fn ($o) => $o->where('number', 'like', "%{$search}%")->orWhereHas('portalEnquiry', fn ($e) => $e->where('order_number', 'like', "%{$search}%")))
                            ->orWhereHas('consignmentNote', fn ($c) => $c->where('number', 'like', "%{$search}%"))
                            ->orWhereHas('customer', fn ($c) => $c->where('company_name', 'like', "%{$search}%")));
                    })
                    ->indicateUsing(fn (array $data) => filled($data['q'] ?? null) ? 'Search: '.$data['q'] : null),
                DateRangeFilter::make('created_at')
                    ->label('Payment date')
                    ->default(['from' => now()->toDateString(), 'until' => now()->toDateString()]),
                Tables\Filters\SelectFilter::make('state')
                    ->label('Status')
                    ->options(['pending' => 'Pending verification', 'verified' => 'Verified (driver)', 'admin' => 'Approved by admin'])
                    ->query(fn (Builder $q, array $data) => match ($data['value'] ?? null) {
                        'pending' => $q->where('method', 'cod')->where(fn ($w) => $w->whereNull('reconciliation_status')->orWhere('reconciliation_status', 'pending')),
                        'verified' => $q->where('method', 'cod')->where('reconciliation_status', 'reconciled'),
                        'admin' => $q->where('method', '!=', 'cod'),
                        default => $q,
                    }),
                Tables\Filters\SelectFilter::make('driver_id')
                    ->label('Driver')
                    ->relationship('driver', 'name'),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(4)
            ->actions([
                Tables\Actions\Action::make('verify')
                    ->label('Verify')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (Payment $p) => VerifyCodCollection::isPending($p))
                    ->modalHeading(fn (Payment $p) => 'Verify COD collection · '.($p->consignmentNote?->number ?? $p->quotation?->orderNumber()))
                    ->modalDescription(fn (Payment $p) => 'Driver '.($p->driver?->name ?? '—').' recorded RM '.number_format((float) $p->amount, 2).'. Enter the amount actually handed over; a shortage is recorded against the driver.')
                    ->modalSubmitActionLabel('Verify')
                    ->form([
                        Forms\Components\TextInput::make('received')
                            ->label('Amount received')
                            ->prefix('RM')
                            ->numeric()
                            ->minValue(0)
                            ->required()
                            ->default(fn (Payment $record) => number_format((float) $record->amount, 2, '.', '')),
                        Forms\Components\Textarea::make('remarks')->label('Remarks')->rows(2),
                    ])
                    ->action(function (Payment $record, array $data): void {
                        try {
                            $payment = app(VerifyCodCollection::class)->execute($record, (float) $data['received'], auth()->user(), $data['remarks'] ?? null);
                            $invoice = $payment->quotation?->invoices()->where('type', 'cod')->where('status', '!=', 'cancelled')->value('number');
                            Notification::make()
                                ->title('COD collection verified · RM '.number_format((float) $payment->amount, 2))
                                ->body($invoice ? 'COD invoice '.$invoice.' issued.' : null)
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('open')
                    ->label('Order')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->url(fn (Payment $p) => $p->quotation_id ? OrderDetail::urlFor('order', $p->quotation_id) : null)
                    ->visible(fn (Payment $p) => (bool) $p->quotation_id),
            ])
            ->bulkActions([
                // every picked line with its own amount received (user, 12 Dec 2026; it verified at the recorded amounts
                // only): a smaller amount makes the Payment Voucher of the shortage, as Verify on a row does
                Tables\Actions\BulkAction::make('verifySelected')
                    ->label('Verify selected')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->modalHeading('Verify COD collections')
                    ->modalSubmitActionLabel('Verify')
                    ->modalWidth('2xl')
                    ->fillForm(fn (Collection $records): array => ['lines' => $records
                        ->filter(fn (Payment $p) => VerifyCodCollection::isPending($p))
                        ->map(fn (Payment $p): array => [
                            'id' => $p->id,
                            'label' => trim(($p->consignmentNote?->number ?? $p->quotation?->orderNumber() ?? 'Payment '.$p->id).' · '.($p->driver?->name ?? '—')),
                            'recorded' => number_format((float) $p->amount, 2),
                            'received' => number_format((float) $p->amount, 2, '.', ''),
                        ])->values()->all()])
                    ->form([
                        Forms\Components\Repeater::make('lines')
                            ->hiddenLabel()
                            ->addable(false)->deletable(false)->reorderable(false)
                            ->schema([
                                Forms\Components\Hidden::make('id'),
                                Forms\Components\Hidden::make('label'),
                                Forms\Components\Hidden::make('recorded'),
                                Forms\Components\TextInput::make('received')
                                    ->label(fn (Forms\Get $get) => $get('label').' · recorded RM '.$get('recorded'))
                                    ->prefix('RM')->numeric()->minValue(0)->required(),
                            ]),
                        Forms\Components\Textarea::make('remarks')->label('Remarks')->rows(2),
                    ])
                    ->action(function (Collection $records, array $data): void {
                        $received = collect($data['lines'] ?? [])->mapWithKeys(fn (array $line) => [(int) $line['id'] => (float) $line['received']]);
                        $done = 0;
                        $short = 0;
                        $failed = [];

                        foreach ($records as $record) {
                            if (! VerifyCodCollection::isPending($record) || ! $received->has($record->id)) {
                                continue;
                            }

                            try {
                                $payment = app(VerifyCodCollection::class)->execute($record, $received[$record->id], auth()->user(), $data['remarks'] ?? null);
                                $done++;
                                $short += (float) $payment->shortage_amount > 0 ? 1 : 0;
                            } catch (Throwable $e) {
                                $failed[] = ($record->consignmentNote?->number ?? 'Payment '.$record->id).': '.$e->getMessage();
                            }
                        }

                        Notification::make()->title($done.' COD collection(s) verified')
                            ->body(implode(' · ', array_filter([$short ? $short.' with a shortage (Payment Voucher made)' : null, ...$failed])) ?: null)
                            ->{$failed ? 'warning' : 'success'}()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ])
            ->checkIfRecordIsSelectableUsing(fn (Payment $p) => VerifyCodCollection::isPending($p))
            ->emptyStateHeading('No COD payments on these dates')
            ->emptyStateDescription('Driver COD collections and payments recorded on COD orders appear here.');
    }
}
