<?php

namespace App\Filament\Resources\PaymentVoucherResource\Pages;

use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\PaymentVoucherResource;
use Filament\Resources\Pages\ListRecords;

class ListPaymentVouchers extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = PaymentVoucherResource::class;

    /**
     * A Payment Voucher made by hand (client, via user 19 Dec 2026): paid to a driver of the list or to a name keyed
     * in; its PDF opens from the row.
     */
    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('newVoucher')
                ->label('New payment voucher')
                ->icon('heroicon-o-plus')
                ->visible(fn () => \App\Support\Permissions::can(PaymentVoucherResource::class, 'create'))
                ->modalHeading('New payment voucher')
                ->modalSubmitActionLabel('Create')
                ->modalWidth('lg')
                ->form([
                    \Filament\Forms\Components\DatePicker::make('voucher_date')->label('Date')->default(now())->maxDate(now())->required(),
                    \Filament\Forms\Components\Select::make('driver_id')
                        ->label('Driver')
                        ->options(fn () => \App\Domains\MasterData\Models\Driver::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->live(),
                    \Filament\Forms\Components\TextInput::make('pay_to')
                        ->label('Pay to')
                        ->maxLength(150)
                        ->visible(fn (\Filament\Forms\Get $get) => blank($get('driver_id')))
                        ->required(fn (\Filament\Forms\Get $get) => blank($get('driver_id'))),
                    \Filament\Forms\Components\TextInput::make('amount')->label('Amount')->prefix('RM')->numeric()->minValue(0.01)->required(),
                    \Filament\Forms\Components\TextInput::make('reason')->label('Reason')->maxLength(190)->required(),
                    \Filament\Forms\Components\Textarea::make('remarks')->label('Remarks')->rows(2),
                ])
                ->action(function (array $data): void {
                    $company = \App\Support\CurrentCompany::get() ?? \Filament\Facades\Filament::getTenant();
                    $branchId = $company?->branch_id ?? \App\Support\CurrentCompany::branchId();

                    $voucher = \App\Domains\Billing\Models\PaymentVoucher::query()->create([
                        'number' => app(\App\Services\DocumentNumberingService::class)->next($branchId, \App\Enums\DocumentType::PaymentVoucher),
                        'company_id' => $company?->getKey(),
                        'source_branch_id' => $branchId,
                        'driver_id' => filled($data['driver_id'] ?? null) ? (int) $data['driver_id'] : null,
                        'pay_to' => filled($data['driver_id'] ?? null) ? null : trim((string) ($data['pay_to'] ?? '')),
                        'voucher_date' => $data['voucher_date'],
                        'amount' => round((float) $data['amount'], 2),
                        'reason' => trim((string) $data['reason']),
                        'remarks' => filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null,
                        'status' => 'issued',
                        'created_by' => auth()->id(),
                    ]);

                    \Filament\Notifications\Notification::make()->title('Payment Voucher '.$voucher->number.' created')->success()->send();
                }),
        ];
    }
}
