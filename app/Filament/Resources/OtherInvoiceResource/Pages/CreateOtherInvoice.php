<?php

namespace App\Filament\Resources\OtherInvoiceResource\Pages;

use App\Filament\Resources\OtherInvoiceResource;
use Filament\Resources\Pages\CreateRecord;

class CreateOtherInvoice extends CreateRecord
{
    use \App\Filament\Concerns\FormActionsInHeader;

    protected static string $resource = OtherInvoiceResource::class;

    protected static bool $canCreateAnother = false;

    // the lines are saved after the invoice: the totals are taken from them then
    /** The payment keyed with the invoice (user, 12 Dec 2026). */
    private array $payment = [];

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->payment = (array) ($data['payment'] ?? []);
        unset($data['payment']);

        return $data;
    }

    protected function afterCreate(): void
    {
        $invoice = $this->getRecord();
        $invoice->recalculate();
        $amount = round(min((float) ($this->payment['amount'] ?? 0), (float) $invoice->fresh()->total_amount), 2);

        if ($amount > 0) {
            $invoice->recordPayment(['amount' => $amount] + $this->payment);
        }
    }

    protected function getRedirectUrl(): string
    {
        return OtherInvoiceResource::getUrl('index');
    }
}
