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

    /**
     * The CSN's subsheets under the page, once it has any (user, 19 Dec 2026): a subsheet is deleted here, with the
     * whole CSN in view, not on Dispatch > Subsheets.
     */
    /**
     * The questions of a Cash return on the Goods Return Slip window: Create credit note?, Create refund note?,
     * Charge a cancellation fee? - the Void order window's own fields. None for a credit term or a COD CSN (the slip
     * only: the order is voided afterwards with the cancellation charge; COD as term, end user via user 25 Dec 2026),
     * or when the order cannot be voided.
     *
     * @return list<\Filament\Forms\Components\Component>
     */
    public static function voidQuestions(\App\Domains\Consignment\Models\ConsignmentNote $csn): array
    {
        $order = $csn->quotation;

        if (! $order || ! \App\Domains\Quotation\Actions\VoidOrder::paidUpFront($csn->order_type) || ! \App\Domains\Quotation\Actions\VoidOrder::allowed($order, auth()->user())) {
            return [];
        }

        return array_values(array_filter(
            \App\Domains\Quotation\Actions\VoidOrder::formSchema($order),
            fn ($field) => in_array($field->getName(), ['credit_note', 'refund_note', 'charge', 'charge_amount'], true),
        ));
    }

    public function getRelationManagers(): array
    {
        return $this->getRecord()->subsheets()->exists()
            ? [ConsignmentNoteResource\RelationManagers\SubsheetsRelationManager::class]
            : [];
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
            // changes - a Credit Note from it. A button of its own, no "Goods return" menu; no Issue Credit Note any
            // more: the return is the slip only, money paid back is a refund note made on Billing -> Refund Notes
            // (user, 10 Dec 2026)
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
                        ...GoodsReturnSlip::reasonFields(),
                        Forms\Components\TextInput::make('collected_by')->label('Collected by')->maxLength(255),
                        Forms\Components\Textarea::make('remarks')->label('Remark')->rows(2),
                        // a Cash / COD return (client's list no. 14, via user 19 Dec 2026): is a Credit Note, a Refund
                        // Note or a cancellation charge needed? Any of them voids the order with the slip
                        ...(static::voidQuestions($record) === [] ? [] : [
                            Forms\Components\Fieldset::make('Choosing any of these voids the order')
                                ->schema(static::voidQuestions($record))
                                ->columns(1),
                        ]),
                    ])
                    ->action(function (array $data) use ($record): void {
                        try {
                            $order = $record->quotation;
                            // Other: the reason as typed
                            $data['reason'] = GoodsReturnSlip::reasonOf($data);
                            $void = static::voidQuestions($record) !== []
                                && (($data['credit_note'] ?? false) || ($data['refund_note'] ?? false) || ($data['charge'] ?? false));

                            [$slip, $done] = \Illuminate\Support\Facades\DB::transaction(function () use ($record, $data, $order, $void): array {
                                $slip = app(CreateGoodsReturnSlip::class)->execute($record, $data, auth()->user());
                                $done = $void ? app(\App\Domains\Quotation\Actions\VoidOrder::class)->execute(
                                    $order, auth()->user(),
                                    'Goods return '.$slip->number.': '.GoodsReturnSlip::reasonText($data['reason']),
                                    \App\Domains\Quotation\Actions\VoidOrder::chargeOf($data),
                                    \App\Domains\Quotation\Actions\VoidOrder::creditNoteOf($data),
                                    \App\Domains\Quotation\Actions\VoidOrder::refundNoteOf($data),
                                ) : null;

                                return [$slip, $done];
                            });

                            if ($done !== null) {
                                \App\Domains\Quotation\Actions\VoidOrder::notify($order->orderNumber(), $done);
                            }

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
