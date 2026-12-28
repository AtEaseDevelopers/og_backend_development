<?php

namespace App\Filament\Resources\CreditNoteResource\Pages;

use App\Domains\Billing\Actions\AdjustIssuedBill;
use App\Domains\Billing\Actions\IssueCreditNote;
use App\Domains\Billing\Models\Invoice;
use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\CreditNoteResource;
use App\Support\Permissions;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Throwable;

class ListCreditNotes extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = CreditNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // a Credit Note against a Cash Bill / COD Invoice older than 3 days, with no goods returned (client, 28
            // Dec 2026: the price argued down many days after the delivery)
            Actions\Action::make('newCreditNote')
                ->label('New credit note')
                ->icon('heroicon-o-plus')
                ->visible(fn () => Permissions::allows('billing.credit_note', auth()->user()))
                ->modalWidth('lg')
                ->form([
                    Forms\Components\Select::make('invoice_id')
                        ->label('Cash Bill / COD Invoice')
                        ->searchable()
                        ->options(fn () => AdjustIssuedBill::options())
                        ->getSearchResultsUsing(fn (string $search) => AdjustIssuedBill::options($search))
                        ->getOptionLabelUsing(fn ($value) => ($bill = AdjustIssuedBill::bills()->with('customer:id,company_name')->find($value)) ? AdjustIssuedBill::label($bill) : null)
                        ->live()
                        ->required(),
                    Forms\Components\TextInput::make('amount')
                        ->label('Amount (tax included)')
                        ->numeric()->minValue(0.01)->prefix('RM')
                        ->maxValue(fn (Forms\Get $get) => ($bill = Invoice::query()->find($get('invoice_id'))) ? IssueCreditNote::creditable($bill) : null)
                        ->required(),
                    Forms\Components\Textarea::make('reason')->rows(2)->maxLength(255)->required(),
                ])
                ->modalSubmitActionLabel('Issue credit note')
                ->action(function (array $data): void {
                    try {
                        $bill = AdjustIssuedBill::bills()->findOrFail($data['invoice_id']);
                        $note = app(AdjustIssuedBill::class)->credit($bill, (float) $data['amount'], (string) $data['reason'], auth()->user());
                        Notification::make()->title('Credit Note '.$note->number.' issued against '.$bill->number)->body('RM '.number_format((float) $note->total_amount, 2))->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('The Credit Note was not issued')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
        ];
    }
}
