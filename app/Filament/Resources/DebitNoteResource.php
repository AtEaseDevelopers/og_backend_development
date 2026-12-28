<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Models\Invoice;
use App\Filament\Pages\OrderDetail;
use App\Filament\Resources\DebitNoteResource\Pages;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Debit Notes (user, 19 Dec 2026: their own page, as Credit Notes have): the Debit Note is made by itself when an
 * order's total goes up after its Cash Bill's 3 days (AmendOrder::settleBalance). It is an invoice that refers to the
 * Cash Bill, so this list is the invoices that have one; it is to find them, open the PDF and see what is still owed.
 */
class DebitNoteResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission. */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = Invoice::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $slug = 'debit-notes';

    protected static ?string $modelLabel = 'debit note';

    protected static ?string $pluralModelLabel = 'debit notes';

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Debit Notes';

    protected static ?int $navigationSort = 26;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNotNull('debit_of_invoice_id');
    }

    /** What a Debit Note still waits for: its total less its completed payments and Credit Notes. */
    public static function balanceOf(Invoice $note): float
    {
        return max(0, round((float) $note->total_amount - (float) $note->payments()->where('status', 'completed')->sum('amount') - $note->creditedAmount(), 2));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['debitOf', 'quotation', 'customer'])
                ->withSum(['payments as paid_amount' => fn ($q) => $q->where('status', 'completed')], 'amount'))
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Debit note no.')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('invoice_date')->label('Date')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('customer.company_name')->label('Customer')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('debitOf.number')->label('Cash Bill no.')->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('quotation.number')->label('Order no.')->placeholder('—')
                    ->state(fn (Invoice $record) => $record->quotation?->orderNumber())
                    ->url(fn (Invoice $record) => $record->quotation_id ? OrderDetail::urlFor('order', (int) $record->quotation_id) : null),
                Tables\Columns\TextColumn::make('total_amount')->label('Total')->money('MYR'),
                Tables\Columns\TextColumn::make('paid_amount')->label('Paid')->money('MYR')
                    ->state(fn (Invoice $record) => (float) ($record->paid_amount ?? $record->payments()->where('status', 'completed')->sum('amount'))),
                Tables\Columns\TextColumn::make('status')->badge(),
                // AC Sync: the AutoCount Debit Note DocNo once created, else Not synced / Queued / Failed.
                Tables\Columns\TextColumn::make('autocount_sync_status')->label('AC Sync')->badge()
                    ->formatStateUsing(fn ($state, Invoice $record) => filled($record->autocount_doc_no)
                        ? $record->autocount_doc_no
                        : ucfirst(str_replace('_', ' ', (string) $state)))
                    ->color(fn ($state) => match ($state) {
                        'synced' => 'success',
                        'queued' => 'warning',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('autocount_sync_status')
                    ->label('AC Sync')
                    ->options([
                        'not_synced' => 'Not synced',
                        'queued' => 'Queued',
                        'synced' => 'Synced',
                        'failed' => 'Failed',
                    ]),
            ])
            ->actions([
                Tables\Actions\Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->url(fn (Invoice $record): string => route('filament.admin.invoices.pdf', ['tenant' => Filament::getTenant(), 'invoice' => $record->id]))
                    ->openUrlInNewTab(),
                // the Debit Note's money received (client, 28 Dec 2026: a note keyed in here has no order page that
                // asks for it)
                Tables\Actions\Action::make('recordPayment')
                    ->label('Record payment')
                    ->icon('heroicon-o-banknotes')
                    ->visible(fn (Invoice $record) => in_array($record->status, ['outstanding', 'partially_paid'], true) && \App\Support\Permissions::allows('billing.credit_note', auth()->user()))
                    ->form(fn (Invoice $record) => [
                        \Filament\Forms\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\TextInput::make('amount')->label('Amount received')->numeric()->minValue(0.01)->prefix('RM')
                                ->maxValue(static::balanceOf($record))->default(number_format(static::balanceOf($record), 2, '.', ''))->required(),
                            \Filament\Forms\Components\Select::make('method')->options(\App\Enums\PaymentMethod::recordable())->default(\App\Enums\PaymentMethod::Cash->value)->required(),
                            \Filament\Forms\Components\DatePicker::make('payment_date')->default(now()),
                            \Filament\Forms\Components\TextInput::make('reference'),
                            \Filament\Forms\Components\TextInput::make('bank_account')->label('Bank / account'),
                            \Filament\Forms\Components\TextInput::make('remarks'),
                        ]),
                    ])
                    ->modalSubmitActionLabel('Record payment')
                    ->action(function (Invoice $record, array $data): void {
                        try {
                            $payment = app(\App\Domains\Billing\Actions\RecordPayment::class)->execute([
                                'source_branch_id' => $record->source_branch_id ?: \App\Support\CurrentCompany::branchId(),
                                'company_id' => $record->company_id,
                                'customer_id' => $record->customer_id,
                                'invoice_id' => $record->id,
                                'consignment_note_id' => $record->consignment_note_id,
                                'quotation_id' => $record->quotation_id,
                                'amount' => round((float) $data['amount'], 2),
                                'expected_amount' => static::balanceOf($record),
                                'method' => $data['method'],
                                'reference' => $data['reference'] ?? null,
                                'remarks' => $data['remarks'] ?? null,
                                'payment_group' => (string) \Illuminate\Support\Str::uuid(),
                                'payment_date' => $data['payment_date'] ?? null,
                                'bank_account' => $data['bank_account'] ?? null,
                            ], auth()->user());
                            \Filament\Notifications\Notification::make()->title('Paid RM '.number_format((float) $payment->amount, 2).' on Debit Note '.$record->number)->success()->send();
                        } catch (\Throwable $e) {
                            \Filament\Notifications\Notification::make()->title('The payment was not recorded')->body($e->getMessage())->danger()->persistent()->send();
                        }
                    }),
            ])
            ->bulkActions([
                // Queue debit notes for AutoCount: the plugin pulls them via the same invoice endpoint and creates an
                // AutoCount Debit Note (doc_type debit_note).
                Tables\Actions\BulkAction::make('queueAutoCount')
                    ->label('Queue for AutoCount')
                    ->icon('heroicon-o-arrow-up-on-square-stack')
                    ->color('info')
                    ->requiresConfirmation()
                    ->action(function (\Illuminate\Database\Eloquent\Collection $records) {
                        $queued = 0;
                        foreach ($records as $record) {
                            if (in_array($record->status, ['draft', 'cancelled'], true)) {
                                continue;
                            }
                            // Settings > Document Numbering: Link to A/C = No
                            if (! \App\Services\DocumentNumberingService::linksToAutoCount((int) $record->source_branch_id, 'DN')) {
                                continue;
                            }
                            $record->forceFill(['autocount_sync_status' => 'queued'])->save();
                            $queued++;
                        }

                        \Filament\Notifications\Notification::make()
                            ->title($queued.' debit note(s) queued for AutoCount sync.')
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDebitNotes::route('/'),
        ];
    }
}
