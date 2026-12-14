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

    /**
     * Until the driver app is ready (user, 15 Dec 2026: the testers have no server access for og:demo-cod-collections):
     * a COD CSN that is on a lorry is marked delivered with its COD collected by the driver, as the app will do, so the
     * line can be verified here. Real records. Turned off with OG_COD_TEST_BUTTON=false (config og.cod_test_button).
     */
    protected function getHeaderActions(): array
    {
        $jobs = fn () => \App\Domains\Dispatch\Models\DeliveryOrder::query()->withoutGlobalScopes()
            ->whereNotIn('status', [\App\Enums\DeliveryOrderStatus::Delivered->value, \App\Enums\DeliveryOrderStatus::Failed->value, \App\Enums\DeliveryOrderStatus::Cancelled->value])
            ->whereHas('consignmentNote', fn ($q) => $q->withoutGlobalScopes()->where('billing_type', 'cod')->when(CurrentCompany::id(), fn ($w, $id) => $w->where('company_id', $id)))
            ->with(['consignmentNote' => fn ($q) => $q->withoutGlobalScopes(), 'jobSheet', 'lorry'])
            ->orderByDesc('id');
        $due = fn ($job) => (float) app(\App\Domains\Delivery\Actions\CompleteDelivery::class)->codDue($job->consignmentNote);

        return [
            \Filament\Actions\Action::make('testCollect')
                ->label('Driver collected COD (test)')
                ->color('gray')
                ->visible(fn () => (bool) config('og.cod_test_button', true))
                ->modalHeading('Mark a COD CSN as delivered, COD collected')
                ->modalDescription('For testing until the driver app is ready: does what the driver will do on the phone.')
                ->modalSubmitActionLabel('Mark collected')
                ->form([
                    Forms\Components\Select::make('job')
                        ->label('COD CSN on a lorry')
                        ->options(fn () => $jobs()->limit(100)->get()->mapWithKeys(fn ($job) => [$job->id => $job->consignmentNote?->number.' · '.($job->lorry?->registration_no ?? 'lorry').' · RM '.number_format($due($job), 2)])->all())
                        ->placeholder('Pick a CSN')
                        ->helperText('A COD order, confirmed, with its CSN assigned to a lorry and not delivered yet.')
                        ->required()
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set) use ($jobs, $due): void {
                            $job = $state ? $jobs()->find($state) : null;
                            $set('amount', $job ? number_format($due($job), 2, '.', '') : null);
                        }),
                    Forms\Components\TextInput::make('amount')->label('COD collected by the driver')->prefix('RM')->numeric()->minValue(0.01)->required(),
                ])
                ->action(function (array $data) use ($jobs): void {
                    try {
                        $job = $jobs()->findOrFail((int) $data['job']);
                        $csn = $job->consignmentNote;
                        $driverId = $job->driver_id ?: $job->jobSheet?->driver_id ?: $job->lorry?->default_driver_id;
                        $drivers = fn () => \App\Domains\MasterData\Models\Driver::query()->withoutGlobalScopes();
                        // a lorry without a driver takes a driver of the company
                        $driver = ($driverId ? $drivers()->find($driverId) : null) ?? $drivers()->where('company_id', $csn->company_id)->orderBy('id')->first() ?? $drivers()->orderBy('id')->first();

                        if (! $driver) {
                            throw new \InvalidArgumentException('There is no driver to record the collection for.');
                        }

                        app(\App\Domains\Delivery\Actions\CompleteDelivery::class)->execute($job, $driver, [
                            'recipient_name' => 'TEST RECIPIENT',
                            'cod_amount_collected' => (float) $data['amount'],
                            'cod_payment_method' => 'Cash',
                            'remarks' => 'Test data (COD Reconciliation test button)',
                            'client_uuid' => 'demo-cod-'.$job->id,
                        ], \App\Models\User::query()->where('driver_id', $driver->id)->first() ?? auth()->user());

                        Notification::make()->title($csn->number.' delivered · COD RM '.number_format((float) $data['amount'], 2).' collected by '.$driver->name)->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
        ];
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
