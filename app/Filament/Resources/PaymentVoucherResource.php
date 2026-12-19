<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Models\EmployeeLoan;
use App\Domains\Billing\Models\PaymentVoucher;
use App\Filament\Resources\PaymentVoucherResource\Pages;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Payment Vouchers (client's Payment & Receipts module, via user 10 Dec 2026): made by itself when a COD collection
 * is verified on COD Reconciliation for less than it should bring (should be RM 1,000, the driver handed over RM 900:
 * a voucher of RM 100). This list is to find them, open the PDF and put one on Employee Loans.
 */
class PaymentVoucherResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission. */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = PaymentVoucher::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-document-minus';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Payment Vouchers';

    protected static ?int $navigationSort = 26;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['driver', 'payment.quotation.portalEnquiry', 'payment.consignmentNote', 'employeeLoan', 'codHandIn']))
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Voucher no.')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('created_at')->label('Date')->state(fn (PaymentVoucher $record) => $record->dateShown()?->format('d/m/Y'))->sortable(),
                // the driver, else the name keyed in on a voucher made by hand (19 Dec 2026)
                Tables\Columns\TextColumn::make('driver.name')->label('Driver')->state(fn (PaymentVoucher $record) => $record->payeeName())->searchable(['pay_to'])->placeholder('—'),
                // a lorry's COD hand-in: the lorry and its CSNs (19 Dec 2026)
                Tables\Columns\TextColumn::make('order')
                    ->label('Order / CSN')
                    ->state(fn (PaymentVoucher $record) => $record->codHandIn ? 'Lorry '.$record->codHandIn->lorry_no : $record->payment?->quotation?->orderNumber())
                    ->description(fn (PaymentVoucher $record) => $record->codHandIn ? $record->codHandIn->csn_count.' CSN'.($record->codHandIn->csn_count > 1 ? 's' : '') : $record->payment?->consignmentNote?->number)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('expected_amount')->label('Should receive')->money('MYR')->placeholder('—'),
                Tables\Columns\TextColumn::make('received_amount')->label('Received')->money('MYR')->placeholder('—'),
                Tables\Columns\TextColumn::make('amount')->label('Voucher amount')->money('MYR')->weight('bold'),
                Tables\Columns\TextColumn::make('reason')->label('Reason')->wrap()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('loan')
                    ->label('Subcon loan')
                    ->badge()
                    ->state(fn (PaymentVoucher $record) => $record->employeeLoan ? 'Recorded' : 'Not recorded')
                    ->color(fn (string $state) => $state === 'Recorded' ? 'success' : 'gray'),
            ])
            ->defaultSort('id', 'desc')
            ->actions([
                Tables\Actions\Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->url(fn (PaymentVoucher $record): string => route('filament.admin.payment-vouchers.pdf', ['tenant' => Filament::getTenant(), 'paymentVoucher' => $record->id]))
                    ->openUrlInNewTab(),
                // the shortage as the driver's loan (client: "driver shortages can be recorded as an employee loan")
                Tables\Actions\Action::make('recordLoan')
                    ->label('Record as Subcon loan')
                    ->icon('heroicon-o-user-minus')
                    ->visible(fn (PaymentVoucher $record) => ! $record->employeeLoan && \App\Support\Permissions::can(static::class, 'create'))
                    ->form(fn (PaymentVoucher $record) => [
                        Forms\Components\TextInput::make('employee_name')->label('Driver')->default($record->payeeName())->required()->maxLength(150)->readOnly(filled($record->driver?->name)),
                        Forms\Components\DatePicker::make('loan_date')->label('Date')->default(now())->required(),
                        Forms\Components\TextInput::make('amount')->label('Loan amount')->numeric()->minValue(0.01)->prefix('RM')->default(number_format((float) $record->amount, 2, '.', ''))->required(),
                        Forms\Components\Textarea::make('remarks')->rows(2),
                    ])
                    ->action(function (PaymentVoucher $record, array $data): void {
                        EmployeeLoan::query()->create([
                            'company_id' => $record->company_id,
                            'source_branch_id' => $record->source_branch_id,
                            'loan_date' => $data['loan_date'],
                            'driver_id' => $record->driver_id,
                            'employee_name' => $data['employee_name'],
                            'amount' => round((float) $data['amount'], 2),
                            'reason' => ($record->cod_hand_in_id || $record->payment_id ? 'COD shortage' : (string) $record->reason).' · Payment Voucher '.$record->number,
                            'remarks' => $data['remarks'] ?? null,
                            'payment_voucher_id' => $record->id,
                            'created_by' => auth()->id(),
                        ]);
                        Notification::make()->title('Recorded on Subcon Loans')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListPaymentVouchers::route('/')];
    }
}
