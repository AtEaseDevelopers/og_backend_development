<?php

namespace App\Filament\Resources\DebitNoteResource\Pages;

use App\Domains\Billing\Actions\AdjustIssuedBill;
use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\DebitNoteResource;
use App\Support\Permissions;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Throwable;

class ListDebitNotes extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = DebitNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // a Debit Note against a Cash Bill / COD Invoice older than 3 days (client, 28 Dec 2026: the fees were
            // found to be undercharged many days after the delivery)
            Actions\Action::make('newDebitNote')
                ->label('New debit note')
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
                        ->required(),
                    Forms\Components\TextInput::make('amount')->label('Amount (tax included)')->numeric()->minValue(0.01)->prefix('RM')->required(),
                    Forms\Components\Textarea::make('reason')->rows(2)->maxLength(255)->required(),
                ])
                ->modalSubmitActionLabel('Issue debit note')
                ->action(function (array $data): void {
                    try {
                        $bill = AdjustIssuedBill::bills()->findOrFail($data['invoice_id']);
                        $note = app(AdjustIssuedBill::class)->debit($bill, (float) $data['amount'], (string) $data['reason'], auth()->user());
                        Notification::make()->title('Debit Note '.$note->number.' issued against '.$bill->number)->body('RM '.number_format((float) $note->total_amount, 2).' to collect')->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('The Debit Note was not issued')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
        ];
    }
}
