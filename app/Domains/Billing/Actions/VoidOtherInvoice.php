<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\OtherInvoice;
use App\Domains\MasterData\Models\Company;
use App\Enums\DocumentType;
use App\Models\User;
use App\Services\DocumentNumberingService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Void an Other Invoice (user, 12 Dec 2026): it stays in the list as Voided, never deleted. As Void order asks:
 * "Create credit note?" Yes = a Credit Note for the invoice total against it; then "Create refund note?" Yes = a
 * draft Refund Note for what was paid, completed on Billing > Refund Notes.
 */
class VoidOtherInvoice
{
    public function __construct(private DocumentNumberingService $numbering, private CreateRefundNote $refunds) {}

    /** @return array{credit_note: ?string, refund_note: ?string} */
    public function execute(OtherInvoice $invoice, User $actor, string $reason, bool $creditNote = true, bool $refundNote = false): array
    {
        if ($invoice->isVoided()) {
            throw new InvalidArgumentException('This invoice is already voided.');
        }

        if (blank(trim($reason))) {
            throw new InvalidArgumentException('Enter the reason.');
        }

        return DB::transaction(function () use ($invoice, $actor, $reason, $creditNote, $refundNote): array {
            $branchId = (int) ($invoice->branch_id ?: Company::query()->withoutGlobalScopes()->whereKey($invoice->company_id)->value('branch_id'));
            $paid = $invoice->paidAmount();
            $note = null;
            $refund = null;

            if ($creditNote && (float) $invoice->total_amount > 0) {
                $note = CreditNote::query()->create([
                    'number' => $this->numbering->next($branchId, DocumentType::CreditNote),
                    'company_id' => $invoice->company_id,
                    'source_branch_id' => $branchId,
                    'customer_id' => $invoice->customer_id,
                    'other_invoice_id' => $invoice->id,
                    'credit_date' => now()->toDateString(),
                    'reason' => 'Other Invoice '.$invoice->number.' voided: '.trim($reason),
                    'subtotal' => $invoice->subtotal,
                    'tax_amount' => $invoice->tax_amount,
                    'total_amount' => $invoice->total_amount,
                    'refund_amount' => 0,
                    'created_by' => $actor->id,
                ]);

                if ($refundNote && $paid > 0) {
                    $refund = $this->refunds->manual([
                        'customer_id' => $invoice->customer_id,
                        'source' => 'c:'.$note->id,
                        'amount' => $paid,
                        'remarks' => 'Other Invoice '.$invoice->number.' voided: '.trim($reason),
                    ], $actor, $branchId);
                    $refund->forceFill(['knock_off_invoice_number' => $invoice->number])->save();
                }
            }

            $invoice->forceFill(['voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => trim($reason)])->save();

            return ['credit_note' => $note?->number, 'refund_note' => $refund?->number];
        });
    }
}
