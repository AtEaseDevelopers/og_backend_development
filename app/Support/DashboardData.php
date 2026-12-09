<?php

namespace App\Support;

use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Billing\Models\RefundNote;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Models\FailedDelivery;
use App\Domains\Delivery\Models\MissingCsnLog;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\Quotation\Models\CreditApprovalRequest;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\CsnStatus;
use App\Enums\JobSheetStatus;
use App\Filament\Pages\AutoCountSync;
use App\Filament\Pages\CodReconciliation;
use App\Filament\Pages\DailyLorrySchedule;
use App\Filament\Pages\Orders;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Filament\Resources\CreditApprovalRequestResource;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\JobSheetResource;
use App\Filament\Resources\MissingCsnLogResource;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\PaymentSubmissionResource;
use App\Filament\Resources\RefundNoteResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The figures of the branch dashboard (user, 9 Dec 2026, the "Admin Dashboard Programmer Guide"): four figures and
 * the follow-up queues of Operations, and of Billing & accounts. Every figure is of the company being viewed; the
 * CSN figures go through the CSN list's own query (moved-in CSNs, transfer-code access). A figure opens the list it
 * counts - a link never approves, releases or assigns anything. A queue a role may not open is left out.
 *
 * Not on the dashboard, because the system has no data for them (9 Dec 2026): "Overdue deliveries" (there is no
 * agreed delivery due date - the expected delivery date is free text) and "Counter payments: second approval" (a
 * payment has one approval since 27 Oct 2026).
 */
class DashboardData
{
    private ?int $companyId;

    private Carbon $today;

    public function __construct()
    {
        $this->companyId = CurrentCompany::id();
        $this->today = now()->startOfDay();
    }

    /** CSNs of this company as the CSN list sees them. */
    private function csns(): Builder
    {
        return ConsignmentNoteResource::getEloquentQuery();
    }

    private function scoped(Builder $query, string $column = 'company_id'): Builder
    {
        return $query->when($this->companyId, fn (Builder $q) => $q->where($column, $this->companyId));
    }

    private function csnUrl(array $query): string
    {
        return ConsignmentNoteResource::getUrl('index').'?'.http_build_query($query);
    }

    /** "Oldest: 2 days" from the oldest date of a queue. */
    private function oldest(mixed $date): ?string
    {
        if (! $date) {
            return null;
        }

        $from = Carbon::parse($date);
        $hours = (int) $from->diffInHours(now());

        return 'Oldest: '.match (true) {
            $hours < 1 => 'under 1 hour',
            $hours < 24 => $hours.' hour'.($hours === 1 ? '' : 's'),
            default => ($days = (int) $from->copy()->startOfDay()->diffInDays($this->today)).' day'.($days === 1 ? '' : 's'),
        };
    }

    // ---- Operations ----------------------------------------------------------------------------------------------

    /** Released CSNs not delivered or cancelled, with no lorry on them (a claimed CSN can still be unassigned). */
    private function awaitingLorry(): Builder
    {
        return $this->csns()
            ->whereIn('status', [CsnStatus::Draft->value, CsnStatus::Confirmed->value, CsnStatus::PendingAssignment->value])
            ->whereDoesntHave('deliveryOrder');
    }

    /** Pick Up CSNs whose pickup date is today or earlier and that are not moving yet; an undated one is not due. */
    private function pickupsDue(): Builder
    {
        return $this->csns()
            ->where('service_type', 'pickup')
            ->whereNotNull('pickup_date')
            ->whereDate('pickup_date', '<=', $this->today)
            ->whereIn('status', [CsnStatus::Draft->value, CsnStatus::Confirmed->value, CsnStatus::PendingAssignment->value, CsnStatus::Assigned->value])
            ->whereDoesntHave('subsheets', fn (Builder $q) => $q->where('task_type', 'incoming_psi')->whereIn('handover_status', ['collected', 'completed']));
    }

    private function inTransit(): Builder
    {
        return $this->csns()->where('status', CsnStatus::InTransit->value);
    }

    /** Delivered by the day the delivery was completed, not the CSN's date. */
    private function deliveredToday(): Builder
    {
        return $this->csns()
            ->where('status', CsnStatus::Delivered->value)
            ->whereHas('deliveryOrder', fn (Builder $q) => $q->whereDate('delivered_at', $this->today));
    }

    /** Today's jobs with a lorry that the driver has not checked in for. */
    private function jobsNotStarted(): Builder
    {
        return $this->scoped(JobSheet::query())
            ->whereDate('operating_date', $this->today)
            ->where('status', JobSheetStatus::Draft->value)
            ->whereNotNull('lorry_id')
            ->whereNull('checked_in_at');
    }

    /** @return list<array{label: string, value: string, note: string, url: ?string}> */
    public function operationsCards(): array
    {
        $canCsn = Permissions::screen(ConsignmentNoteResource::class);

        return [
            ['label' => 'Awaiting lorry', 'value' => (string) $this->awaitingLorry()->count(), 'note' => 'All open CSNs', 'url' => $canCsn ? $this->csnUrl(['csn' => 'all', 'assigned' => 0]) : null],
            ['label' => 'Pickups due', 'value' => (string) $this->pickupsDue()->count(), 'note' => 'Today + overdue', 'url' => $canCsn ? $this->csnUrl(['service' => 'pickup', 'csn_until' => $this->today->toDateString()]) : null],
            ['label' => 'In transit', 'value' => (string) $this->inTransit()->count(), 'note' => 'All active CSNs', 'url' => $canCsn ? $this->csnUrl(['csn' => 'all', 'activeTab' => 'in_transit']) : null],
            ['label' => 'Delivered today', 'value' => (string) $this->deliveredToday()->count(), 'note' => 'Delivery date: '.$this->today->format('j M'), 'url' => $canCsn ? $this->csnUrl(['csn' => 'all', 'activeTab' => 'delivered']) : null],
        ];
    }

    /**
     * The "Needs action" queues by tab; a row a role may not open is left out.
     *
     * @return array<string, list<array{label: string, note: string, count: int, url: string}>>
     */
    public function queues(): array
    {
        $canCsn = Permissions::screen(ConsignmentNoteResource::class);
        $rows = ['dispatch' => [], 'approvals' => [], 'exceptions' => []];

        if ($canCsn) {
            $rows['dispatch'][] = ['label' => 'CSNs awaiting lorry', 'count' => $this->awaitingLorry()->count(),
                'note' => collect([$this->oldest($this->awaitingLorry()->min('issued_at')), 'All dates'])->filter()->implode(' · '),
                'url' => $this->csnUrl(['csn' => 'all', 'assigned' => 0])];
            $rows['dispatch'][] = ['label' => 'Pickups due / overdue', 'count' => $this->pickupsDue()->count(),
                'note' => collect([$this->oldest($this->pickupsDue()->min('pickup_date')), 'Incomplete pickups'])->filter()->implode(' · '),
                'url' => $this->csnUrl(['service' => 'pickup', 'csn_until' => $this->today->toDateString()])];
            $transfers = $this->csns()->where('transfer_claim_pending', true)->whereNotIn('status', [CsnStatus::Delivered->value, CsnStatus::Cancelled->value]);
            $rows['dispatch'][] = ['label' => 'Transfer requests to accept', 'count' => (clone $transfers)->count(),
                'note' => 'Receiving lorry has not claimed yet',
                'url' => $this->csnUrl(['csn' => 'all', 'activeTab' => 'in_transit'])];
        }

        if (Permissions::screen(JobSheetResource::class)) {
            $rows['dispatch'][] = ['label' => 'Assigned jobs not started', 'count' => $this->jobsNotStarted()->count(),
                'note' => 'Today\'s jobs', 'url' => JobSheetResource::getUrl('index')];
        }

        if (Permissions::screen(Orders::class)) {
            $drafts = $this->scoped(Quotation::query())->where('status', 'draft')->whereDoesntHave('newerVersion');
            $rows['approvals'][] = ['label' => 'Quotations needing pricing', 'count' => (clone $drafts)->count(),
                'note' => collect([$this->oldest((clone $drafts)->min('created_at')), 'Sales follow-up'])->filter()->implode(' · '),
                'url' => Orders::getUrl().'?'.http_build_query(['qs' => 'draft'])];
        }

        if (Permissions::screen(PaymentSubmissionResource::class)) {
            $proofs = $this->scoped(PaymentSubmission::query())->whereIn('status', ['submitted', 'verified']);
            $rows['approvals'][] = ['label' => 'Payment proof to review', 'count' => (clone $proofs)->count(),
                'note' => collect([$this->oldest((clone $proofs)->min('created_at')), 'Awaiting verification'])->filter()->implode(' · '),
                'url' => PaymentSubmissionResource::getUrl('index')];
        }

        if (Permissions::screen(CreditApprovalRequestResource::class)) {
            $credit = $this->scoped(CreditApprovalRequest::query())->where('status', 'pending');
            $rows['approvals'][] = ['label' => 'Credit-limit / term approval', 'count' => (clone $credit)->count(),
                'note' => collect([$this->oldest((clone $credit)->min('created_at')), 'Admin decision'])->filter()->implode(' · '),
                'url' => CreditApprovalRequestResource::getUrl('index').'?'.http_build_query(['tableFilters' => ['status' => ['value' => 'pending']]])];
        }

        if ($canCsn) {
            $failed = FailedDelivery::query()->whereNull('replacement_do_id')
                ->whereHas('deliveryOrder', fn (Builder $q) => $q->where('status', 'failed')->when($this->companyId, fn (Builder $r) => $r->where('company_id', $this->companyId)));
            $rows['exceptions'][] = ['label' => 'Failed deliveries', 'count' => (clone $failed)->count(),
                'note' => collect([$this->oldest((clone $failed)->min('created_at')), 'Follow-up needed'])->filter()->implode(' · '),
                'url' => $this->csnUrl(['csn' => 'all', 'activeTab' => 'failed'])];
        }

        if (Permissions::screen(MissingCsnLogResource::class)) {
            $missing = $this->scoped(MissingCsnLog::query())->whereNull('resolved_at');
            $rows['exceptions'][] = ['label' => 'Missing / returned CSNs unresolved', 'count' => (clone $missing)->count(),
                'note' => collect([$this->oldest((clone $missing)->min('created_at')), 'Investigation open'])->filter()->implode(' · '),
                'url' => MissingCsnLogResource::getUrl('index')];
        }

        if (Permissions::screen(DailyLorrySchedule::class)) {
            $rows['exceptions'][] = ['label' => 'Drivers not checked in', 'count' => (int) $this->jobsNotStarted()->whereNotNull('driver_id')->distinct()->count('driver_id'),
                'note' => 'Today\'s assigned drivers only',
                'url' => DailyLorrySchedule::getUrl().'?'.http_build_query(['date' => $this->today->toDateString()])];
        }

        return $rows;
    }

    /**
     * Today's jobs and trips: the first five, each trip its own row; progress is delivered / assigned CSNs (the main
     * delivery of a CSN, not its subsheet legs). A job without a lorry and without a CSN is not listed.
     *
     * @return array{rows: list<array<string, mixed>>, shown: int, total: int, ready: int, url: ?string}
     */
    public function jobs(): array
    {
        $main = fn ($q) => $q->whereNull('subsheet_id')->whereNull('parent_do_id')->where('status', '!=', 'cancelled');
        $query = $this->scoped(JobSheet::query())
            ->whereDate('operating_date', $this->today)
            ->where(fn (Builder $q) => $q->whereNotNull('lorry_id')->orWhereHas('deliveryOrders'));
        $total = (clone $query)->count();
        $jobs = $query
            ->with(['lorry:id,registration_no', 'driver:id,name'])
            ->withCount(['deliveryOrders as csn_count' => $main, 'deliveryOrders as delivered_count' => fn ($q) => $main($q)->where('status', 'delivered')])
            ->orderByRaw("case status when 'in_transit' then 0 when 'draft' then 1 else 2 end")
            ->orderBy('id')
            ->limit(5)
            ->get();

        $busy = $this->scoped(JobSheet::query())->whereDate('operating_date', $this->today)->where('status', JobSheetStatus::InTransit->value)->whereNotNull('lorry_id')->pluck('lorry_id');
        $ready = $this->scoped(Lorry::query())->where('is_active', true)->where('status', 'available')->whereNotIn('id', $busy)->count();

        return [
            'rows' => $jobs->map(function (JobSheet $job): array {
                $status = $job->status instanceof \BackedEnum ? $job->status->value : $job->status;
                [$state, $tone] = match (true) {
                    $status === JobSheetStatus::InTransit->value => ['In transit', 'blue'],
                    $status === JobSheetStatus::Completed->value => ['Trip completed', 'green'],
                    ! $job->lorry_id => ['No lorry yet', 'gray'],
                    $job->checked_in_at !== null => ['Ready to start', 'green'],
                    default => ['Check-in needed', 'amber'],
                };

                return [
                    'title' => ($job->lorry?->registration_no ?? $job->lorry_no ?? 'No lorry').' · '.$job->tripLabel(),
                    'sub' => collect([$job->number, $job->driver?->name ?? $job->driver_name, $job->delivered_count.' / '.$job->csn_count.' CSNs'])->filter()->implode(' · '),
                    'state' => $state,
                    'tone' => $tone,
                    'url' => Permissions::screen(JobSheetResource::class) ? JobSheetResource::getUrl('view', ['record' => $job]) : null,
                ];
            })->all(),
            'shown' => $jobs->count(),
            'total' => $total,
            'ready' => $ready,
            'url' => Permissions::screen(JobSheetResource::class) ? JobSheetResource::getUrl('index') : null,
        ];
    }

    // ---- Billing & accounts --------------------------------------------------------------------------------------

    public function canSeeBilling(): bool
    {
        return Permissions::screen(InvoiceResource::class);
    }

    /** Invoices and cash bills that count as billed: not a draft, not cancelled (a proforma is never an invoice). */
    private function billed(): Builder
    {
        return $this->scoped(Invoice::query())->whereNotIn('status', ['draft', 'cancelled']);
    }

    private function billedThisMonth(): Builder
    {
        return $this->billed()->whereBetween('invoice_date', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()]);
    }

    /** The unpaid balance of the open invoices: total less credit notes less completed payments, never below 0 each. */
    private function balances(Builder $invoices): float
    {
        return round((float) $this->balanceEach($invoices)->sum(), 2);
    }

    /** @return \Illuminate\Support\Collection<int, float> the unpaid balance by invoice id */
    private function balanceEach(Builder $invoices): \Illuminate\Support\Collection
    {
        $rows = $invoices->get(['id', 'total_amount']);

        if ($rows->isEmpty()) {
            return collect();
        }

        $paid = Payment::query()->whereIn('invoice_id', $rows->pluck('id'))->where('status', 'completed')->selectRaw('invoice_id, sum(amount) as paid')->groupBy('invoice_id')->pluck('paid', 'invoice_id');
        $credited = CreditNote::query()->whereIn('invoice_id', $rows->pluck('id'))->selectRaw('invoice_id, sum(total_amount) as credited')->groupBy('invoice_id')->pluck('credited', 'invoice_id');

        return $rows->mapWithKeys(fn (Invoice $invoice) => [$invoice->id => max(0, round((float) $invoice->total_amount - (float) ($credited[$invoice->id] ?? 0) - (float) ($paid[$invoice->id] ?? 0), 2))]);
    }

    private function openInvoices(): Builder
    {
        return $this->scoped(Invoice::query())->whereIn('status', ['confirmed', 'outstanding', 'partially_paid']);
    }

    /** COD payments collected by a driver and not verified yet (the handover). */
    private function codPending(): Builder
    {
        return $this->scoped(Payment::query())->where('method', 'cod')->where('status', 'completed')
            ->where(fn (Builder $q) => $q->whereNull('reconciliation_status')->orWhere('reconciliation_status', 'pending'));
    }

    private function rm(float $amount): string
    {
        return 'RM '.number_format($amount, 2);
    }

    /** @return list<array{label: string, value: string, note: string, url: ?string}> */
    public function billingCards(): array
    {
        $collected = (float) $this->codPending()->sum('amount');
        // COD still to collect: the CSNs waiting for their COD, less nothing collected yet
        $uncollected = (float) $this->csns()->where('payment_status', 'cod_pending')->whereNotIn('status', [CsnStatus::Cancelled->value])->sum('total_amount');

        return [
            ['label' => 'Invoiced + Cash Bills', 'value' => $this->rm((float) $this->billedThisMonth()->sum('total_amount')), 'note' => 'Documents this month', 'url' => InvoiceResource::getUrl('index')],
            ['label' => 'Verified receipts', 'value' => $this->rm((float) $this->scoped(Payment::query())->where('status', 'completed')->where('created_at', '>=', now()->startOfMonth())->sum('amount')),
                'note' => 'Payments this month', 'url' => Permissions::screen(PaymentResource::class) ? PaymentResource::getUrl('index') : null],
            ['label' => 'Outstanding balance', 'value' => $this->rm($this->balances($this->openInvoices())), 'note' => 'Across all invoice dates',
                'url' => InvoiceResource::getUrl('index').'?'.http_build_query(['tableFilters' => ['status' => ['value' => 'outstanding']]])],
            ['label' => 'COD unsettled', 'value' => $this->rm($collected + $uncollected), 'note' => 'To collect '.number_format($uncollected, 2).' · to hand over '.number_format($collected, 2),
                'url' => Permissions::screen(CodReconciliation::class) ? CodReconciliation::getUrl() : null],
        ];
    }

    /** @return list<array{label: string, note: string, count: int, url: string}> */
    public function accountsQueue(): array
    {
        $rows = [];

        if (Permissions::screen(CodReconciliation::class)) {
            $rows[] = ['label' => 'COD reconciliation', 'count' => $this->codPending()->count(), 'note' => 'Collection and driver handover', 'url' => CodReconciliation::getUrl()];
        }

        $overdue = $this->openInvoices()->where('type', 'term')->whereDate('due_date', '<', $this->today);
        $overdueCount = $this->balanceEach($overdue)->filter(fn (float $balance) => $balance > 0)->count();
        $rows[] = ['label' => 'Overdue credit invoices', 'count' => $overdueCount, 'note' => 'According to each customer\'s terms',
            'url' => InvoiceResource::getUrl('index').'?'.http_build_query(['tableFilters' => ['type' => ['value' => 'term'], 'status' => ['value' => 'outstanding']]])];

        if (Permissions::screen(RefundNoteResource::class)) {
            $rows[] = ['label' => 'Refunds to complete', 'count' => $this->scoped(RefundNote::query())->where('status', 'draft')->count(), 'note' => 'Approved refunds awaiting completion',
                'url' => RefundNoteResource::getUrl('index').'?'.http_build_query(['tableFilters' => ['status' => ['value' => 'draft']]])];
        }

        if (Permissions::screen(AutoCountSync::class)) {
            $rows[] = ['label' => 'AutoCount sync failed', 'count' => $this->scoped(Invoice::query())->where('autocount_sync_status', 'failed')->count(), 'note' => 'Show record and failure reason', 'url' => AutoCountSync::getUrl()];
        }

        return $rows;
    }

    /** This month's billed documents by payment type. @return list<array{label: string, note: string}> */
    public function paymentTypes(): array
    {
        $sums = $this->billedThisMonth()->selectRaw('type, sum(total_amount) as total')->groupBy('type')->pluck('total', 'type');

        return [
            ['label' => 'Cash · '.$this->rm((float) ($sums['cash_bill'] ?? 0)), 'note' => 'Cash Bills of the month.'],
            ['label' => 'COD · '.$this->rm((float) ($sums['cod'] ?? 0)), 'note' => 'COD invoices of the month.'],
            ['label' => 'Credit · '.$this->rm((float) ($sums['term'] ?? 0)), 'note' => 'Term invoices of the month.'],
        ];
    }
}
