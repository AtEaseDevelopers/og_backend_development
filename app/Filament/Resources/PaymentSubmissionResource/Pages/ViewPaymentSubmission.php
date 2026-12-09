<?php

namespace App\Filament\Resources\PaymentSubmissionResource\Pages;

use App\Filament\Resources\PaymentSubmissionResource;
use Filament\Resources\Pages\ViewRecord;

class ViewPaymentSubmission extends ViewRecord
{
    protected static string $resource = PaymentSubmissionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('receipt')
                ->label('Print official receipt')
                ->icon('heroicon-o-printer')
                ->visible(fn () => PaymentSubmissionResource::receiptUrl($this->getRecord()) !== null)
                ->url(fn () => PaymentSubmissionResource::receiptUrl($this->getRecord()), shouldOpenInNewTab: true),
        ];
    }
}
