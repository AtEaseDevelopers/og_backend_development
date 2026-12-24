<?php

namespace App\Filament\Resources\RefundNoteResource\Pages;

use App\Domains\Billing\Actions\CreateGoodsReturnSlip;
use App\Domains\Billing\Actions\CreateRefundNote;
use App\Domains\Billing\Models\GoodsReturnSlip;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Customer;
use App\Filament\Resources\RefundNoteResource;
use App\Support\CurrentCompany;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use App\Filament\Concerns\HasExcelColumnFilters;

class ListRefundNotes extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = RefundNoteResource::class;

    /** The Goods Return Slips under the Refund Notes, on the same page (client's list no. 12, via user 19 Dec 2026). */
    protected function getFooterWidgets(): array
    {
        return [\App\Filament\Widgets\GoodsReturnSlipsTable::class];
    }

    /**
     * "New refund note" (user, 10 Dec 2026): a refund note is created here only, by hand.
     *
     * The window has two sections (end user via user, 24 Dec 2026: the same as the Goods Return Slip of a CSN, then the
     * refund): **Goods return** - the CSN, the quantity returned of each item, the date, the reason, who collected -
     * and **Refund** - the amount to pay back. Either one alone or both: a Goods Return Slip, a Refund Note, or the two
     * together, the note then carrying the CSN's order so it shows the goods returned.
     */
    protected function getHeaderActions(): array
    {
        $canReturn = fn (): bool => Permissions::can(\App\Filament\Resources\ConsignmentNoteResource::class, 'edit');
        $on = fn (string $toggle) => fn (Forms\Get $get): bool => (bool) $get($toggle);

        return [
            Action::make('newRefundNote')
                ->label('New refund note')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => Permissions::can(RefundNoteResource::class, 'create'))
                ->modalHeading('New refund note')
                ->modalSubmitActionLabel('Create')
                ->modalWidth('2xl')
                ->form([
                    Forms\Components\Select::make('customer_id')
                        ->label('Customer')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => Customer::query()
                            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                            ->where(fn ($q) => $q->where('company_name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                            ->orderBy('company_name')->limit(30)->get()
                            ->mapWithKeys(fn (Customer $c) => [$c->id => trim(($c->code ? $c->code.' — ' : '').$c->company_name)])->all())
                        ->getOptionLabelUsing(fn ($value): ?string => ($c = Customer::query()->find($value)) ? trim(($c->code ? $c->code.' — ' : '').$c->company_name) : null)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Forms\Set $set): void {
                            $set('source', null);
                            $set('consignment_note_id', null);
                            $set('items', []);
                        }),
                    // which CSN the return / refund is for: found by its number or its order's; the customer follows
                    Forms\Components\Select::make('consignment_note_id')
                        ->label('CSN')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search, Forms\Get $get): array => static::csnOptions($search, $get('customer_id')))
                        ->getOptionLabelUsing(fn ($value): ?string => ($csn = ConsignmentNote::query()->with('quotation.portalEnquiry')->find($value)) ? static::csnLabel($csn) : null)
                        ->required($on('goods_return'))
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get): void {
                            $csn = filled($state) ? ConsignmentNote::query()->find($state) : null;

                            if ($csn && blank($get('customer_id')) && $csn->customer_id) {
                                $set('customer_id', $csn->customer_id);
                            }

                            // every item starts at what can still be returned, as on the CSN's own window
                            $set('items', $csn ? collect(CreateGoodsReturnSlip::remaining($csn))->filter(fn (array $line) => $line['left'] > 0)->map(fn (array $line) => $line['left'])->all() : []);
                        }),
                    Forms\Components\Section::make('Goods return')
                        ->compact()
                        ->visible($canReturn)
                        // two boxes beside each other, so the window stays short
                        ->columns(2)
                        ->schema([
                            Forms\Components\Toggle::make('goods_return')->label('Return goods?')->live()->columnSpanFull(),
                            Forms\Components\Fieldset::make('Quantity returned')
                                ->visible(fn (Forms\Get $get): bool => (bool) $get('goods_return') && filled($get('consignment_note_id')))
                                ->schema(fn (Forms\Get $get): array => static::quantityFields($get('consignment_note_id')))
                                ->columns(2)
                                ->columnSpanFull(),
                            Forms\Components\DatePicker::make('return_date')->label('Return date')->default(now())->required()->visible($on('goods_return')),
                            Forms\Components\TextInput::make('collected_by')->label('Collected by')->maxLength(255)->visible($on('goods_return')),
                            Forms\Components\Group::make(GoodsReturnSlip::reasonFields())->visible($on('goods_return'))->columnSpanFull(),
                            Forms\Components\Textarea::make('return_remarks')->label('Remark')->rows(2)->visible($on('goods_return'))->columnSpanFull(),
                        ]),
                    Forms\Components\Section::make('Refund')
                        ->compact()
                        ->columns(2)
                        ->schema([
                            Forms\Components\Toggle::make('refund')->label('Refund money?')->live()->columnSpanFull(),
                            // the payment record or the credit note the refund is for (user, 10 Dec 2026; was the
                            // invoice / cash bill): its invoice and order follow
                            Forms\Components\Select::make('source')
                                ->label('Payment record / credit note')
                                ->visible($on('refund'))
                                ->options(fn (Forms\Get $get): array => filled($get('customer_id')) ? array_filter([
                                    'Payment records' => \App\Domains\Billing\Models\Payment::query()->with(['receipt', 'invoice:id,number'])
                                        ->where('customer_id', $get('customer_id'))->where('status', '!=', 'cancelled')->latest('id')->limit(200)->get()
                                        ->mapWithKeys(fn (\App\Domains\Billing\Models\Payment $p) => ['p:'.$p->id => implode(' · ', array_filter([
                                            $p->receipt?->number ?: 'Payment '.$p->id,
                                            'RM '.number_format((float) $p->amount, 2),
                                            $p->created_at?->format('d/m/Y'),
                                            $p->invoice?->number,
                                        ]))])->all(),
                                    'Credit notes' => \App\Domains\Billing\Models\CreditNote::query()->with('invoice:id,number')
                                        ->where('customer_id', $get('customer_id'))->latest('id')->limit(200)->get()
                                        ->mapWithKeys(fn (\App\Domains\Billing\Models\CreditNote $c) => ['c:'.$c->id => implode(' · ', array_filter([
                                            $c->number,
                                            'RM '.number_format((float) $c->total_amount, 2),
                                            $c->credit_date?->format('d/m/Y'),
                                            $c->invoice?->number,
                                        ]))])->all(),
                                ]) : [])
                                ->searchable()
                                ->columnSpanFull(),
                            Forms\Components\TextInput::make('amount')->label('Refund amount (RM)')->numeric()->minValue(0.01)->required()->visible($on('refund')),
                            Forms\Components\TextInput::make('bank_account')->label('Refund bank account')->maxLength(255)->visible($on('refund')),
                            Forms\Components\Textarea::make('remarks')->label('Reason / remarks')->rows(2)->required()->visible($on('refund'))->columnSpanFull(),
                        ]),
                ])
                ->action(function (array $data, Action $action) use ($canReturn): void {
                    $return = $canReturn() && ($data['goods_return'] ?? false);
                    $refund = (bool) ($data['refund'] ?? false);

                    if (! $return && ! $refund) {
                        Notification::make()->title('Choose Return goods, Refund money, or both.')->danger()->send();
                        $action->halt();
                    }

                    try {
                        $branch = CurrentCompany::branch() ?? throw new \InvalidArgumentException('Select a company first.');
                        [$slip, $note] = static::createReturnAndRefund($data, $return, $refund, auth()->user(), $branch);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    if ($slip) {
                        Notification::make()->title('Goods Return Slip '.$slip->number.' created')->success()
                            ->actions([
                                \Filament\Notifications\Actions\Action::make('open')
                                    ->label('Open slip (PDF)')
                                    ->url(route('filament.admin.goods-return-slips.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'slip' => $slip->id]), shouldOpenInNewTab: true),
                            ])
                            ->send();
                    }

                    if ($note) {
                        Notification::make()->title('Refund Note '.$note->number.' created')->body('Draft · RM '.number_format((float) $note->amount, 2).'. Press Complete refund once the money is paid back.')->success()->send();
                    }

                    // the Goods return slips table under the notes
                    $this->dispatch('goods-return-slips-changed');
                }),
        ];
    }

    /**
     * The Goods Return Slip and / or the Refund Note of the window, made together or not at all.
     *
     * @return array{0: ?GoodsReturnSlip, 1: ?\App\Domains\Billing\Models\RefundNote}
     */
    public static function createReturnAndRefund(array $data, bool $return, bool $refund, \App\Models\User $actor, \App\Domains\MasterData\Models\Branch|int $branch): array
    {
        $csn = filled($data['consignment_note_id'] ?? null) ? ConsignmentNote::query()->findOrFail($data['consignment_note_id']) : null;

        if ($csn && filled($data['customer_id'] ?? null) && (int) $csn->customer_id !== (int) $data['customer_id']) {
            throw new \InvalidArgumentException($csn->number.' is not a CSN of this customer.');
        }

        if ($return && ! $csn) {
            throw new \InvalidArgumentException('Choose the CSN of the goods returned.');
        }

        if ($return && ($csn->status === \App\Enums\CsnStatus::Cancelled || $csn->isMovedIn())) {
            throw new \InvalidArgumentException('No Goods Return Slip can be made for '.$csn->number.'.');
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($data, $return, $refund, $actor, $branch, $csn): array {
            $slip = $return ? app(CreateGoodsReturnSlip::class)->execute($csn, [
                'items' => $data['items'] ?? [],
                'return_date' => $data['return_date'] ?? null,
                'reason' => GoodsReturnSlip::reasonOf($data),
                'collected_by' => $data['collected_by'] ?? null,
                'remarks' => $data['return_remarks'] ?? null,
            ], $actor) : null;

            $note = $refund ? app(CreateRefundNote::class)->manual($data, $actor, $branch) : null;

            // the note of the CSN's order, so its window and PDF show the goods returned
            if ($note && $csn?->quotation_id && ! $note->quotation_id) {
                $note->update(['quotation_id' => $csn->quotation_id]);
            }

            return [$slip, $note];
        });
    }

    /** The quantity box of each item of the CSN that can still be returned, as on the CSN's Goods Return Slip window. */
    private static function quantityFields(mixed $csnId): array
    {
        $csn = filled($csnId) ? ConsignmentNote::query()->find($csnId) : null;

        if (! $csn) {
            return [];
        }

        $fields = collect(CreateGoodsReturnSlip::remaining($csn))
            ->filter(fn (array $line) => $line['left'] > 0)
            ->map(fn (array $line, int $id) => Forms\Components\TextInput::make('items.'.$id)
                ->label($line['item_name'].' (of '.CreateGoodsReturnSlip::qty($line['left']).')')
                ->numeric()
                ->minValue(0)
                ->maxValue($line['left'])
                ->suffix($line['uom'] ?: null))
            ->values()
            ->all();

        return $fields ?: [Forms\Components\Placeholder::make('nothing_left')->hiddenLabel()->content('Nothing left to return on this CSN.')];
    }

    /** CSNs by their number or their order's number, of the customer when one is chosen. @return array<int, string> */
    private static function csnOptions(string $search, mixed $customerId): array
    {
        return ConsignmentNote::query()->with('quotation.portalEnquiry')
            ->when(filled($customerId), fn ($q) => $q->where('customer_id', $customerId))
            ->where(fn ($q) => $q->where('number', 'like', "%{$search}%")
                ->orWhereHas('quotation', fn ($w) => $w->where('number', 'like', "%{$search}%"))
                ->orWhereHas('quotation.portalEnquiry', fn ($w) => $w->where('order_number', 'like', "%{$search}%")))
            ->latest('id')->limit(30)->get()
            ->mapWithKeys(fn (ConsignmentNote $csn) => [$csn->id => static::csnLabel($csn)])->all();
    }

    private static function csnLabel(ConsignmentNote $csn): string
    {
        return implode(' · ', array_filter([$csn->number, $csn->quotation?->orderNumber(), $csn->consignee_name]));
    }
}
