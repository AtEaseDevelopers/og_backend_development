<?php

namespace App\Support;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Enums\CsnStatus;
use App\Filament\Resources\ConsignmentNoteResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Missing CSN Monitoring (client, 26 Nov 2026: 'which CSN has not come back from the driver; list those past 7 days').
 * Read from the CSNs themselves - delivered, the signed original not returned yet - so a CSN is listed as soon as its
 * return date has passed, without waiting for the nightly flagging (FlagMissingCsns) or a Refresh. Each CSN once:
 * 'Missing' when delivered more than the return period ago, 'Pending return' while still within it. The table
 * lists the Missing ones; Pending return is counted above it (and listed with the 'All unreturned' toggle).
 */
class MissingCsnMonitoringData
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function for(array $filters): array
    {
        $asOf = filled($filters['monitoring_date'] ?? null)
            ? Carbon::parse((string) $filters['monitoring_date'])->endOfDay()
            : now()->endOfDay();

        $graceDays = \App\Support\CsnReturnPeriod::days();
        // delivered on or before this moment = past the return period
        $cutoff = $asOf->copy()->subDays($graceDays);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = 15;

        $missing = fn () => $this->query($filters, $asOf)->whereHas('deliveryOrders', fn (Builder $do) => $do->whereNotNull('delivered_at')->where('delivered_at', '<=', $cutoff));
        $pending = fn () => $this->query($filters, $asOf)->whereDoesntHave('deliveryOrders', fn (Builder $do) => $do->whereNotNull('delivered_at')->where('delivered_at', '<=', $cutoff));

        $stats = [
            'unreturned' => $this->query($filters, $asOf)->count(),
            'pending_return' => $pending()->count(),
            'missing' => $missing()->count(),
        ];

        // the table: the CSNs past the return period, unless 'All unreturned' is chosen
        $listQuery = ($filters['status'] ?? null) === 'all' ? $this->query($filters, $asOf) : $missing();
        $total = (clone $listQuery)->count();

        $rows = $listQuery
            ->with(['customer', 'deliveryOrders.driver', 'deliveryOrders.lorry', 'deliveryOrders.jobSheet', 'sourceBranch'])
            ->get()
            ->map(fn (ConsignmentNote $csn): array => $this->formatRow($csn, $asOf, $graceDays))
            // the longest overdue first
            ->sortByDesc(fn (array $row) => $row['days_since_due'] ?? -1)
            ->values();

        return [
            'monitoring_date_label' => $asOf->format('d/m/Y'),
            'grace_days' => $graceDays,
            'stats' => $stats,
            'rows' => $rows->slice(($page - 1) * $perPage, $perPage)->values()->all(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'from' => $total === 0 ? 0 : (($page - 1) * $perPage) + 1,
            'to' => min($total, $page * $perPage),
        ];
    }

    /**
     * The CSNs delivered by the monitoring date whose signed original has not come back.
     *
     * @param  array<string, mixed>  $filters
     */
    private function query(array $filters, Carbon $asOf): Builder
    {
        $query = ConsignmentNote::query()
            ->where('status', CsnStatus::Delivered->value)
            ->where(fn (Builder $q) => $q->whereNull('return_status')->orWhere('return_status', '!=', 'returned'))
            ->whereDoesntHave('returnedCsn')
            ->whereHas('deliveryOrders', function (Builder $do) use ($filters, $asOf): void {
                $do->whereNotNull('delivered_at')->where('delivered_at', '<=', $asOf);

                if (filled($filters['branch_id'] ?? null)) {
                    $do->where('source_branch_id', $filters['branch_id']);
                }

                if (filled($filters['driver_id'] ?? null)) {
                    $do->where('driver_id', $filters['driver_id']);
                }

                if (filled($filters['lorry_id'] ?? null)) {
                    $do->where('lorry_id', $filters['lorry_id']);
                }

                if (filled($filters['job_sheet_id'] ?? null)) {
                    $do->where('job_sheet_id', $filters['job_sheet_id']);
                }
            });

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('customer_id', $filters['customer_id']);
        }

        if (filled($filters['csn_search'] ?? null)) {
            $query->where('number', 'like', '%'.trim((string) $filters['csn_search']).'%');
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function formatRow(ConsignmentNote $csn, Carbon $asOf, int $graceDays): array
    {
        // the delivery that closed the CSN: the latest one delivered
        $do = $csn->deliveryOrders->filter(fn ($d) => $d->delivered_at !== null)->sortByDesc('delivered_at')->first();
        $deliveredAt = $do?->delivered_at;
        $returnDueDate = $deliveredAt?->copy()->addDays($graceDays);
        $missing = $returnDueDate !== null && $returnDueDate->copy()->endOfDay()->lt($asOf->copy()->startOfDay()->addDay()) && $deliveredAt->lte($asOf->copy()->subDays($graceDays));
        $daysSinceDue = $missing ? (int) $returnDueDate->copy()->startOfDay()->diffInDays($asOf->copy()->startOfDay()) : null;

        return [
            'id' => $csn->id,
            'csn_number' => $csn->number,
            'job_sheet_number' => $do?->jobSheet?->number,
            'branch_name' => $csn->sourceBranch?->name ?? $csn->sourceBranch?->code,
            'driver_name' => $do?->driver?->name,
            'lorry_registration' => $do?->lorry?->registration_no,
            'customer_name' => $csn->customer_name ?: $csn->customer?->company_name,
            'delivered_at' => $deliveredAt?->format('d/m/Y'),
            'return_due_date' => $returnDueDate?->format('d/m/Y'),
            'days_since_due' => $daysSinceDue,
            'days_since_due_label' => $daysSinceDue !== null ? (string) $daysSinceDue : '—',
            'status' => $missing ? 'missing' : 'pending_return',
            'status_label' => $missing ? 'UNRETURNED' : 'PENDING RETURN',
            'is_missing' => $missing,
            // the CSN's own page (the CSN no. opens it)
            'view_url' => ConsignmentNoteResource::getUrl('view', ['record' => $csn]),
        ];
    }
}
