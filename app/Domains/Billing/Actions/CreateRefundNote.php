<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\RefundNote;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\DocumentType;
use App\Models\User;
use App\Services\DocumentNumberingService;

/**
 * A Refund Note: the amount paid back, payment remarks, the bank account involved and the invoice number it is
 * knocked off against. Created by hand on Billing -> Refund Notes only (user, 10 Dec 2026; no longer on an overpayment). Completed notes join the
 * AutoCount sync (later phase).
 */
class CreateRefundNote
{
    public function __construct(private DocumentNumberingService $numbering) {}

    public function execute(
        Quotation $quotation,
        float $amount,
        User $actor,
        ?Payment $payment = null,
        ?string $bankAccount = null,
        ?string $remarks = null,
    ): RefundNote {
        $quotation->loadMissing(['branch', 'invoices']);
        $invoice = $quotation->invoices->sortByDesc('id')->first();

        return RefundNote::query()->create([
            'number' => $this->numbering->next($quotation->branch, DocumentType::RefundNote),
            'company_id' => $quotation->company_id,
            'source_branch_id' => $quotation->branch_id,
            'customer_id' => $quotation->customer_id,
            'quotation_id' => $quotation->id,
            'invoice_id' => $invoice?->id,
            'payment_id' => $payment?->id,
            'amount' => round($amount, 2),
            'bank_account' => $bankAccount,
            'knock_off_invoice_number' => $invoice?->number ?? $quotation->proformaInvoice?->number,
            'remarks' => $remarks,
            'status' => RefundNote::STATUS_DRAFT,
            'created_by' => $actor->id,
        ]);
    }

    /**
     * A refund note keyed by hand on Billing -> Refund Notes (user, 10 Dec 2026: the only place one is created): for
     * a customer, the amount, and - when it has one - the invoice / cash bill it is knocked off against (its order
     * follows). Draft until Complete refund.
     *
     * @param  array{customer_id: int|string, invoice_id?: int|string|null, amount: mixed, bank_account?: ?string, remarks?: ?string}  $data
     */
    public function manual(array $data, User $actor, \App\Domains\MasterData\Models\Branch|int $branch): RefundNote
    {
        $amount = round((float) ($data['amount'] ?? 0), 2);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('Enter the refund amount.');
        }

        $customer = \App\Domains\MasterData\Models\Customer::query()->findOrFail($data['customer_id']);
        // "p:12" = a payment record, "c:5" = a credit note (user, 10 Dec 2026): the refund is for it, its invoice follows
        [$kind, $sourceId] = array_pad(explode(':', (string) ($data['source'] ?? ''), 2), 2, null);
        $payment = $kind === 'p' ? Payment::query()->where('customer_id', $customer->id)->findOrFail($sourceId) : null;
        $creditNote = $kind === 'c' ? \App\Domains\Billing\Models\CreditNote::query()->where('customer_id', $customer->id)->findOrFail($sourceId) : null;
        $invoiceId = $payment?->invoice_id ?? $creditNote?->invoice_id ?? ($data['invoice_id'] ?? null);
        $invoice = filled($invoiceId)
            ? \App\Domains\Billing\Models\Invoice::query()->where('customer_id', $customer->id)->find($invoiceId)
            : null;
        $branchId = $invoice?->source_branch_id ?: ($branch instanceof \App\Domains\MasterData\Models\Branch ? $branch->id : $branch);

        $note = RefundNote::query()->create([
            'number' => $this->numbering->next((int) $branchId, DocumentType::RefundNote),
            'company_id' => $invoice?->company_id ?? $customer->company_id,
            'source_branch_id' => $branchId,
            'customer_id' => $customer->id,
            'quotation_id' => $payment?->quotation_id ?? $invoice?->quotation_id,
            'invoice_id' => $invoice?->id,
            'payment_id' => $payment?->id,
            'amount' => $amount,
            'bank_account' => filled($data['bank_account'] ?? null) ? trim((string) $data['bank_account']) : null,
            'knock_off_invoice_number' => $invoice?->number,
            'remarks' => filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null,
            'status' => RefundNote::STATUS_DRAFT,
            'created_by' => $actor->id,
        ]);

        // the credit note keeps its refund note (only when it has none yet)
        if ($creditNote && ! $creditNote->refund_note_id) {
            $creditNote->forceFill(['refund_note_id' => $note->id])->save();
        }

        return $note;
    }

    public function complete(RefundNote $note, User $actor, ?string $bankAccount = null, ?string $remarks = null): RefundNote
    {
        $note->update([
            'status' => RefundNote::STATUS_COMPLETED,
            'completed_at' => now(),
            'bank_account' => $bankAccount ?? $note->bank_account,
            'remarks' => $remarks ?? $note->remarks,
        ]);

        activity()->performedOn($note)->causedBy($actor)->log('Refund note completed');

        return $note->fresh();
    }
}
