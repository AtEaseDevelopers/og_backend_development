<?php

namespace App\Filament\Resources\PaymentSubmissionResource\Pages;

use App\Domains\Billing\Actions\SubmitPaymentEvidence;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\PaymentMethod;
use App\Enums\QuotationStatus;
use App\Filament\Resources\PaymentSubmissionResource;
use App\Support\CurrentCompany;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Throwable;
use App\Filament\Concerns\HasExcelColumnFilters;

class ListPaymentSubmissions extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = PaymentSubmissionResource::class;

    public function getHeading(): string
    {
        return 'Payment Records';
    }

    public function getSubheading(): ?string
    {
        // no text under the page title (user, 28 Oct 2026)
        return null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('recordCounterPayment')
                ->label('Record counter payment')
                ->icon('heroicon-o-banknotes')
                // several orders and invoices in one payment (user, 10 Dec 2026), as Cash Bill Payment (Counter Use):
                // pick them, key in the amount received; less than their total = how much each one is paid
                ->form([
                    Forms\Components\Select::make('documents')
                        ->label('Order / invoice')
                        ->options(fn () => static::counterDocuments()['options'])
                        ->multiple()
                        ->searchable()
                        ->required()
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set): void {
                            $dues = static::counterDues((array) $state);
                            $set('amount', $dues === [] ? null : number_format(array_sum($dues), 2, '.', ''));
                            $set('allocations', array_map(fn (float $due) => number_format($due, 2, '.', ''), $dues));
                        }),
                    Forms\Components\TextInput::make('amount')
                        ->label('Amount received')
                        ->numeric()
                        ->minValue(0.01)
                        ->prefix('RM')
                        ->required()
                        ->live(onBlur: true)
                        ->helperText(fn (Forms\Get $get) => ($dues = static::counterDues((array) $get('documents'))) !== []
                            ? 'Total of what is picked: RM '.number_format(array_sum($dues), 2).'. Less than it: enter below how much each one is paid.'
                            : null)
                        // a short payment is spread in the order picked; the staff changes it below
                        ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set): void {
                            $left = round((float) $state, 2);
                            $parts = [];

                            foreach (static::counterDues((array) $get('documents')) as $key => $due) {
                                $parts[$key] = number_format($part = round(min($left, $due), 2), 2, '.', '');
                                $left = round($left - $part, 2);
                            }

                            $set('allocations', $parts);
                        }),
                    Forms\Components\Section::make('Paying')
                        ->description('The amount received is less than the total: how much of it pays each one. Together they are the amount received.')
                        ->compact()
                        ->visible(fn (Forms\Get $get) => filled($get('amount')) && (float) $get('amount') < array_sum(static::counterDues((array) $get('documents'))) - 0.004)
                        ->schema(fn (Forms\Get $get) => collect(static::counterDues((array) $get('documents')))
                            ->map(fn (float $due, string $key) => Forms\Components\TextInput::make('allocations.'.$key)
                                ->label((static::counterDocuments()['names'][$key] ?? $key).' · outstanding RM '.number_format($due, 2))
                                ->numeric()
                                ->minValue(0)
                                ->maxValue($due)
                                ->prefix('RM'))
                            ->values()->all()),
                    Forms\Components\Select::make('method')->options(PaymentMethod::recordable())->default(PaymentMethod::Cash->value)->required(),
                    Forms\Components\DatePicker::make('payment_date')->default(now()),
                    Forms\Components\TextInput::make('reference'),
                    Forms\Components\TextInput::make('bank_account')->label('Bank / account'),
                    Forms\Components\Textarea::make('remarks'),
                ])
                ->action(function (array $data, Actions\Action $action) {
                    $dues = static::counterDues((array) ($data['documents'] ?? []));
                    $total = round(array_sum($dues), 2);
                    $received = round((float) ($data['amount'] ?? 0), 2);
                    $short = $received < $total - 0.004;
                    $parts = $short
                        ? array_map(fn ($v) => round((float) $v, 2), array_intersect_key((array) ($data['allocations'] ?? []), $dues))
                        : $dues;

                    if ($dues === []) {
                        Notification::make()->title('Nothing left to pay on what was picked')->danger()->send();
                        $action->halt();
                    }

                    if ($short && (abs(array_sum($parts) - $received) > 0.004 || collect($parts)->contains(fn (float $part, string $key) => $part < 0 || $part > $dues[$key] + 0.004))) {
                        Notification::make()
                            ->title('Split the RM '.number_format($received, 2).' received')
                            ->body('Under Paying: together the amount received (now RM '.number_format(array_sum($parts), 2).'), each at most its outstanding.')
                            ->danger()
                            ->send();
                        $action->halt();
                    }

                    $group = (string) \Illuminate\Support\Str::uuid();
                    $lines = [];

                    foreach ($parts as $key => $part) {
                        if ($part <= 0) {
                            continue;
                        }

                        [$kind, $id] = explode('_', $key, 2);
                        $name = static::counterDocuments()['names'][$key] ?? $key;

                        try {
                            if ($kind === 'order') {
                                app(SubmitPaymentEvidence::class)->execute(Quotation::query()->findOrFail($id), ['amount' => $part, 'payment_group' => $group] + $data, auth()->user(), 'counter');
                                $lines[] = $name.': RM '.number_format($part, 2).' · pending approval';
                            } else {
                                $invoice = \App\Domains\Billing\Models\Invoice::query()->findOrFail($id);
                                // as Payments & Receipts: against the invoice, its CSN and its order
                                $payment = app(\App\Domains\Billing\Actions\RecordPayment::class)->execute([
                                    'source_branch_id' => $invoice->source_branch_id ?: CurrentCompany::branchId(),
                                    'company_id' => $invoice->company_id,
                                    'customer_id' => $invoice->customer_id,
                                    'invoice_id' => $invoice->id,
                                    'consignment_note_id' => $invoice->consignment_note_id,
                                    'quotation_id' => $invoice->quotation_id,
                                    'amount' => $part,
                                    'expected_amount' => $dues[$key],
                                    'method' => $data['method'],
                                    'reference' => $data['reference'] ?? null,
                                    'remarks' => $data['remarks'] ?? null,
                                    // its line of Payment Records, with the orders of the same payment
                                    'payment_group' => $group,
                                    'payment_date' => $data['payment_date'] ?? null,
                                    'bank_account' => $data['bank_account'] ?? null,
                                ], auth()->user());
                                $lines[] = $name.': RM '.number_format($part, 2).' · receipt '.($payment->receipt?->number ?? '—');
                            }
                        } catch (Throwable $e) {
                            $lines[] = $name.': '.$e->getMessage();
                        }
                    }

                    if (! $short && $received > $total + 0.004) {
                        $lines[] = 'Change to give back: RM '.number_format($received - $total, 2);
                    }

                    Notification::make()->title('Counter payment recorded')->body(implode("\n", $lines))->success()->persistent()->send();
                }),
        ];
    }

    /**
     * What a counter payment can pay: the company's orders with an amount outstanding and its unpaid invoices.
     *
     * @return array{options: array<string, array<string, string>>, names: array<string, string>, dues: array<string, float>}
     */
    protected static function counterDocuments(): array
    {
        return once(function (): array {
            $orders = Quotation::query()
                ->with(['customer:id,company_name', 'portalEnquiry:id,order_number'])
                ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                ->whereIn('status', [QuotationStatus::Accepted->value, QuotationStatus::PendingApproval->value, QuotationStatus::Confirmed->value])
                ->orderByDesc('id')
                ->limit(200)
                ->get()
                ->filter(fn (Quotation $q) => $q->outstandingAmount() > 0.004);
            $invoices = \App\Domains\Billing\Models\Invoice::query()
                ->with(['customer:id,company_name'])
                ->withSum(['payments as paid_sum' => fn ($q) => $q->where('status', 'completed')], 'amount')
                ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
                ->whereNotIn('status', [\App\Enums\InvoiceStatus::Paid->value, \App\Enums\InvoiceStatus::Cancelled->value])
                ->orderByDesc('id')
                ->limit(300)
                ->get()
                ->filter(fn ($invoice) => \App\Filament\Resources\PaymentResource::outstanding($invoice) > 0.004);

            $options = ['Orders' => [], 'Invoices' => []];
            $names = [];
            $dues = [];

            foreach ($orders as $q) {
                $key = 'order_'.$q->id;
                $names[$key] = $q->orderNumber();
                $dues[$key] = round($q->outstandingAmount(), 2);
                $options['Orders'][$key] = $q->orderNumber().' — '.$q->customer?->company_name.' (outstanding RM '.number_format($dues[$key], 2).')';
            }

            foreach ($invoices as $invoice) {
                $key = 'invoice_'.$invoice->id;
                $names[$key] = (string) $invoice->number;
                $dues[$key] = \App\Filament\Resources\PaymentResource::outstanding($invoice);
                $options['Invoices'][$key] = $invoice->number.' — '.$invoice->customer?->company_name.' (outstanding RM '.number_format($dues[$key], 2).')';
            }

            return ['options' => array_filter($options), 'names' => $names, 'dues' => $dues];
        });
    }

    /**
     * What is outstanding on each one picked, in the order picked.
     *
     * @return array<string, float>
     */
    protected static function counterDues(array $keys): array
    {
        $dues = static::counterDocuments()['dues'];

        return collect($keys)->filter(fn ($key) => is_string($key) && isset($dues[$key]))->mapWithKeys(fn (string $key) => [$key => $dues[$key]])->all();
    }
}
