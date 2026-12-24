<?php

namespace App\Filament\Widgets;

use App\Domains\Billing\Models\GoodsReturnSlip;
use App\Domains\Billing\Models\RefundNote;
use App\Filament\Pages\OrderDetail;
use Filament\Facades\Filament;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Goods Return Slips on Billing > Refund Notes (client's list "Goods Return, Cancellation and Refund" no. 12, via
 * user 19 Dec 2026: the slips in the same listing as the Refund Notes): every slip with the Refund Note of its order -
 * the note's number and the amount when there is one (a Cash / COD return); a credit term return shows its items only.
 */
class GoodsReturnSlipsTable extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Goods return slips';

    /** A slip made with the page's New refund note window shows at once. */
    #[\Livewire\Attributes\On('goods-return-slips-changed')]
    public function slipsChanged(): void {}

    /** The Refund Notes of the slip's order. @return \Illuminate\Support\Collection<int, RefundNote> */
    public static function refundNotesOf(GoodsReturnSlip $slip): \Illuminate\Support\Collection
    {
        $orderId = $slip->consignmentNote?->quotation_id;

        return $orderId ? RefundNote::query()->where('quotation_id', $orderId)->orderBy('id')->get() : collect();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(GoodsReturnSlip::query())
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['consignmentNote.quotation.portalEnquiry', 'customer']))
            ->columns([
                // the slip over its date, the CSN over its order: values under each other, so the list stays narrow
                Tables\Columns\TextColumn::make('number')->label('Return slip no.')->searchable()->sortable()
                    ->description(fn (GoodsReturnSlip $record) => $record->return_date?->format('d/m/Y')),
                Tables\Columns\TextColumn::make('consignmentNote.number')->label('CSN / Order')->searchable()->placeholder('—')
                    ->description(fn (GoodsReturnSlip $record) => $record->consignmentNote?->quotation?->orderNumber())
                    ->url(fn (GoodsReturnSlip $record) => $record->consignmentNote?->quotation_id ? OrderDetail::urlFor('order', (int) $record->consignmentNote->quotation_id) : null),
                Tables\Columns\TextColumn::make('customer.company_name')->label('Customer')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('items_summary')->label('Items returned')->wrap()
                    ->state(fn (GoodsReturnSlip $record) => $record->itemsSummary())
                    ->description(fn (GoodsReturnSlip $record) => $record->reasonLabel()),
                Tables\Columns\TextColumn::make('refund_note')->label('Refund note')->placeholder('—')
                    ->state(fn (GoodsReturnSlip $record) => static::refundNotesOf($record)->pluck('number')->implode(', ') ?: null),
                Tables\Columns\TextColumn::make('refund_amount')->label('Amount')->placeholder('—')->alignEnd()
                    ->state(fn (GoodsReturnSlip $record) => ($notes = static::refundNotesOf($record))->isEmpty() ? null : 'RM '.number_format((float) $notes->sum('amount'), 2)),
            ])
            ->defaultSort('id', 'desc')
            ->actions([
                Tables\Actions\Action::make('pdf')
                    ->label('Slip PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->url(fn (GoodsReturnSlip $record): string => route('filament.admin.goods-return-slips.pdf', ['tenant' => Filament::getTenant(), 'slip' => $record->id]))
                    ->openUrlInNewTab(),
                // the combined document of a Cash / COD return: the Refund Note, the amount then the items
                Tables\Actions\Action::make('refundPdf')
                    ->label('Refund note PDF')
                    ->icon('heroicon-o-printer')
                    ->visible(fn (GoodsReturnSlip $record) => static::refundNotesOf($record)->isNotEmpty())
                    ->url(fn (GoodsReturnSlip $record): string => route('filament.admin.refund-notes.pdf', ['tenant' => Filament::getTenant(), 'refundNote' => static::refundNotesOf($record)->first()->id]))
                    ->openUrlInNewTab(),
            ]);
    }
}
