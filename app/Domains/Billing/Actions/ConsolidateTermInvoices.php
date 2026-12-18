<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Enums\CsnBillingType;
use App\Enums\CsnStatus;
use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Services\DocumentNumberingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ConsolidateTermInvoices
{
    public function __construct(private DocumentNumberingService $numbering) {}

    /**
     * Consolidate delivered term CSNs for a billing month.
     * One invoice per customer per source branch; optionally only some branch / customers.
     *
     * @param  list<int|string>|null  $customerIds  only these customers (empty / null = every customer)
     * @return Collection<int, Invoice>
     */
    public function execute(string $billingMonth, ?int $branchId = null, ?array $customerIds = null): Collection
    {
        [$year, $month] = explode('-', $billingMonth);

        // a CSN already invoiced in any month (or through its order's invoice) is not invoiced again
        $invoicedCsnIds = Invoice::query()
            ->where('type', 'term')
            ->where('status', '!=', 'cancelled')
            ->with('lines')
            ->get()
            ->flatMap(fn (Invoice $invoice) => $invoice->lines->pluck('consignment_note_id'))
            ->filter()
            ->unique()
            ->all();

        $query = ConsignmentNote::query()
            ->with(['lines', 'sourceBranch', 'customer', 'deliveryOrder'])
            ->where('billing_type', CsnBillingType::Term)
            ->where('status', CsnStatus::Delivered)
            ->when($invoicedCsnIds !== [], fn ($q) => $q->whereNotIn('id', $invoicedCsnIds))
            // the month delivered, unless the CSN was moved to a month (user, 3 Nov 2026): then that month
            ->where(fn ($q) => $q
                ->where(fn ($own) => $own->whereNull('period_month')->whereHas('deliveryOrder', function ($d) use ($year, $month) {
                    $d->whereYear('delivered_at', $year)->whereMonth('delivered_at', $month);
                }))
                ->orWhere('period_month', $billingMonth));

        if ($branchId) {
            $query->where('source_branch_id', $branchId);
        }

        $customerIds = array_values(array_filter(array_map('intval', $customerIds ?? [])));

        if ($customerIds !== []) {
            $query->whereIn('customer_id', $customerIds);
        }

        $groups = $query->get()->groupBy(fn (ConsignmentNote $csn) => $csn->source_branch_id.'-'.$csn->customer_id);

        // the cancellation charges of voided credit term orders that wait for this invoice (client's list "Goods
        // Return, Cancellation and Refund" no. 17, via user 19 Dec 2026): voided up to the end of the billing month
        $fees = \App\Domains\Quotation\Models\Quotation::query()
            ->where('void_fee_pending', '>', 0)
            ->whereNotNull('voided_at')
            ->whereNotNull('customer_id')
            ->where('voided_at', '<', \Illuminate\Support\Carbon::createFromDate((int) $year, (int) $month, 1)->startOfMonth()->addMonth())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($customerIds !== [], fn ($q) => $q->whereIn('customer_id', $customerIds))
            ->get()
            ->groupBy(fn ($order) => $order->branch_id.'-'.$order->customer_id);

        // a customer with a charge and no delivered CSN this month still gets an invoice, of the charge
        foreach ($fees->keys() as $key) {
            $groups[$key] ??= collect();
        }

        return DB::transaction(function () use ($groups, $billingMonth, $fees) {
            $invoices = collect();

            foreach ($groups as $key => $csns) {
                $voided = $fees->get($key, collect());
                /** @var ConsignmentNote|null $first */
                $first = $csns->first();
                $customer = Customer::query()->findOrFail($first?->customer_id ?? $voided->first()->customer_id);
                $branch = Branch::query()->findOrFail($first?->source_branch_id ?? $voided->first()->branch_id);

                $subtotal = (float) $csns->sum('subtotal') + (float) $voided->sum('void_fee_pending');
                $tax = (float) $csns->sum('tax_amount');
                $rawTotal = $subtotal + $tax;
                $rounded = round($rawTotal, 2);
                $rounding = round($rounded - $rawTotal, 2);

                $dueDate = $customer->credit_term_days > 0
                    ? now()->addDays($customer->credit_term_days)->toDateString()
                    : now()->toDateString();

                $invoice = Invoice::query()->create([
                    'number' => $this->numbering->next($branch, DocumentType::Invoice),
                    'source_branch_id' => $branch->id,
                    'customer_id' => $customer->id,
                    'type' => 'term',
                    'billing_month' => $billingMonth,
                    'status' => InvoiceStatus::Outstanding->value,
                    'subtotal' => $subtotal,
                    'tax_amount' => $tax,
                    'rounding_amount' => $rounding,
                    'total_amount' => $rounded,
                    'invoice_date' => now()->toDateString(),
                    'due_date' => $dueDate,
                ]);

                foreach ($csns as $csn) {
                    $invoice->lines()->create([
                        'consignment_note_id' => $csn->id,
                        'delivery_order_id' => $csn->deliveryOrder?->id,
                        'description' => 'CSN '.$csn->number.' — '.$csn->delivery_address,
                        'amount' => $csn->total_amount,
                    ]);
                }

                foreach ($voided as $order) {
                    $invoice->lines()->create([
                        'quotation_id' => $order->id,
                        'description' => 'Cancellation charge — order '.$order->orderNumber().' voided',
                        'amount' => $order->void_fee_pending,
                    ]);
                    $order->forceFill(['void_fee_pending' => null])->saveQuietly();
                }

                $invoices->push($invoice->load('lines'));
            }

            return $invoices;
        });
    }
}
