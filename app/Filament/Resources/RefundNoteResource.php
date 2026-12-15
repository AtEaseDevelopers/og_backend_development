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
                Tables\Columns\TextColumn::make('number')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('created_at')->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('customer.company_name')->label('Customer')->searchable(),
                Tables\Columns\TextColumn::make('quotation.number')->label('Order'),
                Tables\Columns\TextColumn::make('amount')->money('MYR'),
                Tables\Columns\TextColumn::make('knock_off_invoice_number')->label('Knock-off invoice')->placeholder('—'),
                Tables\Columns\TextColumn::make('bank_account')->placeholder('—'),
                Tables\Columns\TextColumn::make('remarks')->label('Remarks')->limit(40)->tooltip(fn (RefundNote $r) => $r->remarks)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state) => $state === 'completed' ? 'success' : 'warning'),
                Tables\Columns\TextColumn::make('autocount_sync_status')->label('AutoCount')->badge()->color('gray'),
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
                        \Filament\Infolists\Components\TextEntry::make('invoice.number')->label('Bill')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('knock_off_invoice_number')->label('Knock-off invoice')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('bank_account')->label('Refund bank account')->placeholder('—'),
                        \Filament\Infolists\Components\TextEntry::make('remarks')->label('Remarks')->placeholder('—')->columnSpanFull(),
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
