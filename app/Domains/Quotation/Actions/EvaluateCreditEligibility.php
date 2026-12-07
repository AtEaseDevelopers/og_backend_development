<?php

namespace App\Domains\Quotation\Actions;

use App\Domains\Billing\Models\Invoice;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Models\CreditApprovalRequest;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\InvoiceStatus;
use App\Enums\QuotationStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Does a Credit / Term order need the Branch Manager's credit approval? (user, 30 Nov 2026) Only when it takes the
 * customer over the credit limit: what the customer owes already (the unpaid balance of its invoices, plus its Credit
 * / Term consignment notes not billed yet - those are invoiced at the month's end) plus this order is more than the
 * limit. Before, an order was also held when the customer had an overdue invoice or the order's price had no known
 * source, so the same customer was sometimes held and sometimes not; those two no longer hold an order. A customer
 * without a credit limit (0) is never held.
 */
class EvaluateCreditEligibility
{
    /**
     * @return array{allowed: bool, reasons: array<int, string>, request: ?CreditApprovalRequest}
     */
    public function execute(Quotation $quotation, User $actor, bool $createRequest = true): array
    {
        $quotation->loadMissing('customer', 'branch');
        $customer = $quotation->customer;

        $reasons = [];

        if (! $customer->is_credit) {
            return ['allowed' => true, 'reasons' => [], 'request' => null];
        }

        $limit = (float) $customer->credit_limit;
        $outstanding = static::outstanding($customer, $quotation);
        $order = (float) $quotation->total_amount;

        if ($limit > 0 && round($outstanding + $order, 2) > $limit) {
            $reasons[] = sprintf(
                'Credit limit exceeded (limit RM %s, outstanding RM %s, this order RM %s)',
                number_format($limit, 2),
                number_format($outstanding, 2),
                number_format($order, 2)
            );
        }

        if ($reasons === []) {
            return ['allowed' => true, 'reasons' => [], 'request' => null];
        }

        $request = null;
        if ($createRequest) {
            $request = CreditApprovalRequest::query()
                ->where('quotation_id', $quotation->id)
                ->where('status', 'pending')
                ->first();

            if (! $request) {
                $request = DB::transaction(function () use ($quotation, $customer, $actor, $reasons) {
                    $quotation->update(['status' => QuotationStatus::PendingApproval]);

                    return CreditApprovalRequest::query()->create([
                        'customer_id' => $customer->id,
                        'company_id' => $quotation->company_id,
                        'branch_id' => $quotation->branch_id,
                        'quotation_id' => $quotation->id,
                        'reason' => implode('; ', $reasons),
                        'requested_amount' => $quotation->total_amount,
                        'trigger_details' => ['reasons' => $reasons],
                        'status' => 'pending',
                        'requested_by' => $actor->id,
                    ]);
                });
            }
        }

        return ['allowed' => false, 'reasons' => $reasons, 'request' => $request];
    }

    /**
     * What a credit customer owes: the unpaid balance of its open invoices, plus its Credit / Term consignment notes
     * that are not on a term invoice yet (billed at the month's end). $except's own consignment notes are left out
     * (the order being checked is added by the caller).
     */
    public static function outstanding(Customer $customer, ?Quotation $except = null): float
    {
        $open = Invoice::query()
            ->with(['payments', 'creditNotes'])
            ->where('customer_id', $customer->id)
            ->whereIn('status', [InvoiceStatus::Confirmed->value, InvoiceStatus::Outstanding->value, InvoiceStatus::PartiallyPaid->value])
            ->get();
        $invoiced = $open->sum(fn (Invoice $invoice) => max(0, (float) $invoice->total_amount - $invoice->creditedAmount() - (float) $invoice->payments->where('status', 'completed')->sum('amount')));

        $billedCsns = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.customer_id', $customer->id)
            ->where('invoices.status', '!=', InvoiceStatus::Cancelled->value)
            ->whereNotNull('invoice_lines.consignment_note_id')
            ->pluck('invoice_lines.consignment_note_id');

        $unbilled = \App\Domains\Consignment\Models\ConsignmentNote::query()
            ->withoutGlobalScopes()
            ->where('customer_id', $customer->id)
            ->where('billing_type', \App\Enums\CsnBillingType::Term->value)
            ->where('status', '!=', \App\Enums\CsnStatus::Cancelled->value)
            ->when($billedCsns->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $billedCsns))
            ->when($except, fn ($q) => $q->where(fn ($w) => $w->whereNull('quotation_id')->orWhere('quotation_id', '!=', $except->id)))
            ->sum('total_amount');

        return round((float) $invoiced + (float) $unbilled, 2);
    }
}
