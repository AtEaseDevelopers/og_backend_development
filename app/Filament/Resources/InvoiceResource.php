<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Models\Invoice;
use App\Enums\InvoiceStatus;
use App\Filament\Resources\InvoiceResource\Pages;
use Filament\Facades\Filament;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class InvoiceResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = Invoice::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-document-currency-dollar';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 16; // Invoices and Other Invoices above Payment Records (user, 10 Dec 2026)

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make()->schema([
                Infolists\Components\TextEntry::make('number'),
                Infolists\Components\TextEntry::make('sourceBranch.name')->label('Company'),
                Infolists\Components\TextEntry::make('customer.company_name')->label('Customer'),
                Infolists\Components\TextEntry::make('type')->badge()->formatStateUsing(fn ($state, $record) => $record->isDebitNote() ? 'debit_note' : $state),
                Infolists\Components\TextEntry::make('billing_month'),
                Infolists\Components\TextEntry::make('status')->badge(),
                Infolists\Components\TextEntry::make('subtotal')->money('MYR'),
                Infolists\Components\TextEntry::make('tax_amount')->money('MYR'),
                Infolists\Components\TextEntry::make('rounding_amount')->money('MYR'),
                Infolists\Components\TextEntry::make('total_amount')->money('MYR'),
                Infolists\Components\TextEntry::make('invoice_date')->date(),
                Infolists\Components\TextEntry::make('due_date')->date(),
            ])->columns(3),
            Infolists\Components\RepeatableEntry::make('lines')
                ->schema([
                    Infolists\Components\TextEntry::make('description'),
                    Infolists\Components\TextEntry::make('amount')->money('MYR'),
                    Infolists\Components\TextEntry::make('consignment_note_id')->label('CSN ID'),
                ])
                ->columns(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) => $query->with(['quotation.saLocation', 'sourceBranch'])
                // a Debit Note is on its own page, Billing > Debit Notes (user, 19 Dec 2026)
                ->whereNull('invoices.debit_of_invoice_id'))
            ->columns([
                // values stacked in a cell so the table needs no sideways scroll at laptop width (user, 19 Dec 2026: as Lorry Database)
                // under the number: a Term invoice's billing month; a Cash Bill / COD invoice's date (user, 10 Dec 2026)
                Tables\Columns\TextColumn::make('number')->searchable()->sortable()
                    ->description(fn (Invoice $record) => in_array($record->type, ['cash_bill', 'cod'], true)
                        ? ($record->invoice_date ?? $record->created_at)?->format('d/m/Y')
                        : $record->billing_month),
                // under the customer: the branch the invoice belongs to (user, 10 Dec 2026): its order's branch
                Tables\Columns\TextColumn::make('customer.company_name')->searchable()->wrap()
                    ->description(fn (Invoice $record) => $record->quotation?->saLocation?->name ?? $record->sourceBranch?->name),
                // a Debit Note reads so (client, 17 Dec 2026)
                Tables\Columns\TextColumn::make('type')->badge()->formatStateUsing(fn ($state, $record) => $record->isDebitNote() ? 'debit_note' : $state),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('total_amount')->money('MYR')
                    ->description(fn (Invoice $record) => $record->due_date ? 'Due '.\Illuminate\Support\Carbon::parse($record->due_date)->format('d/m/Y') : null),
                // AC Sync: shows the AutoCount document number once the plugin has created it, else the sync state
                // (Not synced / Queued / Failed). Queue an invoice from the bulk action below; the plugin pulls it.
                Tables\Columns\TextColumn::make('autocount_sync_status')
                    ->label('AC Sync')
                    ->badge()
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
            ->filters([
                // one customer and a date range (user, 14 Dec 2026): "View all" of the customer page's Cash received
                // card opens this list with the customer and Cash Bill picked
                Tables\Filters\SelectFilter::make('customer')
                    ->label('Customer')
                    ->relationship('customer', 'company_name')
                    ->searchable(),
                Tables\Filters\Filter::make('invoice_date')
                    ->form([
                        \Filament\Forms\Components\DatePicker::make('from')->label('Date from')->native(false)->displayFormat('d/m/Y'),
                        \Filament\Forms\Components\DatePicker::make('until')->label('Date to')->native(false)->displayFormat('d/m/Y'),
                    ])
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('invoice_date', '>=', $date))
                        ->when($data['until'] ?? null, fn ($q, $date) => $q->whereDate('invoice_date', '<=', $date)))
                    ->indicateUsing(fn (array $data) => array_filter([
                        ($data['from'] ?? null) ? 'From '.\Illuminate\Support\Carbon::parse($data['from'])->format('d/m/Y') : null,
                        ($data['until'] ?? null) ? 'To '.\Illuminate\Support\Carbon::parse($data['until'])->format('d/m/Y') : null,
                    ])),
                Tables\Filters\SelectFilter::make('type')->options([
                    'cash_bill' => 'Cash Bill',
                    'cod' => 'COD',
                    'term' => 'Term',
                    'forfeit' => 'Forfeit',
                    'additional' => 'Additional',
                ]),
                Tables\Filters\SelectFilter::make('status')
                    ->options(collect(InvoiceStatus::cases())->mapWithKeys(
                        fn ($c) => [$c->value => ucfirst(str_replace('_', ' ', $c->value))]
                    )),
                Tables\Filters\SelectFilter::make('autocount_sync_status')
                    ->label('AC Sync')
                    ->options([
                        'not_synced' => 'Not synced',
                        'queued' => 'Queued',
                        'synced' => 'Synced',
                        'failed' => 'Failed',
                    ]),
                Tables\Filters\SelectFilter::make('branch')
                    ->label('Branch')
                    ->options(fn () => \App\Domains\MasterData\Models\SaLocation::query()
                        ->when(\App\Support\CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                        ->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('quotation', fn ($q) => $q->where('sa_location_id', $data['value']))
                        : $query),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('previewPdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->url(fn (Invoice $record): string => static::pdfUrl($record))
                    ->openUrlInNewTab(),
                static::sendAction(Tables\Actions\Action::make('sendToCustomer')),
            ])
            ->bulkActions([
                // Manually queue the selected invoices for AutoCount: the plugin's background pull turns each into a
                // Cash Sale (Cash Bills) or Sales Invoice (others) and reports its DocNo back into the AC Sync column.
                Tables\Actions\BulkAction::make('queueAutoCount')
                    ->label('Queue for AutoCount')
                    ->icon('heroicon-o-arrow-up-on-square-stack')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalDescription('Queue the selected invoices so the AutoCount plugin creates them. Draft and cancelled invoices are skipped.')
                    ->action(function (\Illuminate\Database\Eloquent\Collection $records) {
                        $queued = 0;
                        foreach ($records as $record) {
                            if (in_array($record->status, ['draft', 'cancelled'], true)) {
                                continue; // only real invoices sync to AutoCount
                            }
                            // Settings > Document Numbering: Link to A/C = No
                            if (! \App\Services\DocumentNumberingService::linksToAutoCount((int) $record->source_branch_id, match (true) { $record->isDebitNote() => 'DN', $record->type === 'cash_bill' => 'CBL', $record->type === 'cod' => 'CIV', default => 'INV' })) {
                                continue;
                            }
                            $record->forceFill(['autocount_sync_status' => 'queued'])->save();
                            $queued++;
                        }

                        \Filament\Notifications\Notification::make()
                            ->title($queued.' invoice(s) queued for AutoCount sync.')
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /**
     * Section G: email the confirmed Invoice / Cash Bill (PDF attached) to the customer.
     * Shared by the table row and the view page header.
     */
    public static function sendAction(\Filament\Actions\Action|Tables\Actions\Action $action): \Filament\Actions\Action|Tables\Actions\Action
    {
        return $action
            ->label(fn (Invoice $record) => $record->sent_at ? 'Resend to customer' : 'Send to customer')
            ->icon('heroicon-o-envelope')
            ->color('info')
            ->visible(fn (Invoice $record) => ! in_array($record->status, ['draft', 'cancelled'], true))
            ->form(fn (Invoice $record) => [
                \Filament\Forms\Components\TextInput::make('email')
                    ->label('Send to')
                    ->email()
                    ->default($record->customer?->email)
                    ->required(),
                \Filament\Forms\Components\Textarea::make('note')->label('Message to customer (optional)')->rows(2),
                \Filament\Forms\Components\Placeholder::make('last')
                    ->label('Last sent')
                    ->content($record->sent_at?->format('d/m/Y H:i') ?? 'Never')
                    ->visible((bool) $record->sent_at),
            ])
            ->action(function (Invoice $record, array $data) {
                try {
                    $log = app(\App\Domains\Billing\Actions\SendInvoice::class)->execute($record, auth()->user(), $data['email'], $data['note'] ?? null);

                    \Filament\Notifications\Notification::make()
                        ->title($log->status === 'sent' ? 'Invoice emailed to '.$data['email'] : 'Invoice not sent: '.($log->error ?? $log->status))
                        ->{$log->status === 'sent' ? 'success' : 'warning'}()
                        ->send();
                } catch (\Throwable $e) {
                    \Filament\Notifications\Notification::make()->title($e->getMessage())->danger()->send();
                }
            });
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function pdfUrl(Invoice $record): string
    {
        return route('filament.admin.invoices.pdf', [
            'tenant' => Filament::getTenant(),
            'invoice' => $record,
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
            'view' => Pages\ViewInvoice::route('/{record}'),
        ];
    }
}
