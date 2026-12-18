<?php

namespace App\Filament\Resources\RefundNoteResource\Pages;

use App\Domains\Billing\Actions\CreateRefundNote;
use App\Domains\Billing\Models\Invoice;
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

    /** "New refund note" (user, 10 Dec 2026): a refund note is created here only, by hand. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('newRefundNote')
                ->label('New refund note')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => Permissions::can(RefundNoteResource::class, 'create'))
                ->modalHeading('New refund note')
                ->modalSubmitActionLabel('Create refund note')
                ->modalWidth('xl')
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
                        ->afterStateUpdated(fn (Forms\Set $set) => $set('source', null)),
                    // the payment record or the credit note the refund is for (user, 10 Dec 2026; was the invoice /
                    // cash bill): its invoice and order follow
                    Forms\Components\Select::make('source')
                        ->label('Payment record / credit note')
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
                        ->searchable(),
                    Forms\Components\TextInput::make('amount')->label('Refund amount (RM)')->numeric()->minValue(0.01)->required(),
                    Forms\Components\TextInput::make('bank_account')->label('Refund bank account')->maxLength(255),
                    Forms\Components\Textarea::make('remarks')->label('Reason / remarks')->rows(2)->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        $branch = CurrentCompany::branch() ?? throw new \InvalidArgumentException('Select a company first.');
                        $note = app(CreateRefundNote::class)->manual($data, auth()->user(), $branch);
                        Notification::make()->title('Refund Note '.$note->number.' created')->body('Draft · RM '.number_format((float) $note->amount, 2).'. Press Complete refund once the money is paid back.')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
