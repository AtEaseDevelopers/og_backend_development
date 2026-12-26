<?php

namespace App\Filament\Pages;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Commission\Models\CommissionSlip;
use App\Domains\Delivery\Models\BreakBulk;
use App\Domains\Delivery\Models\MissingCsnLog;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Integration\Models\EinvoiceSubmission;
use App\Domains\Integration\Models\SyncLog;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\VehicleMaintenanceRecord;
use App\Filament\Forms\Components\DateRangePicker;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Filament\Concerns\HasExcelColumnFilters;
use Livewire\Attributes\Url;

/**
 * One report of the Reports page (user, 21 Oct 2026: the Reports page shows a card per report; a card opens it here)
 * with its branch, date range, table and CSV export.
 */
class ReportDetail extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use HasExcelColumnFilters, InteractsWithTable {
        HasExcelColumnFilters::filterTableQuery insteadof InteractsWithTable;
        InteractsWithTable::filterTableQuery as filamentFilterTableQuery;
    }

    protected static ?string $slug = 'reports/view';

    // opened from a card on the Reports page
    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'filament.pages.report-detail';

    #[Url]
    public string $report = 'csn_do';

    public ?array $data = [];

    public function getTitle(): string
    {
        return ReportsHub::REPORTS[$this->report]['label'] ?? 'Report';
    }

    public function getSubheading(): ?string
    {
        // no text under the page title (user, 28 Oct 2026)
        return null;
    }

    public function mount(): void
    {
        abort_unless(isset(ReportsHub::REPORTS[$this->report]) && ! isset(ReportsHub::REPORTS[$this->report]['page']), 404);
        // the commission report: only for a user who may open the Commission pages (client, 18 Dec 2026)
        abort_unless(ReportsHub::mayOpen($this->report), 403);

        $this->form->fill([
            'source_branch_id' => \App\Support\CurrentBranch::id() ?? auth()->user()?->defaultBranch()?->id,
            'period' => [
                // the daily closing opens on today (client, 22 Dec 2026)
                'from' => (in_array($this->report, ['cash_bill_closing', 'cod_closing', 'total_cash_receipt'], true) ? now() : now()->startOfMonth())->toDateString(),
                'until' => now()->toDateString(),
            ],
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Hidden::make('source_branch_id')
                    ->default(fn () => \App\Support\CurrentBranch::id()),
                Forms\Components\Placeholder::make('branch_label')
                    ->label('Company')
                    ->content(fn () => \App\Support\CurrentBranch::get()?->getFilamentName() ?? '—'),
                DateRangePicker::make('period')
                    ->label('Date')
                    // vehicle dates are expiry / service dates: not filtered by the period
                    ->visible(fn () => $this->report !== 'vehicle')
                    ->live()
                    // only on the 4-column breakpoint; below it the grid has 1 column
                    ->columnSpan(['lg' => 2]),
                // the closing is per branch of Master Data > Branches (client, 22 Dec 2026); empty = every branch
                Forms\Components\Select::make('sa_location_id')
                    ->label('Branch')
                    ->options(fn () => \App\Domains\MasterData\Models\SaLocation::query()
                        ->where('company_id', \Filament\Facades\Filament::getTenant()?->getKey())
                        ->orderBy('code')
                        ->get()
                        ->mapWithKeys(fn ($l) => [$l->id => $l->code.' - '.$l->name])
                        ->all())
                    ->placeholder('All branches')
                    ->visible(fn () => $this->report === 'cash_bill_closing')
                    ->live(),
            ])
            ->columns(3)
            ->statePath('data');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->reportQuery())
            ->columns($this->reportColumns())
            ->paginated([25, 50, 100])
            ->headerActions([
                Tables\Actions\Action::make('export_csv')
                    ->label('Export CSV')
                    ->action(fn () => $this->exportCsv()),
                // the closing as a document in a new tab, to print (user, 22 Dec 2026)
                Tables\Actions\Action::make('print_pdf')
                    ->label('Print PDF')
                    ->icon('heroicon-o-printer')
                    ->visible(fn () => in_array($this->report, ['cash_bill_closing', 'cod_closing'], true))
                    ->url(fn (): string => $this->closingPdfUrl())
                    ->openUrlInNewTab(),
            ]);
    }

    protected function reportQuery(): Builder
    {
        $report = $this->report;
        $branchId = $this->data['source_branch_id'] ?? null;
        ['from' => $from, 'until' => $to] = DateRangePicker::normalize($this->data['period'] ?? null);

        return match ($report) {
            'cash_bill_closing' => $this->cashBillClosingQuery(),
            'cod_closing' => static::codClosingQuery($from, $to),
            // its own tables on the page (totalReceipt), not this table
            'total_cash_receipt' => Payment::query()->whereRaw('1 = 0'),
            'missing_csn' => MissingCsnLog::query()
                ->with(['consignmentNote', 'sourceBranch'])
                ->when($branchId, fn ($q) => $q->where('source_branch_id', $branchId))
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->latest('id'),
            'payments_cod' => Payment::query()
                ->with(['customer', 'sourceBranch'])
                ->when($branchId, fn ($q) => $q->where('source_branch_id', $branchId))
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->latest('id'),
            'commission' => CommissionSlip::query()
                ->with(['driver', 'lorry', 'sourceBranch', 'batch'])
                ->when($branchId, fn ($q) => $q->where('source_branch_id', $branchId))
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->latest('id'),
            'break_bulk_psi' => BreakBulk::query()
                ->with(['deliveryOrder', 'originalDriver', 'replacementDriver'])
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->latest('id'),
            'invoices' => Invoice::query()
                ->with(['customer', 'sourceBranch'])
                ->when($branchId, fn ($q) => $q->where('source_branch_id', $branchId))
                ->when($from, fn ($q) => $q->whereDate('invoice_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('invoice_date', '<=', $to))
                ->latest('id'),
            'autocount' => SyncLog::query()
                ->with('sourceBranch')
                ->where('integration', 'autocount')
                ->when($branchId, fn ($q) => $q->where('source_branch_id', $branchId))
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->latest('id'),
            'einvoice' => EinvoiceSubmission::query()
                ->with(['invoice.sourceBranch'])
                ->when($branchId, fn ($q) => $q->whereHas('invoice', fn ($i) => $i->where('source_branch_id', $branchId)))
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->latest('id'),
            'vehicle' => VehicleMaintenanceRecord::query()
                ->with('lorry.branch')
                ->when($branchId, fn ($q) => $q->whereHas('lorry', fn ($l) => $l->where('branch_id', $branchId)))
                ->latest('id'),
            default => DeliveryOrder::query()
                ->with(['consignmentNote', 'sourceBranch', 'lorry', 'driver'])
                ->when($branchId, fn ($q) => $q->where('source_branch_id', $branchId))
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->latest('id'),
        };
    }

    /** @return array<int, Tables\Columns\Column> */
    protected function reportColumns(): array
    {
        return match ($this->report) {
            // the columns the accounts team asked for, and no other (user, 25 Dec 2026)
            'cash_bill_closing' => [
                Tables\Columns\TextColumn::make('issue_date')->label('Issue Date')->wrapHeader()
                    // the day and time the money was received, not the bill's (client, 26 Dec 2026)
                    ->state(fn (Payment $record) => $record->created_at?->format('d/m/Y')),
                Tables\Columns\TextColumn::make('issue_time')->label('Issue Time')->wrapHeader()
                    ->state(fn (Payment $record) => $record->created_at?->format('H:i')),
                Tables\Columns\TextColumn::make('bill')->label('CB No.')
                    ->state(fn (Payment $record) => static::billOf($record)?->number),
                Tables\Columns\TextColumn::make('csns')->label('CSN No.')
                    ->state(fn (Payment $record) => array_column(static::csnPairs($record), 0))
                    ->listWithLineBreaks(),
                Tables\Columns\TextColumn::make('dos')->label('DO No.')
                    ->state(fn (Payment $record) => array_column(static::csnPairs($record), 1))
                    ->listWithLineBreaks(),
                Tables\Columns\TextColumn::make('method')->label('Payment Method')->wrapHeader()->wrap()
                    ->formatStateUsing(fn ($state) => \App\Enums\PaymentMethod::tryFrom((string) $state)?->getLabel() ?? $state),
                Tables\Columns\TextColumn::make('customer.company_name')->label('Billing Customer Name')->wrapHeader()->wrap(),
                Tables\Columns\TextColumn::make('sub_total')->label('Transport Charges')->wrapHeader()->alignEnd()
                    ->state(fn (Payment $record) => number_format((float) static::billOf($record)?->subtotal, 2)),
                Tables\Columns\TextColumn::make('sst')->label('SST')->alignEnd()
                    ->state(fn (Payment $record) => number_format((float) static::billOf($record)?->tax_amount, 2)),
                Tables\Columns\TextColumn::make('rounding')->label('Rounding')->alignEnd()
                    ->state(fn (Payment $record) => number_format((float) static::billOf($record)?->rounding_amount, 2)),
                Tables\Columns\TextColumn::make('amount')->label('Total')->alignEnd()
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 2)),
            ],
            'total_cash_receipt' => [Tables\Columns\TextColumn::make('id')],
            'cod_closing' => [
                Tables\Columns\TextColumn::make('created_at')->label('Received')->dateTime('d/m/Y H:i'),
                Tables\Columns\TextColumn::make('method')->label('Paid by')
                    ->formatStateUsing(fn ($state, \App\Domains\Billing\Models\CodHandIn $record) => $record->methodLabel()),
                Tables\Columns\TextColumn::make('lorry_no')->label('Lorry no.')
                    ->description(fn (\App\Domains\Billing\Models\CodHandIn $record) => $record->driver?->name),
                Tables\Columns\TextColumn::make('csn_count')->label('CSNs')->alignEnd(),
                Tables\Columns\TextColumn::make('expected_amount')->label('Amount (RM)')->alignEnd()
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 2)),
                Tables\Columns\TextColumn::make('received_amount')->label('Received (RM)')->alignEnd()
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 2))
                    ->description(fn (\App\Domains\Billing\Models\CodHandIn $record) => (float) $record->shortage_amount > 0
                        ? 'Short '.number_format((float) $record->shortage_amount, 2).' · '.($record->paymentVoucher?->number ?? 'no voucher')
                        : null),
            ],
            'missing_csn' => [
                Tables\Columns\TextColumn::make('consignmentNote.number')->label('CSN'),
                Tables\Columns\TextColumn::make('sourceBranch.code')->label('Company'),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('marked_missing_at')->dateTime(),
                Tables\Columns\TextColumn::make('investigation_status'),
            ],
            'payments_cod' => [
                Tables\Columns\TextColumn::make('id'),
                Tables\Columns\TextColumn::make('sourceBranch.code')->label('Company'),
                Tables\Columns\TextColumn::make('customer.company_name'),
                Tables\Columns\TextColumn::make('method')->badge(),
                Tables\Columns\TextColumn::make('amount')->money('MYR'),
                Tables\Columns\TextColumn::make('status'),
                Tables\Columns\TextColumn::make('created_at')->dateTime(),
            ],
            'commission' => [
                Tables\Columns\TextColumn::make('number'),
                Tables\Columns\TextColumn::make('batch.month')->label('Month'),
                Tables\Columns\TextColumn::make('sourceBranch.code')->label('Company'),
                Tables\Columns\TextColumn::make('lorry.registration_no')->label('Lorry')->placeholder('—'),
                Tables\Columns\TextColumn::make('drivers')->label('Drivers (earned)')->state(fn (CommissionSlip $record) => $record->driverBreakdownText() ?: '—')->wrap(),
                Tables\Columns\TextColumn::make('system_amount')->money('MYR'),
                Tables\Columns\TextColumn::make('final_amount')->money('MYR'),
                Tables\Columns\TextColumn::make('status')->badge(),
            ],
            'break_bulk_psi' => [
                Tables\Columns\TextColumn::make('number'),
                Tables\Columns\TextColumn::make('deliveryOrder.number')->label('DO'),
                Tables\Columns\TextColumn::make('originalDriver.name')->label('Original'),
                Tables\Columns\TextColumn::make('replacementDriver.name')->label('Replacement'),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('handover_status'),
            ],
            'invoices' => [
                Tables\Columns\TextColumn::make('number'),
                Tables\Columns\TextColumn::make('sourceBranch.code')->label('Company'),
                Tables\Columns\TextColumn::make('customer.company_name'),
                Tables\Columns\TextColumn::make('type')->badge(),
                Tables\Columns\TextColumn::make('billing_month'),
                Tables\Columns\TextColumn::make('total_amount')->money('MYR'),
                Tables\Columns\TextColumn::make('autocount_sync_status')->label('AutoCount'),
            ],
            'autocount' => [
                Tables\Columns\TextColumn::make('created_at')->dateTime(),
                Tables\Columns\TextColumn::make('sourceBranch.code')->label('Company'),
                Tables\Columns\TextColumn::make('document_type'),
                Tables\Columns\TextColumn::make('document_id'),
                Tables\Columns\TextColumn::make('external_ref'),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('retry_count'),
            ],
            'einvoice' => [
                Tables\Columns\TextColumn::make('invoice.number'),
                Tables\Columns\TextColumn::make('invoice.sourceBranch.code')->label('Company'),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('uuid')->limit(20),
                Tables\Columns\TextColumn::make('submitted_at')->dateTime(),
            ],
            'vehicle' => [
                Tables\Columns\TextColumn::make('lorry.registration_no'),
                Tables\Columns\TextColumn::make('lorry.branch.code')->label('Company'),
                Tables\Columns\TextColumn::make('type')->badge(),
                Tables\Columns\TextColumn::make('expiry_date')->date(),
                Tables\Columns\TextColumn::make('next_service_date')->date(),
                Tables\Columns\TextColumn::make('status'),
            ],
            default => [
                Tables\Columns\TextColumn::make('number')->label('DO'),
                Tables\Columns\TextColumn::make('consignmentNote.number')->label('CSN'),
                Tables\Columns\TextColumn::make('sourceBranch.code')->label('Company'),
                Tables\Columns\TextColumn::make('lorry.registration_no')->label('Lorry'),
                Tables\Columns\TextColumn::make('driver.name'),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('delivered_at')->dateTime(),
            ],
        };
    }

    /** The closing's three totals (client, 22 Dec 2026), and the extra money of a voided order when any was used. */
    public const CLOSING_GROUPS = ['cash' => 'Cash', 'bank' => 'Bank in', 'ewallet' => 'eWallet', 'other' => 'Extra money used'];

    /** Which total a payment method counts in: cheque and online transfer are banked in. */
    public static function closingGroup(string $method): string
    {
        return match ($method) {
            'cash', 'counter', 'cod' => 'cash',
            'ewallet' => 'ewallet',
            'bank_transfer', 'online', 'cheque' => 'bank',
            default => 'other',
        };
    }

    /**
     * Daily Cash Bill Closing (client, 22 Dec 2026): every payment received for a Cash Bill - the payment the bill
     * was issued for and any later payment against it - by the day it was received, for the company and one of its
     * branches (the branch of the bill's order).
     */
    protected function cashBillClosingQuery(): Builder
    {
        ['from' => $from, 'until' => $to] = DateRangePicker::normalize($this->data['period'] ?? null);

        return static::closingQuery($this->data['source_branch_id'] ?? null, $this->data['sa_location_id'] ?? null, $from, $to);
    }

    /** The closing's rows, for the page and its PDF. */
    public static function closingQuery(int|string|null $branchId, int|string|null $locationId, ?string $from, ?string $to): Builder
    {
        $bills = fn () => Invoice::query()
            ->where('type', 'cash_bill')
            ->when($locationId, fn ($q) => $q->whereHas('quotations', fn ($o) => $o->where('sa_location_id', $locationId)));

        return Payment::query()
            ->with([
                'customer',
                'cashBill.consignmentNote', 'cashBill.lines.consignmentNote', 'cashBill.quotations.consignmentNotes',
                'invoice.consignmentNote', 'invoice.lines.consignmentNote', 'invoice.quotations.consignmentNotes',
            ])
            ->where('status', 'completed')
            ->where(fn ($q) => $q
                ->whereIn('invoice_id', $bills()->select('id'))
                ->orWhereIn('id', $bills()->whereNotNull('payment_id')->select('payment_id')))
            ->when($branchId, fn ($q) => $q->where('source_branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Daily Total Cash Receipt Report (client, via user 22 Dec 2026): the page's own tables.
     *
     * @return array<string, mixed>|null
     */
    public function totalReceipt(): ?array
    {
        if ($this->report !== 'total_cash_receipt') {
            return null;
        }

        ['from' => $from, 'until' => $to] = DateRangePicker::normalize($this->data['period'] ?? null);

        return \App\Support\DailyCashReceipt::data($this->data['source_branch_id'] ?? null, $from, $to);
    }

    public function exportTotalReceiptCsv(): StreamedResponse
    {
        $rows = \App\Support\DailyCashReceipt::csvRows($this->totalReceipt() ?? abort(404));

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'report-total-cash-receipt-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function closingPdfUrl(): string
    {
        ['from' => $from, 'until' => $to] = DateRangePicker::normalize($this->data['period'] ?? null);

        if ($this->report === 'total_cash_receipt') {
            return route('filament.admin.reports.total-cash-receipt.pdf', array_filter([
                'tenant' => \Filament\Facades\Filament::getTenant(),
                'from' => $from,
                'until' => $to,
            ]));
        }

        if ($this->report === 'cod_closing') {
            return route('filament.admin.reports.cod-closing.pdf', array_filter([
                'tenant' => \Filament\Facades\Filament::getTenant(),
                'from' => $from,
                'until' => $to,
            ]));
        }

        return route('filament.admin.reports.cash-bill-closing.pdf', array_filter([
            'tenant' => \Filament\Facades\Filament::getTenant(),
            'from' => $from,
            'until' => $to,
            'branch' => $this->data['sa_location_id'] ?? null,
        ]));
    }

    /** The Cash Bill a payment belongs to. */
    public static function billOf(Payment $payment): ?Invoice
    {
        return $payment->cashBill ?? ($payment->invoice?->type === 'cash_bill' ? $payment->invoice : null);
    }

    /**
     * The bill's CSNs, one a line, each with its DO no.
     *
     * @return list<string>
     */
    public static function csnLines(Payment $payment): array
    {
        return array_map(fn (array $pair) => $pair[0].($pair[1] !== '-' ? ' / '.$pair[1] : ''), static::csnPairs($payment));
    }

    /**
     * The bill's CSNs, each as [CSN no., DO no.] ("-" when the CSN has no DO no.), so the two are columns of their own.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function csnPairs(Payment $payment): array
    {
        $bill = static::billOf($payment);

        return collect([$bill?->consignmentNote])
            ->merge($bill?->lines->map->consignmentNote ?? [])
            ->merge($bill?->quotations->flatMap->consignmentNotes ?? [])
            ->filter()
            ->unique('id')
            ->map(fn ($csn) => [(string) $csn->number, filled($csn->do_number) ? (string) $csn->do_number : '-'])
            ->values()
            ->all();
    }

    /**
     * The totals over the whole day / period (not only the page shown): count and amount per group.
     *
     * @return array{groups: list<array{label: string, count: int, amount: float}>, count: int, total: float}|null
     */
    public function closingSummary(): ?array
    {
        if ($this->report === 'cod_closing') {
            ['from' => $from, 'until' => $to] = DateRangePicker::normalize($this->data['period'] ?? null);

            return static::codClosingSummaryOf(static::codClosingQuery($from, $to));
        }

        return $this->report === 'cash_bill_closing' ? static::closingSummaryOf($this->cashBillClosingQuery()) : null;
    }

    /**
     * Daily COD Closing (client, 22 Dec 2026; the sample "Advance Taken Receipt Listing by Date"): the lorry hand-ins
     * of COD Reconciliation > Scan COD hand-in, by the day the money was received.
     */
    public static function codClosingQuery(?string $from, ?string $to): Builder
    {
        return \App\Domains\Billing\Models\CodHandIn::query()->withoutGlobalScopes()
            ->with(['driver', 'paymentVoucher'])
            ->when(\App\Support\CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Cash and Bank in received, and what the drivers were short (their Payment Vouchers); the total is the money
     * received.
     *
     * @return array{groups: list<array{label: string, count: int, amount: float}>, count: int, total: float, expected: float}
     */
    public static function codClosingSummaryOf(Builder $query): array
    {
        $rows = $query->reorder()->setEagerLoads([])->toBase()->get(['method', 'expected_amount', 'received_amount', 'shortage_amount']);
        $groups = [];
        foreach (\App\Domains\Billing\Models\CodHandIn::METHODS as $key => $label) {
            $of = $rows->filter(fn ($r) => ($r->method ?: 'cash') === $key);
            $groups[] = ['label' => $label, 'count' => $of->count(), 'amount' => round((float) $of->sum('received_amount'), 2)];
        }
        $short = $rows->filter(fn ($r) => (float) $r->shortage_amount > 0);
        $groups[] = ['label' => 'Short (Payment Voucher)', 'count' => $short->count(), 'amount' => round((float) $short->sum('shortage_amount'), 2)];

        return [
            'groups' => $groups,
            'count' => $rows->count(),
            'total' => round((float) $rows->sum('received_amount'), 2),
            'expected' => round((float) $rows->sum('expected_amount'), 2),
        ];
    }

    /** @return array{groups: list<array{label: string, count: int, amount: float}>, count: int, total: float} */
    public static function closingSummaryOf(Builder $query): array
    {
        $byMethod = $query->reorder()->setEagerLoads([])
            ->selectRaw('method, count(*) as c, sum(amount) as total')
            ->groupBy('method')
            ->toBase()
            ->get();

        $groups = [];
        foreach (static::CLOSING_GROUPS as $key => $label) {
            $rows = $byMethod->filter(fn ($r) => static::closingGroup((string) $r->method) === $key);
            if ($key === 'other' && $rows->isEmpty()) {
                continue;
            }
            $groups[] = ['label' => $label, 'count' => (int) $rows->sum('c'), 'amount' => round((float) $rows->sum('total'), 2)];
        }

        return ['groups' => $groups, 'count' => (int) $byMethod->sum('c'), 'total' => round((float) $byMethod->sum('total'), 2)];
    }

    public function exportCsv(): StreamedResponse
    {
        $report = $this->report;
        $rows = $this->reportQuery()->limit(2000)->get();
        $filename = 'report-'.$report.'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows, $report) {
            $out = fopen('php://output', 'w');
            if ($rows->isEmpty()) {
                fputcsv($out, ['no_data']);
                fclose($out);

                return;
            }

            $first = $this->flattenRow($rows->first(), $report);
            fputcsv($out, array_keys($first));
            foreach ($rows as $row) {
                fputcsv($out, array_values($this->flattenRow($row, $report)));
            }
            // the closing's totals under its rows
            if ($summary = $this->closingSummary()) {
                fputcsv($out, []);
                foreach ($summary['groups'] as $group) {
                    fputcsv($out, ['Total '.$group['label'], $group['count'], number_format($group['amount'], 2, '.', '')]);
                }
                fputcsv($out, ['Total', $summary['count'], number_format($summary['total'], 2, '.', '')]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /** @return array<string, mixed> */
    protected function flattenRow(object $row, string $report): array
    {
        return match ($report) {
            'cash_bill_closing' => [
                'Issue Date' => $row->created_at?->format('d/m/Y'),
                'Issue Time' => $row->created_at?->format('H:i'),
                'CB No.' => static::billOf($row)?->number,
                'CSN No.' => implode(' | ', array_column(static::csnPairs($row), 0)),
                'DO No.' => implode(' | ', array_column(static::csnPairs($row), 1)),
                'Payment Method' => \App\Enums\PaymentMethod::tryFrom((string) $row->method)?->getLabel() ?? $row->method,
                'Billing Customer Name' => $row->customer?->company_name,
                'Transport Charges' => static::billOf($row)?->subtotal,
                'SST' => static::billOf($row)?->tax_amount,
                'Rounding' => static::billOf($row)?->rounding_amount,
                'Total' => $row->amount,
            ],
            'cod_closing' => [
                'received_at' => optional($row->created_at)?->format('d/m/Y H:i'),
                'paid_by' => $row->methodLabel(),
                'lorry_no' => $row->lorry_no,
                'driver' => $row->driver?->name,
                'csns' => $row->csn_count,
                'amount' => $row->expected_amount,
                'received' => $row->received_amount,
                'short' => $row->shortage_amount,
                'payment_voucher' => $row->paymentVoucher?->number,
            ],
            'missing_csn' => [
                'csn' => $row->consignmentNote?->number,
                'branch' => $row->sourceBranch?->code,
                'status' => $row->status,
                'marked_missing_at' => optional($row->marked_missing_at)?->toDateTimeString(),
            ],
            'payments_cod' => [
                'id' => $row->id,
                'branch' => $row->sourceBranch?->code,
                'customer' => $row->customer?->company_name,
                'method' => $row->method,
                'amount' => $row->amount,
                'status' => $row->status,
            ],
            'commission' => [
                'number' => $row->number,
                'month' => $row->batch?->month,
                'branch' => $row->sourceBranch?->code,
                'lorry' => $row->lorry?->registration_no,
                'drivers' => $row->driverBreakdownText(),
                'system' => $row->system_amount,
                'final' => $row->final_amount,
                'status' => $row->status,
            ],
            'invoices' => [
                'number' => $row->number,
                'branch' => $row->sourceBranch?->code,
                'customer' => $row->customer?->company_name,
                'type' => $row->type,
                'total' => $row->total_amount,
                'autocount' => $row->autocount_sync_status,
            ],
            'autocount' => [
                'when' => optional($row->created_at)?->toDateTimeString(),
                'branch' => $row->sourceBranch?->code,
                'type' => $row->document_type,
                'doc_id' => $row->document_id,
                'ref' => $row->external_ref,
                'status' => $row->status,
            ],
            'einvoice' => [
                'invoice' => $row->invoice?->number,
                'status' => $row->status,
                'uuid' => $row->uuid,
            ],
            'vehicle' => [
                'lorry' => $row->lorry?->registration_no,
                'type' => $row->type,
                'expiry' => optional($row->expiry_date)?->toDateString(),
                'next_service' => optional($row->next_service_date)?->toDateString(),
            ],
            'break_bulk_psi' => [
                'number' => $row->number,
                'do' => $row->deliveryOrder?->number,
                'status' => $row->status,
            ],
            default => [
                'do' => $row->number,
                'csn' => $row->consignmentNote?->number,
                'branch' => $row->sourceBranch?->code,
                'lorry' => $row->lorry?->registration_no,
                'driver' => $row->driver?->name,
                'status' => $row->status?->value ?? $row->status,
            ],
        };
    }

    public function updatedData(): void
    {
        $this->resetTable();
    }

    /** Open to the roles ticked for "reports.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canAccess(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }
}
