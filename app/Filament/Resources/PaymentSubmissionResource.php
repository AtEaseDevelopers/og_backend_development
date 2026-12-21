<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Actions\ReviewPaymentSubmission;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSubmissionStatus;
use App\Filament\Resources\PaymentSubmissionResource\Pages;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Section F: payment review queue with two-level approval for cash / counter payments. */
class PaymentSubmissionResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = PaymentSubmission::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationGroup = 'Billing';

    // named Payment Records in the menu and on its pages (user, 10 Dec 2026; Payment Review before)
    protected static ?string $navigationLabel = 'Payment Records';

    protected static ?int $navigationSort = 18;

    protected static ?string $modelLabel = 'payment record';

    protected static ?string $pluralModelLabel = 'payment records';

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()
            ->whereIn('status', [PaymentSubmissionStatus::Submitted->value, PaymentSubmissionStatus::Verified->value])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * One payment for several orders of a customer is one line (user, 10 Dec 2026): of the records paid together,
     * only the first is listed; it shows the payment's total and opens the list of its orders.
     */
    public static function onePerPayment(Builder $query): Builder
    {
        // extra money of a voided order is not a payment of its own (user, 15 Dec 2026): see paidFromThis()
        return $query->whereNull('payment_submissions.source_payment_id')->where(fn (Builder $w) => $w->whereNull('payment_submissions.payment_group')
            ->orWhereRaw('payment_submissions.id = (select min(p2.id) from payment_submissions p2 where p2.payment_group = payment_submissions.payment_group)'));
    }

    /**
     * The orders of the record's payment, each with its amount and documents.
     *
     * @return list<array{order: string, order_url: ?string, csns: list<array{number: string, url: string}>, documents: list<array{label: string, number: string, url: ?string}>, status: string, amount: float}>
     */
    public static function orderRows(PaymentSubmission $record): array
    {
        // the orders paid with this payment's money as the extra money of a voided order (user, 15 Dec 2026): listed
        // with what was used, not added to the payment's total
        $used = $record->paidFromThis()->map(fn (PaymentSubmission $one) => [...static::orderRows($one)[0],
            'status' => 'Extra money used · RM '.number_format((float) $one->amount, 2), 'amount' => 0.0])->all();

        return [...$record->groupMembers()->map(function (PaymentSubmission $one): array {
            $order = $one->quotation;
            $documents = [];

            // a payment recorded straight away (an invoice, a CSN at the counter, a driver's COD collection): what
            // it paid, its CSNs, its invoice and the receipt
            if (! $order) {
                $invoice = $one->invoice;
                $paidOrder = $one->payment?->quotation;
                $csns = \App\Domains\Consignment\Models\ConsignmentNote::query()
                    ->whereIn('id', ($invoice ? $invoice->lines()->whereNotNull('consignment_note_id')->pluck('consignment_note_id')->push($invoice->consignment_note_id) : collect())
                        ->push($one->payment?->consignment_note_id)->filter()->unique())
                    ->orderBy('id')->get();

                return [
                    'order' => (string) ($one->documentNumber() ?? '—'),
                    'order_url' => $invoice ? InvoiceResource::getUrl('view', ['record' => $invoice]) : ($paidOrder ? \App\Filament\Pages\OrderDetail::urlFor('order', $paidOrder->id) : null),
                    'csns' => $csns->map(fn ($csn) => ['number' => (string) $csn->number, 'url' => ConsignmentNoteResource::pdfUrl($csn)])->all(),
                    'documents' => array_values(array_filter([
                        $invoice ? ['label' => $invoice->isCashBill() ? 'Cash Bill' : 'Invoice', 'number' => (string) $invoice->number, 'url' => InvoiceResource::pdfUrl($invoice)] : null,
                        ($receipt = $one->payment?->receipt?->number) ? ['label' => 'Receipt', 'number' => (string) $receipt, 'url' => null] : null,
                    ])),
                    'status' => (string) ($one->status?->getLabel() ?? ''),
                    'amount' => (float) $one->amount,
                ];
            }

            if ($one->proformaInvoice) {
                $documents[] = ['label' => 'Proforma', 'number' => (string) $one->proformaInvoice->number, 'url' => null];
            }

            foreach ($order?->invoices()->where('status', '!=', 'cancelled')->orderBy('invoices.id')->get() ?? [] as $invoice) {
                $documents[] = ['label' => $invoice->isCashBill() ? 'Cash Bill' : 'Invoice', 'number' => (string) $invoice->number, 'url' => InvoiceResource::pdfUrl($invoice)];
            }

            if ($receipt = $one->payment?->receipt?->number) {
                $documents[] = ['label' => 'Receipt', 'number' => (string) $receipt, 'url' => null];
            }

            return [
                'order' => (string) ($order?->orderNumber() ?? '—'),
                'order_url' => $order ? \App\Filament\Pages\OrderDetail::urlFor('order', $order->id) : null,
                'csns' => ($order?->consignmentNotes()->orderBy('id')->get() ?? collect())->map(fn ($csn) => ['number' => (string) $csn->number, 'url' => ConsignmentNoteResource::pdfUrl($csn)])->all(),
                'documents' => $documents,
                'status' => (string) ($one->status?->getLabel() ?? ''),
                'amount' => (float) $one->amount,
            ];
        })->all(), ...$used];
    }

    /**
     * The CSN numbers one payment record paid: its order's CSNs, or - a payment recorded straight away - the CSNs
     * of its invoice and the CSN paid at the counter.
     *
     * @return list<string>
     */
    public static function csnNumbers(PaymentSubmission $one): array
    {
        if ($order = $one->quotation) {
            return $order->consignmentNotes()->orderBy('id')->pluck('number')->map(fn ($n) => (string) $n)->all();
        }

        $invoice = $one->invoice;
        $ids = ($invoice ? $invoice->lines()->whereNotNull('consignment_note_id')->pluck('consignment_note_id')->push($invoice->consignment_note_id) : collect())
            ->push($one->payment?->consignment_note_id)->filter()->unique();

        return $ids->isEmpty() ? [] : \App\Domains\Consignment\Models\ConsignmentNote::query()->whereIn('id', $ids)->orderBy('id')->pluck('number')->map(fn ($n) => (string) $n)->all();
    }

    /** The Official Receipt PDF of the record's payment, once something of it is approved. */
    public static function receiptUrl(PaymentSubmission $record): ?string
    {
        return $record->groupMembers()->contains(fn (PaymentSubmission $one) => $one->status === PaymentSubmissionStatus::Approved)
            ? route('filament.admin.payment-submissions.receipt', ['tenant' => \Filament\Facades\Filament::getTenant(), 'paymentSubmission' => $record])
            : null;
    }

    /** What the action does on each record of the payment still open; the first error stops it. */
    private static function eachOpen(PaymentSubmission $record, \Closure $do): array
    {
        return $record->groupMembers()->filter(fn (PaymentSubmission $one) => $one->isOpen())->map($do)->all();
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        // compact (user, 10 Dec 2026): the payment's details on the left, the evidence on the right, label
        // beside value as the customer's view page; the orders of the payment under them
        return $infolist->schema([
            Infolists\Components\ViewEntry::make('compact_style')->hiddenLabel()->view('filament.infolists.customer-compact-style')->columnSpanFull(),
            Infolists\Components\Grid::make(['default' => 1, 'lg' => 2])->extraAttributes(['class' => 'cv-compact'])->columnSpanFull()->schema([
                Infolists\Components\Section::make('Payment')->schema([
                    Infolists\Components\TextEntry::make('customer.company_name')->label('Customer'),
                    // the whole payment: every order paid with it (listed below)
                    Infolists\Components\TextEntry::make('amount')->label('Total amount')->money('MYR')->weight('bold')
                        ->state(fn (PaymentSubmission $record) => (float) $record->groupMembers()->sum('amount')),
                    Infolists\Components\TextEntry::make('order_count')->label('Orders')
                        ->state(fn (PaymentSubmission $record) => $record->groupMembers()->count()),
                    Infolists\Components\TextEntry::make('method')->badge(),
                    Infolists\Components\TextEntry::make('payment_date')->date('d/m/Y'),
                    Infolists\Components\TextEntry::make('bank_account')->placeholder('—'),
                    Infolists\Components\TextEntry::make('reference')->placeholder('—'),
                    Infolists\Components\TextEntry::make('submitted_channel')->label('Channel'),
                    // who sent it and who approved it, here (user, 10 Dec 2026: no Approvals card, no Level 1 / Level 2)
                    Infolists\Components\TextEntry::make('submitter.name')->label('Submitted by')
                        ->state(fn (PaymentSubmission $record) => $record->submitter?->name ?? ($record->submitted_channel === 'portal' ? 'Customer (portal)' : null))
                        ->placeholder('—'),
                    Infolists\Components\TextEntry::make('status')->badge(),
                    Infolists\Components\TextEntry::make('level2Approver.name')->label('Approved by')
                        ->state(fn (PaymentSubmission $record) => $record->level2Approver?->name
                            ? $record->level2Approver->name.($record->level2_at ? ' · '.$record->level2_at->format('d/m/Y H:i') : '')
                            : null)
                        ->placeholder('—'),
                    Infolists\Components\TextEntry::make('payment.receipt.number')->label('Payment no.')
                        ->state(fn (PaymentSubmission $record) => $record->groupMembers()->map(fn (PaymentSubmission $one) => $one->payment?->receipt?->number)->filter()->unique()->implode(', ') ?: null)
                        ->placeholder('—'),
                    Infolists\Components\TextEntry::make('rejection_reason')->visible(fn (PaymentSubmission $record) => filled($record->rejection_reason)),
                    Infolists\Components\TextEntry::make('remarks')->placeholder('—'),
                ])->columns(1)->inlineLabel()->compact()->columnSpan(1),
                Infolists\Components\Group::make([
                    Infolists\Components\Section::make('Evidence')->schema([
                        Infolists\Components\ImageEntry::make('receipt_path')
                            ->label('Receipt image')
                            ->disk('public')
                            ->height(120)
                            ->visible(fn (PaymentSubmission $record) => $record->receipt_path && preg_match('/\.(jpe?g|png|webp)$/i', $record->receipt_path)),
                        Infolists\Components\TextEntry::make('receipt_path')
                            ->label('Receipt file')
                            ->formatStateUsing(fn ($state) => basename((string) $state))
                            ->url(fn (PaymentSubmission $record) => $record->receipt_path ? Storage::disk('public')->url($record->receipt_path) : null, shouldOpenInNewTab: true)
                            ->placeholder('No file uploaded'),
                    ])->columns(1)->inlineLabel()->compact(),
                ])->columnSpan(1),
                Infolists\Components\Section::make('Orders of this payment')->schema([
                    Infolists\Components\ViewEntry::make('payment_orders')->hiddenLabel()->view('filament.infolists.payment-orders'),
                ])->compact()->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => static::onePerPayment($query))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Submitted')->dateTime('d/m/Y H:i')->sortable(),
                // the payment's number (user, 10 Dec 2026): its Official Receipt number, once the payment is approved
                Tables\Columns\TextColumn::make('payment.receipt.number')->label('Payment no.')
                    ->state(fn (PaymentSubmission $r) => $r->groupMembers()->map(fn (PaymentSubmission $one) => $one->payment?->receipt?->number)->filter()->unique()->values()->all())
                    ->listWithLineBreaks()
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $w) => $w
                        ->whereHas('payment.receipt', fn (Builder $r) => $r->where('number', 'like', "%{$search}%"))
                        ->orWhereIn('payment_submissions.payment_group', PaymentSubmission::query()->whereNotNull('payment_group')
                            ->whereHas('payment.receipt', fn (Builder $r) => $r->where('number', 'like', "%{$search}%"))->select('payment_group')))),
                // the CSN numbers of what was paid, not the order number (user, 15 Dec 2026; the order number 9-15 Dec):
                // every CSN of the payment, one under the other. A payment with no CSN (an order not yet on a CSN, an
                // invoice without one) keeps its order / invoice number. The search still finds it by its order number
                Tables\Columns\TextColumn::make('quotation.number')->label('Order / invoice / CSN')
                    ->state(fn (PaymentSubmission $r) => $r->groupMembers()->concat($r->paidFromThis())->flatMap(fn (PaymentSubmission $one) => static::csnNumbers($one) ?: [$one->documentNumber()])->filter()->unique()->values()->all())
                    ->listWithLineBreaks()
                    ->searchable(query: function (Builder $query, string $search) {
                        // also by the CSN number of the order (user, 10 Dec 2026): the column shows the order only
                        $orders = fn (Builder $o) => $o->where('number', 'like', "%{$search}%")->orWhereHas('portalEnquiry', fn (Builder $e) => $e->where('order_number', 'like', "%{$search}%"))
                            ->orWhereHas('consignmentNotes', fn (Builder $c) => $c->where('number', 'like', "%{$search}%"));

                        $invoices = fn (Builder $i) => $i->where('number', 'like', "%{$search}%");

                        $csns = fn (Builder $p) => $p->whereHas('consignmentNote', fn (Builder $c) => $c->where('number', 'like', "%{$search}%"))->orWhereHas('quotation', $orders);
                        $any = fn (Builder $m) => $m->whereHas('quotation', $orders)->orWhereHas('invoice', $invoices)
                            ->orWhere(fn (Builder $n) => $n->whereNull('payment_submissions.quotation_id')->whereHas('payment', $csns));

                        return $query->where(fn (Builder $w) => $w->where($any)
                            // an order paid with this payment's money as extra money
                            ->orWhereIn('payment_submissions.payment_id', PaymentSubmission::query()->whereNotNull('source_payment_id')->where($any)->select('source_payment_id'))
                            ->orWhereIn('payment_submissions.payment_group', PaymentSubmission::query()->whereNotNull('payment_group')->where($any)->select('payment_group')));
                    }),
                Tables\Columns\TextColumn::make('customer.company_name')->label('Customer')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('amount')->money('MYR')->sortable()
                    ->state(fn (PaymentSubmission $r) => (float) $r->groupMembers()->sum('amount'))
                    // the method and the reference under the amount, so the table needs no sideways scroll at laptop
                    // width (user, 19 Dec 2026: as Lorry Database); the search still finds a reference
                    ->description(fn (PaymentSubmission $r) => collect([$r->method instanceof \BackedEnum ? $r->method->value : $r->method, $r->reference])->filter()
                        ->map(fn ($v) => (string) $v)->implode(' · ') ?: null)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('payment_submissions.reference', 'like', "%{$search}%")),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->description(fn (PaymentSubmission $r) => $r->requiresTwoApprovals() ? '2 approvals required' : null),
                Tables\Columns\TextColumn::make('level2Approver.name')->label('Approved by')->placeholder('—')->toggleable(),
                // AC Sync: the A/R Payment DocNo once the plugin has created it from this payment's Official Receipt,
                // else the state (Not synced / Queued / Failed). Queue from the bulk action; the plugin pulls it.
                Tables\Columns\TextColumn::make('ac_sync')->label('AC Sync')->badge()
                    ->state(fn (PaymentSubmission $r) => ($receipt = $r->payment?->receipt)
                        ? (filled($receipt->autocount_doc_no)
                            ? $receipt->autocount_doc_no
                            : ucfirst(str_replace('_', ' ', (string) $receipt->autocount_sync_status)))
                        : '—')
                    ->color(fn (PaymentSubmission $r) => match ($r->payment?->receipt?->autocount_sync_status) {
                        'synced' => 'success',
                        'queued' => 'warning',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    // four statuses to pick; Verified (L1) is not one of them (user, 9 Dec 2026)
                    ->options(collect(PaymentSubmissionStatus::cases())->reject(fn ($c) => $c === PaymentSubmissionStatus::Verified)->mapWithKeys(fn ($c) => [$c->value => $c->getLabel()]))
                    ->default(null),
                Tables\Filters\SelectFilter::make('method')->options(PaymentMethod::options()),
                Tables\Filters\SelectFilter::make('customer_id')->relationship('customer', 'company_name')->searchable()->preload(),
                // no "Open only" switch (user, 10 Dec 2026): the Pending approval tag on top of the list is the filter
                Tables\Filters\SelectFilter::make('ac_sync')
                    ->label('AC Sync')
                    ->options([
                        'not_synced' => 'Not synced',
                        'queued' => 'Queued',
                        'synced' => 'Synced',
                        'failed' => 'Failed',
                    ])
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('payment.receipt', fn (Builder $r) => $r->where('autocount_sync_status', $data['value']))
                        : $query),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                // the Official Receipt of the payment: every order paid with it (user, 10 Dec 2026)
                Tables\Actions\Action::make('receipt')
                    ->label('Print official receipt')
                    ->icon('heroicon-o-printer')
                    ->visible(fn (PaymentSubmission $r) => static::receiptUrl($r) !== null)
                    ->url(fn (PaymentSubmission $r) => static::receiptUrl($r), shouldOpenInNewTab: true),
                Tables\Actions\Action::make('verify')
                    ->label('Verify (L1)')
                    ->icon('heroicon-o-eye')
                    ->color('info')
                    ->visible(fn (PaymentSubmission $r) => $r->status === PaymentSubmissionStatus::Submitted && $r->requiresTwoApprovals())
                    ->requiresConfirmation()
                    ->modalDescription('Approval level 1: confirm the collection evidence is valid. A different user must then approve (level 2).')
                    ->action(function (PaymentSubmission $record) {
                        try {
                            static::eachOpen($record, fn (PaymentSubmission $one) => app(ReviewPaymentSubmission::class)->verify($one, auth()->user()));
                            Notification::make()->title('Payment verified — awaiting level 2 approval')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('approve')
                    ->label(fn (PaymentSubmission $r) => $r->requiresTwoApprovals() ? 'Approve (L2)' : 'Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (PaymentSubmission $r) => $r->isOpen())
                    ->form([Forms\Components\Textarea::make('remarks')->label('Remarks (optional)')])
                    ->modalDescription(fn (PaymentSubmission $r) => 'Records the payment and receipt against '.$r->groupMembers()->map(fn (PaymentSubmission $one) => $one->documentNumber())->filter()->unique()->implode(', ').'. A fully paid cash order proceeds to Cash Bill + CSN automatically.')
                    ->action(function (PaymentSubmission $record, array $data) {
                        try {
                            // every order of the payment is approved with it
                            $results = static::eachOpen($record, fn (PaymentSubmission $one) => app(ReviewPaymentSubmission::class)->approve($one, auth()->user(), $data['remarks'] ?? null));
                            $lines = collect($results)->map(fn (array $result) => ($billing = $result['billing'])
                                ? ($billing['ok']
                                    ? 'Cash Bill '.$billing['invoices']->pluck('number')->implode(', ').' issued · CSN '.$billing['csns']->pluck('number')->implode(', ')
                                    : 'Billing failed: '.$billing['error'])
                                : null)->filter();

                            Notification::make()
                                ->title('Payment approved — receipt '.collect($results)->map(fn (array $result) => $result['payment']->receipt?->number)->filter()->implode(', '))
                                ->body($lines->isNotEmpty() ? $lines->implode("\n") : null)
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('reject')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (PaymentSubmission $r) => $r->isOpen())
                    ->form([Forms\Components\Textarea::make('reason')->label('Rejection reason (sent to the customer)')->required()])
                    ->action(function (PaymentSubmission $record, array $data) {
                        try {
                            static::eachOpen($record, fn (PaymentSubmission $one) => app(ReviewPaymentSubmission::class)->reject($one, auth()->user(), $data['reason']));
                            Notification::make()->title('Payment rejected — customer notified')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->bulkActions([
                // Queue the selected payments' Official Receipts so the plugin creates an A/R Payment for each,
                // knocking off the invoice. Payments without a receipt (not yet approved) are skipped.
                Tables\Actions\BulkAction::make('queueAutoCount')
                    ->label('Queue for AutoCount')
                    ->icon('heroicon-o-arrow-up-on-square-stack')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalDescription('Queue the receipts of the selected payments so the AutoCount plugin creates an A/R Payment for each. Payments without an Official Receipt (not yet approved) are skipped.')
                    ->action(function (\Illuminate\Database\Eloquent\Collection $records) {
                        $receipts = collect();
                        foreach ($records as $record) {
                            foreach ($record->groupMembers() as $one) {
                                $receipt = $one->payment?->receipt;
                                if ($receipt) {
                                    $receipts->put($receipt->id, $receipt);
                                }
                            }
                        }

                        // Settings > Document Numbering: Link to A/C = No
                        $receipts = $receipts->filter(fn ($receipt) => \App\Services\DocumentNumberingService::linksToAutoCount((int) $receipt->source_branch_id, 'OR'));
                        $receipts->each(fn ($receipt) => $receipt->forceFill(['autocount_sync_status' => 'queued'])->save());

                        Notification::make()
                            ->title($receipts->count().' receipt(s) queued for AutoCount A/R Payment.')
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPaymentSubmissions::route('/'),
            'view' => Pages\ViewPaymentSubmission::route('/{record}'),
        ];
    }
}
