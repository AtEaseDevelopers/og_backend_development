<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Actions\CreateRefundNote;
use App\Domains\Billing\Models\RefundNote;
use App\Filament\Resources\RefundNoteResource\Pages;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Refund notes: created by hand with New refund note on this page only (user, 10 Dec 2026); completed notes join the AutoCount sync. */
class RefundNoteResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = RefundNote::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-receipt-refund';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Refund Notes';

    protected static ?int $navigationSort = 24;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // values stacked in a cell so the table needs no sideways scroll and View / PDF stay in sight
                // (client, 18 Dec 2026): the date under the number, the order under the customer
                Tables\Columns\TextColumn::make('number')->searchable()->sortable()
                    ->description(fn (RefundNote $r) => $r->created_at?->format('d/m/Y H:i')),
                Tables\Columns\TextColumn::make('customer.company_name')->label('Customer')->searchable()->wrap()
                    ->description(fn (RefundNote $r) => $r->quotation?->number),
                Tables\Columns\TextColumn::make('amount')->money('MYR'),
                // the Goods Return Slips of the note's order (client's list no. 12, via user 19 Dec 2026)
                Tables\Columns\TextColumn::make('goods_return')->label('Goods return')->placeholder('—')
                    ->state(fn (RefundNote $r) => $r->goodsReturnSlips()->pluck('number')->implode(', ') ?: null),
                Tables\Columns\TextColumn::make('knock_off_invoice_number')->label('Knock-off invoice')->placeholder('—')
                    ->description(fn (RefundNote $r) => $r->bank_account ? 'Bank: '.$r->bank_account : null),
                Tables\Columns\TextColumn::make('remarks')->label('Remarks')->limit(40)->tooltip(fn (RefundNote $r) => $r->remarks)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state) => $state === 'completed' ? 'success' : 'warning')
                    ->description(fn (RefundNote $r) => $r->autocount_sync_status ? 'AutoCount: '.$r->autocount_sync_status : null),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(['draft' => 'Draft', 'completed' => 'Completed']),
            ])
            // a click on the row opens the note's details (client, 18 Dec 2026: nothing opened, no PDF, no reprint)
            ->recordAction('details')
            ->actions([
                Tables\Actions\Action::make('details')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (RefundNote $r) => 'Refund note '.$r->number)
                    ->modalWidth('2xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->infolist(fn (\Filament\Infolists\Infolist $infolist) => $infolist->columns(2)->schema([
                        \Filament\Infolists\Components\TextEntry::make('number')->label('Refund note no.'),
                        \Filament\Infolists\Components\TextEntry::make('status')->badge()->color(fn ($state) => $state === 'completed' ? 'success' : 'warning')->formatStateUsing(fn ($state) => ucfirst((string) $state)),
                        \Filament\Infolists\Components\TextEntry::make('created_at')->label('Created')->dateTime('d/m/Y H:i'),
                        \Filament\Infolists\Components\TextEntry::make('completed_at')->label('Completed')->dateTime('d/m/Y H:i')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('customer.company_name')->label('Customer')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('amount')->money('MYR'),
                        \Filament\Infolists\Components\TextEntry::make('quotation.number')->label('Order')->placeholder('—')
                            ->url(fn (RefundNote $r) => $r->quotation_id ? \App\Filament\Pages\OrderDetail::urlFor('order', $r->quotation_id) : null),
                        \Filament\Infolists\Components\TextEntry::make('csn_numbers')->label('CSN')->placeholder('—')
                            ->state(fn (RefundNote $r) => $r->consignmentNotes()->pluck('number')->implode(', ') ?: null),
                        \Filament\Infolists\Components\TextEntry::make('invoice.number')->label('Bill')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('knock_off_invoice_number')->label('Knock-off invoice')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('bank_account')->label('Refund bank account')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('remarks')->label('Remarks')->placeholder('—')->columnSpanFull(),
                        // the order's Goods Return Slips (user, 19 Dec 2026): made on Void order, they go with the note
                        \Filament\Infolists\Components\TextEntry::make('goods_returned')->label('Goods returned')->columnSpanFull()
                            ->visible(fn (RefundNote $r) => $r->goodsReturnSlips()->isNotEmpty())
                            ->listWithLineBreaks()
                            ->state(fn (RefundNote $r) => $r->goodsReturnSlips()->map(fn ($slip) => $slip->number
                                .' · CSN '.($slip->consignmentNote?->number ?? '—')
                                .' · '.$slip->itemsSummary()
                                .' · '.$slip->reasonLabel()
                                .($slip->collected_by ? ' · collected by '.$slip->collected_by : ''))->all()),
                        \Filament\Infolists\Components\TextEntry::make('creator.name')->label('Created by')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('autocount_sync_status')->label('AutoCount')->placeholder('—'),
                    ]))
                    ->extraModalFooterActions(fn (RefundNote $r) => [
                        Tables\Actions\Action::make('pdfInDetails')
                            ->label('View / print PDF')
                            ->icon('heroicon-o-printer')
                            ->url(route('filament.admin.refund-notes.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'refundNote' => $r->id]))
                            ->openUrlInNewTab(),
                    ]),
                Tables\Actions\Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-printer')
                    ->url(fn (RefundNote $r): string => route('filament.admin.refund-notes.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'refundNote' => $r->id]))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('complete')
                    ->label('Complete refund')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (RefundNote $r) => ! $r->isCompleted())
                    ->form(fn (RefundNote $r) => [
                        Forms\Components\TextInput::make('bank_account')->label('Refund bank account')->default($r->bank_account)->required(),
                        Forms\Components\Textarea::make('remarks')->label('Payment remarks')->default($r->remarks)->required(),
                    ])
                    ->action(function (RefundNote $record, array $data) {
                        app(CreateRefundNote::class)->complete($record, auth()->user(), $data['bank_account'], $data['remarks']);
                        Notification::make()->title('Refund note completed — queued for AutoCount after EOD')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRefundNotes::route('/'),
        ];
    }
}
