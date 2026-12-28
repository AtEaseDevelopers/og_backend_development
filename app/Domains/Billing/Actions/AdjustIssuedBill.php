<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\Invoice;
use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Models\User;
use App\Services\DocumentNumberingService;
use App\Support\BillWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A Credit Note or a Debit Note keyed in against an issued Cash Bill or COD Invoice (client, 28 Dec 2026): the goods
 * were delivered and paid, nothing comes back, and many days later the price is argued down (Credit Note) or found to
 * be undercharged (Debit Note). The bill is older than 3 days, so it stays as it is and the note carries the
 * difference. Edit order cannot do this: it is closed once the goods are delivered.
 */
class AdjustIssuedBill
{
    public const TYPES = ['cash_bill', 'cod'];

    public function __construct(private DocumentNumberingService $numbering, private IssueCreditNote $creditNotes) {}

    /** The Cash Bills and COD Invoices a note may be issued against: issued, not a Debit Note, older than 3 days. */
    public static function bills(): Builder
    {
        return Invoice::query()
            ->whereIn('type', self::TYPES)
            ->whereNull('debit_of_invoice_id')
            ->whereNotIn('status', [InvoiceStatus::Cancelled->value, InvoiceStatus::Draft->value])
            ->where('created_at', '<', now()->subDays(BillWindow::DAYS));
    }

    /** @return array<int, string> bill id => "CB... · customer · RM" */
    public static function options(?string $search = null, int $limit = 30): array
    {
        return static::bills()
            ->with('customer:id,company_name')
            ->when(filled($search), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('number', 'like', '%'.trim((string) $search).'%')
                ->orWhereHas('customer', fn (Builder $c) => $c->where('company_name', 'like', '%'.trim((string) $search).'%'))))
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (Invoice $bill) => [$bill->id => static::label($bill)])
            ->all();
    }

    public static function label(Invoice $bill): string
    {
        return $bill->number.' · '.($bill->customer?->company_name ?? '—').' · RM '.number_format((float) $bill->total_amount, 2);
    }

    /** A Credit Note of $amount (tax included) against the bill. */
    public function credit(Invoice $bill, float $amount, string $reason, User $actor): CreditNote
    {
        $this->check($bill, $reason);
        $amount = round($amount, 2);
        $left = IssueCreditNote::creditable($bill);

        if ($amount < 0.01 || $amount > $left + 0.001) {
            throw new InvalidArgumentException('Enter an amount up to RM '.number_format($left, 2).', what is left of '.$bill->number.'.');
        }

        return DB::transaction(function () use ($bill, $amount, $reason, $actor): CreditNote {
            $tax = static::taxOf($bill, $amount);
            $note = CreditNote::query()->create([
                'number' => $this->numbering->next((int) $bill->source_branch_id, DocumentType::CreditNote),
                'company_id' => $bill->company_id,
                'source_branch_id' => $bill->source_branch_id,
                'customer_id' => $bill->customer_id,
                'invoice_id' => $bill->id,
                'consignment_note_id' => $bill->consignment_note_id,
                'credit_date' => now()->toDateString(),
                'reason' => trim($reason),
                'subtotal' => round($amount - $tax, 2),
                'tax_amount' => $tax,
                'total_amount' => $amount,
                'refund_amount' => 0,
                'created_by' => $actor->id,
            ]);

            // the bill had a valid e-invoice: the note goes to LHDN too, referring to it
            try {
                $this->creditNotes->submitEinvoice($note, $bill, $actor);
            } catch (\Throwable $e) {
                report($e);
            }

            IssueCreditNote::refreshInvoice($bill);
            activity()->performedOn($bill)->causedBy($actor)->log('Credit Note '.$note->number.' issued against '.$bill->number.': RM '.number_format($amount, 2).' · '.trim($reason));

            return $note->fresh();
        });
    }

    /** A Debit Note of $amount (tax included) that refers to the bill; it waits for its payment. */
    public function debit(Invoice $bill, float $amount, string $reason, User $actor): Invoice
    {
        $this->check($bill, $reason);
        $amount = round($amount, 2);

        if ($amount < 0.01) {
            throw new InvalidArgumentException('Enter the amount of the Debit Note.');
        }

        return DB::transaction(function () use ($bill, $amount, $reason, $actor): Invoice {
            $tax = static::taxOf($bill, $amount);
            $note = Invoice::query()->create([
                'number' => $this->numbering->next((int) $bill->source_branch_id, DocumentType::DebitNote),
                'company_id' => $bill->company_id,
                'source_branch_id' => $bill->source_branch_id,
                'customer_id' => $bill->customer_id,
                'quotation_id' => $bill->quotation_id,
                'debit_of_invoice_id' => $bill->id,
                'type' => $bill->type,
                'billing_month' => now()->format('Y-m'),
                'status' => InvoiceStatus::Outstanding->value,
                'subtotal' => round($amount - $tax, 2),
                'tax_amount' => $tax,
                'rounding_amount' => 0,
                'total_amount' => $amount,
                'invoice_date' => now()->toDateString(),
                'due_date' => now()->toDateString(),
            ]);
            $note->lines()->create([
                'description' => trim($reason).' · refer to '.$bill->documentLabel().' '.$bill->number,
                'amount' => round($amount - $tax, 2),
            ]);

            if ($bill->einvoiceSubmission?->status === 'valid') {
                try {
                    app(\App\Domains\Integration\Actions\SubmitEinvoice::class)->execute($note, $actor, 'auto', $bill->einvoiceSubmission->buyer_info);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            activity()->performedOn($bill)->causedBy($actor)->log('Debit Note '.$note->number.' issued against '.$bill->number.': RM '.number_format($amount, 2).' · '.trim($reason));

            return $note->fresh();
        });
    }

    private function check(Invoice $bill, string $reason): void
    {
        if (! in_array($bill->type, self::TYPES, true) || $bill->isDebitNote() || in_array($bill->status, [InvoiceStatus::Cancelled->value, InvoiceStatus::Draft->value], true)) {
            throw new InvalidArgumentException('Choose an issued Cash Bill or COD Invoice.');
        }

        if (! BillWindow::locked($bill)) {
            throw new InvalidArgumentException($bill->number.' was issued less than '.BillWindow::DAYS.' days ago: a note is for a bill older than that.');
        }

        if (trim($reason) === '') {
            throw new InvalidArgumentException('Enter the reason.');
        }
    }

    private static function taxOf(Invoice $bill, float $amount): float
    {
        return (float) $bill->total_amount > 0 ? round($amount * (float) $bill->tax_amount / (float) $bill->total_amount, 2) : 0.0;
    }
}
