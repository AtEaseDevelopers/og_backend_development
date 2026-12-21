<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Actions\IssueCreditNote;
use App\Domains\Billing\Models\CreditNote;
use App\Filament\Resources\CreditNoteResource\Pages;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Credit Notes (client, 6 Dec 2026): issued from a Goods Return Slip on the CSN page, against the CSN's invoice. This
 * list is to find them, open the PDF and send one to LHDN again when that failed.
 */
class CreditNoteResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission. */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = CreditNote::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-receipt-refund';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Credit Notes';

    protected static ?int $navigationSort = 25;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Credit note no.')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('credit_date')->label('Date')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('customer.company_name')->label('Customer')->searchable(),
                // a Credit Note of a voided Other Invoice shows that invoice's number (user, 12 Dec 2026)
                Tables\Columns\TextColumn::make('invoice.number')->label('Invoice no.')->searchable()
                    ->default(fn (CreditNote $record) => $record->other_invoice_id ? \App\Domains\Billing\Models\OtherInvoice::query()->withoutGlobalScopes()->whereKey($record->other_invoice_id)->value('number') : null),
                Tables\Columns\TextColumn::make('consignmentNote.number')->label('CSN no.')->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('goodsReturnSlip.number')->label('Goods Return Slip')->placeholder('—'),
                Tables\Columns\TextColumn::make('total_amount')->label('Total')->money('MYR'),
                Tables\Columns\TextColumn::make('refund_amount')->label('Paid back')->money('MYR'),
                Tables\Columns\TextColumn::make('einvoice_status')
                    ->label('e-Invoice')
                    ->badge()
                    ->formatStateUsing(fn (CreditNote $record) => $record->einvoiceLabel())
                    ->color(fn ($state) => match ($state) {
                        'valid' => 'success',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
                // AC Sync: the AutoCount Credit Note DocNo once created, else Not synced / Queued / Failed.
                Tables\Columns\TextColumn::make('autocount_sync_status')->label('AC Sync')->badge()
                    ->formatStateUsing(fn ($state, CreditNote $record) => filled($record->autocount_doc_no)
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
                    ->url(fn (CreditNote $record): string => route('filament.admin.credit-notes.pdf', ['tenant' => Filament::getTenant(), 'creditNote' => $record->id]))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('resend')
                    ->label('Send to LHDN again')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (CreditNote $record) => $record->invoice_id && $record->einvoice_status === 'failed' && \App\Support\Permissions::allows('billing.credit_note'))
                    ->action(function (CreditNote $record): void {
                        $note = app(IssueCreditNote::class)->submitEinvoice($record, $record->invoice, auth()->user());
                        $note->einvoice_status === 'valid'
                            ? Notification::make()->title('Sent to LHDN')->success()->send()
                            : Notification::make()->title('LHDN did not accept it')->danger()->send();
                    }),
            ])
            ->bulkActions([
                // Queue credit notes so the plugin creates an AutoCount Credit Note crediting the original invoice.
                Tables\Actions\BulkAction::make('queueAutoCount')
                    ->label('Queue for AutoCount')
                    ->icon('heroicon-o-arrow-up-on-square-stack')
                    ->color('info')
                    ->requiresConfirmation()
                    ->action(function (\Illuminate\Database\Eloquent\Collection $records) {
                        // Settings > Document Numbering: Link to A/C = No
                        $records = $records->filter(fn (CreditNote $record) => \App\Services\DocumentNumberingService::linksToAutoCount((int) $record->source_branch_id, 'CN'));
                        $records->each(fn (CreditNote $record) => $record->forceFill(['autocount_sync_status' => 'queued'])->save());

                        Notification::make()
                            ->title($records->count().' credit note(s) queued for AutoCount sync.')
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreditNotes::route('/'),
        ];
    }
}
