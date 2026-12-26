<?php

namespace App\Domains\Billing\Models;

use App\Models\Concerns\BelongsToCompany;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Integration\Models\EinvoiceSubmission;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Invoice extends Model
{
    use \App\Models\Concerns\GuardedByPeriodLock;

    /** Settings > Period Lock: the lock this document is under. */
    public function periodLockDocument(): ?string
    {
        return $this->debit_of_invoice_id ? 'debit_note' : null;
    }

    /** The date now and the date before a change. */
    public function periodLockDates(): array
    {
        return [$this->invoice_date ?? $this->created_at ?? now(), $this->getOriginal('invoice_date')];
    }

    use BelongsToCompany;

    protected $fillable = [
        'number', 'company_id', 'source_branch_id', 'customer_id', 'consignment_note_id', 'type',
        'billing_month', 'status', 'subtotal', 'tax_amount', 'rounding_amount',
        'total_amount', 'invoice_date', 'due_date', 'autocount_sync_status', 'autocount_doc_no',
        'quotation_id', 'proforma_invoice_id', 'payment_id', 'sent_at', 'debit_of_invoice_id',
    ];

    /** The record the invoice was issued from; an order's invoice bills every record of quotations(). */
    public function quotation(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Quotation\Models\Quotation::class);
    }

    /**
     * Every order record this invoice bills (client, 11 Nov 2026: 1 Order → 2 CSNs → 1 Invoice): the records of one
     * order share their invoice. An invoice saved with a quotation_id belongs to that record automatically.
     */
    public function quotations(): BelongsToMany
    {
        return $this->belongsToMany(\App\Domains\Quotation\Models\Quotation::class, 'invoice_quotation');
    }

    protected static function booted(): void
    {
        static::saved(function (Invoice $invoice): void {
            if ($invoice->quotation_id && ($invoice->wasRecentlyCreated || $invoice->wasChanged('quotation_id'))) {
                $invoice->quotations()->syncWithoutDetaching([$invoice->quotation_id]);
            }
        });
    }

    public function proformaInvoice(): BelongsTo
    {
        return $this->belongsTo(ProformaInvoice::class);
    }

    /** The cash payment this Cash Bill was issued for (one Cash Bill per cash transaction). */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** A Debit Note: a bill for the difference, referring to the Cash Bill that stays as it is (client, 17 Dec 2026). */
    public function isDebitNote(): bool
    {
        return $this->debit_of_invoice_id !== null;
    }

    public function debitOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'debit_of_invoice_id');
    }

    public function isCashBill(): bool
    {
        return $this->type === 'cash_bill';
    }

    /**
     * How this invoice maps into AutoCount: a Cash Bill becomes a Cash Sale, everything else (COD, Term, Forfeit,
     * Additional, Debit Note) becomes a Sales Invoice. The AutoCount plugin reads this to pick which document to make.
     */
    public function autoCountDocType(): string
    {
        if ($this->isDebitNote()) {
            return 'debit_note';
        }

        return $this->isCashBill() ? 'cash_sale' : 'sales_invoice';
    }

    /**
     * Whether the AutoCount document can be created as a draft. A Cash Sale always posts; a Sales Invoice or Debit Note
     * can be draft (only when the book's Approval Workflow is on), so a Cash Bill never syncs as draft.
     */
    public function autoCountDraft(): bool
    {
        return $this->autoCountDocType() !== 'cash_sale';
    }

    /**
     * The document's name by payment type (user, 11 Nov 2026), one layout for all three: Invoice (Credit / Term,
     * issued once a month), COD Invoice (COD, once the driver collects the payment), Cash Bill (Cash, once the
     * counter receives the payment).
     */
    public function documentLabel(): string
    {
        if ($this->isDebitNote()) {
            return 'Debit Note';
        }

        return match ($this->type) {
            'cash_bill' => 'Cash Bill',
            'cod' => 'COD Invoice',
            default => 'Invoice',
        };
    }

    /** The payment type printed beside the title: CASH, COD or TERM (it read CREDIT / TERM until 12 Dec 2026, user). */
    public function paymentLabel(): string
    {
        return match ($this->type) {
            'cash_bill' => 'CASH',
            'cod' => 'COD',
            default => 'TERM',
        };
    }

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'rounding_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'invoice_date' => 'date',
            'due_date' => 'date',
        ];
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    public function consignmentNote(): BelongsTo
    {
        return $this->belongsTo(ConsignmentNote::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** The Credit Notes issued against this invoice (client, 6 Dec 2026: goods returned). */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    /** What the Credit Notes take off this invoice: its balance is the total less this and less the payments. */
    public function creditedAmount(): float
    {
        return round((float) ($this->relationLoaded('creditNotes') ? $this->creditNotes->sum('total_amount') : $this->creditNotes()->sum('total_amount')), 2);
    }

    public function einvoiceSubmission(): HasOne
    {
        return $this->hasOne(EinvoiceSubmission::class);
    }
}
