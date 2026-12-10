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
                        ->afterStateUpdated(fn (Forms\Set $set) => $set('invoice_id', null)),
                    Forms\Components\Select::make('invoice_id')
                        ->label('Knock-off invoice / cash bill')
                        ->helperText('Optional: the invoice or cash bill the refund is for. Its order follows.')
                        ->options(fn (Forms\Get $get): array => filled($get('customer_id'))
                            ? Invoice::query()->where('customer_id', $get('customer_id'))->where('status', '!=', 'cancelled')->latest('id')->limit(200)->get()
                                ->mapWithKeys(fn (Invoice $i) => [$i->id => $i->number.' · RM '.number_format((float) $i->total_amount, 2).($i->invoice_date ? ' · '.$i->invoice_date->format('d/m/Y') : '')])->all()
                            : [])
                        ->searchable(),
                    Forms\Components\TextInput::make('amount')->label('Refund amount (RM)')->numeric()->minValue(0.01)->required(),
                    Forms\Components\TextInput::make('bank_account')->label('Refund bank account')->helperText('Optional now: asked again on Complete refund.')->maxLength(255),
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
