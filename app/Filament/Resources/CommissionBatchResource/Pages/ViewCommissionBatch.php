<?php

namespace App\Filament\Resources\CommissionBatchResource\Pages;

use App\Domains\Commission\Actions\ConfirmCommissionBatch;
use App\Domains\Commission\Actions\GenerateCommissionPurchaseOrders;
use App\Filament\Resources\CommissionBatchResource;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Throwable;

class ViewCommissionBatch extends ViewRecord
{
    protected static string $resource = CommissionBatchResource::class;

    /**
     * A lorry's commission keyed in on the batch page (user, 9 Dec 2026): the new total is shared over the lorry's
     * CSN lines in proportion to what each has now (the last line takes the cents), then saved as on the lorry's
     * page - the lorry's Purchase Order (PO) is generated.
     */
    public function saveLorryCommission(int $lorryId, mixed $amount): void
    {
        try {
            if (! is_numeric($amount) || (float) $amount < 0) {
                throw new \InvalidArgumentException('Enter a commission of RM 0 or more.');
            }

            $lines = \App\Domains\Commission\Models\CommissionLineItem::query()
                ->where('lorry_id', $lorryId)
                ->where('is_hidden', false)
                ->whereIn('commission_slip_id', $this->record->slips()->select('id'))
                ->orderBy('id')
                ->get();

            if ($lines->isEmpty()) {
                throw new \InvalidArgumentException('No commission line for this lorry.');
            }

            $total = round((float) $amount, 2);
            $weights = $lines->mapWithKeys(fn ($line) => [$line->id => (float) $line->amount]);
            $weights = $weights->sum() > 0 ? $weights : $lines->mapWithKeys(fn ($line) => [$line->id => (float) $line->system_amount]);
            $weights = $weights->sum() > 0 ? $weights : $lines->mapWithKeys(fn ($line) => [$line->id => 1.0]);
            $sum = (float) $weights->sum();
            $amounts = [];
            $left = $total;

            foreach ($lines as $n => $line) {
                $part = $n === $lines->count() - 1 ? $left : round($total * $weights[$line->id] / $sum, 2);
                $amounts[(string) $line->id] = number_format(max(0, $part), 2, '.', '');
                $left = round($left - $part, 2);
            }

            app(\App\Domains\Commission\Actions\SaveCommissionLines::class)->execute($this->record, $amounts);
            Notification::make()->title('Commission saved: RM '.number_format($total, 2).'. PO generated.')->success()->send();
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /**
     * The PO of every lorry ticked on the batch page (user, 10 Dec 2026): each lorry's commission is saved as it
     * stands and its Purchase Order (PO) generated, as Save on the lorry's own page does.
     *
     * @param  list<int|string>  $lorryIds
     */
    public function generateLorryPos(array $lorryIds): void
    {
        try {
            $lines = \App\Domains\Commission\Models\CommissionLineItem::query()
                ->whereIn('lorry_id', array_map('intval', $lorryIds))
                ->where('is_hidden', false)
                ->whereIn('commission_slip_id', $this->record->slips()->select('id'))
                ->get();

            if ($lines->isEmpty()) {
                throw new \InvalidArgumentException('Tick at least one lorry.');
            }

            $slips = app(\App\Domains\Commission\Actions\SaveCommissionLines::class)
                ->execute($this->record, $lines->mapWithKeys(fn ($line) => [(string) $line->id => number_format((float) $line->amount, 2, '.', '')])->all());
            $lorries = $lines->pluck('lorry_id')->unique()->count();
            Notification::make()->title('PO generated for '.$lorries.' lorr'.($lorries === 1 ? 'y' : 'ies').' ('.$slips->count().' PO)')->success()->send();
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('confirm')
                ->visible(fn () => $this->record->status === 'draft')
                ->requiresConfirmation()
                ->action(function () {
                    try {
                        app(ConfirmCommissionBatch::class)->execute($this->record, auth()->user());
                        Notification::make()->title('Confirmed')->success()->send();
                        $this->refreshFormData(['status', 'confirmed_at', 'confirmed_by']);
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('generate_po')
                ->label('Generate PO/PI')
                ->visible(fn () => in_array($this->record->status, ['confirmed', 'po_generated'], true))
                ->action(function () {
                    try {
                        $pos = app(GenerateCommissionPurchaseOrders::class)->execute($this->record);
                        Notification::make()->title($pos->count().' PO/PI created')->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
