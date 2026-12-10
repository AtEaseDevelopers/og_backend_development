<?php

namespace App\Filament\Resources\ConsignmentNoteResource\Pages;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Enums\CsnStatus;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Support\CsnViewData;
use App\Domains\Billing\Actions\CreateGoodsReturnSlip;
use App\Domains\Billing\Actions\IssueCreditNote;
use App\Domains\Billing\Models\GoodsReturnSlip;
use App\Support\Permissions;
use Filament\Actions;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Throwable;

class ViewConsignmentNote extends ViewRecord
{
    protected static string $resource = ConsignmentNoteResource::class;

    public function getRelationManagers(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        /** @var ConsignmentNote $record */
        $record = $this->getRecord();

        return [
            Actions\Action::make('previewPdf')
                ->label('Preview PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->url(fn (): string => ConsignmentNoteResource::pdfUrl($record))
                ->openUrlInNewTab(),
            // Edit, while the CSN may be amended (client, 6 Dec 2026: 15 minutes after it is created, to correct a typo;
            // a super admin afterwards too). It was taken off this page on 27 Oct 2026.
            Actions\Action::make('edit')
                ->label(fn () => ConsignmentNoteResource::editLabel($record))
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->url(fn (): string => ConsignmentNoteResource::getUrl('edit', ['record' => $record]))
                ->visible(fn (): bool => ConsignmentNoteResource::canEdit($record)),
            // a failed delivery's goods are back at the warehouse and wait for a lorry (client, 6 Dec 2026)
            Actions\Action::make('receiveAtWarehouse')
                ->label('Receive at warehouse')
                ->icon('heroicon-o-building-storefront')
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription('The goods of the failed delivery are back at the warehouse. They wait there for a lorry until the delivery is reassigned.')
                ->visible(fn (): bool => ($failed = \App\Domains\Delivery\Actions\ReceiveFailedDeliveryAtWarehouse::openFor($record)) !== null && $failed->received_at === null)
                ->action(function () use ($record): void {
                    try {
                        $failed = \App\Domains\Delivery\Actions\ReceiveFailedDeliveryAtWarehouse::openFor($record);
                        abort_unless($failed, 404);
                        $failed = app(\App\Domains\Delivery\Actions\ReceiveFailedDeliveryAtWarehouse::class)->execute($failed, auth()->user());
                        Notification::make()->title('Received at '.$failed->received_location)->body('Waiting for a lorry. Reassign it from Failed Delivery Review.')->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            // goods given back to the customer (client, 6 Dec 2026): the slip to sign, then - when the invoice amount
            // changes - a Credit Note from it. Two buttons of their own, no "Goods return" menu (user, 10 Dec 2026);
            // Issue Credit Note shows once a slip waits for one
            ...[
                Actions\Action::make('goodsReturnSlip')
                    ->label('Goods Return Slip')
                    ->color('gray')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->modalHeading('Goods Return Slip')
                    ->modalSubmitActionLabel('Create slip')
                    ->visible(fn (): bool => Permissions::can(ConsignmentNoteResource::class, 'edit')
                        && ! $record->isMovedIn()
                        && $record->status !== CsnStatus::Cancelled
                        && collect(CreateGoodsReturnSlip::remaining($record))->contains(fn (array $line) => $line['left'] > 0))
                    ->form(fn (): array => [
                        Forms\Components\Fieldset::make('Quantity returned')
                            ->schema(collect(CreateGoodsReturnSlip::remaining($record))
                                ->filter(fn (array $line) => $line['left'] > 0)
                                ->map(fn (array $line, int $id) => Forms\Components\TextInput::make('items.'.$id)
                                    ->label($line['item_name'].' (of '.CreateGoodsReturnSlip::qty($line['left']).')')
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue($line['left'])
                                    ->default($line['left'])
                                    ->suffix($line['uom'] ?: null))
                                ->values()
                                ->all())
                            ->columns(2),
                        Forms\Components\DatePicker::make('return_date')->label('Return date')->default(now())->required(),
                        Forms\Components\Select::make('reason')->label('Reason')->options(GoodsReturnSlip::REASONS)->required(),
                        Forms\Components\TextInput::make('collected_by')->label('Collected by')->maxLength(255),
                        Forms\Components\Textarea::make('remarks')->label('Remark')->rows(2),
                    ])
                    ->action(function (array $data) use ($record): void {
                        try {
                            $slip = app(CreateGoodsReturnSlip::class)->execute($record, $data, auth()->user());
                            Notification::make()
                                ->title('Goods Return Slip '.$slip->number.' created')
                                ->success()
                                ->actions([
                                    \Filament\Notifications\Actions\Action::make('open')
                                        ->label('Open slip (PDF)')
                                        ->url(route('filament.admin.goods-return-slips.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'slip' => $slip->id]), shouldOpenInNewTab: true),
                                ])
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Actions\Action::make('issueCreditNote')
                    ->label('Issue Credit Note')
                    ->color('gray')
                    ->icon('heroicon-o-receipt-refund')
                    ->modalHeading('Issue Credit Note')
                    ->modalSubmitActionLabel('Issue Credit Note')
                    ->visible(fn (): bool => Permissions::allows('billing.credit_note')
                        && $record->goodsReturnSlips()->whereDoesntHave('creditNote')->exists())
                    ->form(function () use ($record): array {
                        $slips = $record->goodsReturnSlips()->whereDoesntHave('creditNote')->orderBy('id')->get();
                        $invoice = IssueCreditNote::invoiceOf($record);

                        return [
                            Forms\Components\Placeholder::make('invoice')
                                ->label('Invoice')
                                ->content($invoice
                                    ? $invoice->number.' · RM '.number_format(max(0, IssueCreditNote::creditable($invoice)), 2).' left to credit'
                                    : 'This CSN is not on an invoice yet.'),
                            Forms\Components\Select::make('slip_id')
                                ->label('Goods Return Slip')
                                ->options($slips->mapWithKeys(fn (GoodsReturnSlip $slip) => [$slip->id => $slip->number.' · '.$slip->itemsSummary()])->all())
                                ->default($slips->first()?->id)
                                ->selectablePlaceholder(false)
                                ->required()
                                ->live()
                                ->afterStateUpdated(fn ($state, Forms\Set $set) => $set('amount', number_format(IssueCreditNote::suggest($slips->firstWhere('id', (int) $state) ?? $slips->first())['subtotal'], 2, '.', ''))),
                            Forms\Components\TextInput::make('amount')
                                ->label('Credit amount before tax (RM)')
                                ->numeric()
                                ->minValue(0.01)
                                ->default($slips->first() ? number_format(IssueCreditNote::suggest($slips->first())['subtotal'], 2, '.', '') : null)
                                ->required(),
                            Forms\Components\TextInput::make('refund_amount')
                                ->label('Money paid back to the customer (RM)')
                                ->numeric()
                                ->minValue(0)
                                ->default(0),
                        ];
                    })
                    ->action(function (array $data) use ($record): void {
                        try {
                            $slip = $record->goodsReturnSlips()->findOrFail($data['slip_id']);
                            $note = app(IssueCreditNote::class)->execute($slip, $data, auth()->user());
                            Notification::make()
                                ->title('Credit Note '.$note->number.' issued')
                                ->body(implode(' ', array_filter([
                                    'RM '.number_format((float) $note->total_amount, 2).' off invoice '.$note->invoice?->number.'.',
                                    $note->einvoice_status === 'valid' ? 'Sent to LHDN.' : ($note->einvoice_status === 'failed' ? 'LHDN did not accept it: send it again from Billing, Credit Notes.' : null),
                                    $note->refund_note_id ? 'A refund note waits in Billing, Refund Notes.' : null,
                                ])))
                                ->success()
                                ->actions([
                                    \Filament\Notifications\Actions\Action::make('open')
                                        ->label('Open credit note (PDF)')
                                        ->url(route('filament.admin.credit-notes.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'creditNote' => $note->id]), shouldOpenInNewTab: true),
                                ])
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
            ],
            Actions\Action::make('assignLorry')
                ->label('Assign to Lorry')
                ->icon('heroicon-o-truck')
                ->modalHeading('Assign to Lorry')
                ->modalSubmitActionLabel('Submit')
                ->modalCancelActionLabel('Cancel')
                ->visible(fn () => ! $record->deliveryOrder()->exists()
                    && $record->status !== CsnStatus::Cancelled
                    && $record->canAssignToLorry())
                ->form(fn () => ConsignmentNoteResource::assignLorryFormSchema(null, collect([$record])))
                ->action(function (array $data) use ($record) {
                    try {
                        ConsignmentNoteResource::runAssignAndSubsheets($record, $data);
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            // the CSN's transfer code changed (client, 8 Dec 2026: J to O): on a lorry already, it moves to that lorry's
            // job of the new code at once; the change is on the audit log. Not for a user bound to transfer codes
            Actions\Action::make('changeTransferCode')
                ->label('Change transfer code')
                ->icon('heroicon-o-arrows-right-left')
                ->color('gray')
                ->visible(fn (): bool => Permissions::can(ConsignmentNoteResource::class, 'edit')
                    && ConsignmentNoteResource::staffTransferCodes() === null
                    && ! $record->isMovedIn()
                    && ! in_array($record->status, [CsnStatus::Cancelled, CsnStatus::Delivered], true))
                ->modalHeading('Change the transfer code of '.$record->number)
                ->modalDescription('A CSN on a lorry moves to that lorry\'s job of the new code. The old job is kept.')
                ->modalSubmitActionLabel('Change')
                ->form([
                    \Filament\Forms\Components\Select::make('transfer_code')
                        ->label('Transfer code')
                        ->placeholder('None')
                        ->options(fn () => ConsignmentNoteResource::transferCodeOptions('transfer'))
                        ->default(fn () => $record->transferCode?->code)
                        ->searchable(),
                ])
                ->action(function (array $data) use ($record): void {
                    try {
                        $code = filled($data['transfer_code'] ?? null) ? \App\Domains\MasterData\Models\TransferCode::query()->where('code', $data['transfer_code'])->firstOrFail() : null;
                        $changed = app(\App\Domains\Dispatch\Actions\ChangeCsnTransferCode::class)->execute($record->fresh(), $code, auth()->user());
                        Notification::make()->title($changed ? 'Transfer code changed to '.($code?->code ?? 'none') : 'The transfer code is the same')->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Transfer code not changed')->body(ucfirst($e->getMessage()))->danger()->send();
                    }
                }),
            Actions\Action::make('addSubsheets')
                ->label('Add Subsheets')
                ->icon('heroicon-o-document-duplicate')
                ->color('warning')
                // no lorry needed on the CSN first; the subsheet's own lorry is optional (assigned later)
                ->visible(fn () => ! $record->isMovedIn() && $record->status !== CsnStatus::Cancelled)
                ->form(ConsignmentNoteResource::subsheetCreateForm())
                ->action(function (array $data) use ($record) {
                    try {
                        $created = ConsignmentNoteResource::createSubsheetsForLorries(
                            $record->fresh(['deliveryOrder']),
                            collect($data['sub_lorry_ids'] ?? []),
                            $data
                        );

                        Notification::make()
                            ->title($created ? "{$created} subsheet(s) created" : 'No subsheets created')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\ViewEntry::make('consignment_note_view')
                    ->hiddenLabel()
                    ->view('filament.infolists.consignment-note-view')
                    ->viewData(fn (ConsignmentNote $record): array => app(CsnViewData::class)->for($record)),
            ])
            ->columns(1);
    }
}
