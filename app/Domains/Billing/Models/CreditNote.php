<?php

namespace App\Domains\Billing\Models;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Credit Note against an invoice (client, 6 Dec 2026: goods returned and the amount changes). The invoice keeps its
 * figure; its balance and the customer's statement go down by the note. When the invoice had an e-invoice, the note
 * goes to LHDN as a credit note e-invoice that refers to it. Money paid back is a Refund Note (refund_note_id).
 */
class CreditNote extends Model
{
    use \App\Models\Concerns\GuardedByPeriodLock;

    /** Settings > Period Lock: the lock this document is under. */
    public function periodLockDocument(): ?string
    {
        return 'credit_note';
    }

    /** The date now and the date before a change. */
    public function periodLockDates(): array
    {
        return [$this->credit_date ?? $this->created_at ?? now(), $this->getOriginal('credit_date')];
    }

    use BelongsToCompany;

    protected $fillable = [
        'number', 'company_id', 'source_branch_id', 'customer_id', 'invoice_id', 'other_invoice_id', 'consignment_note_id',
        'goods_return_slip_id', 'credit_date', 'reason', 'subtotal', 'tax_amount', 'total_amount', 'refund_amount',
        'refund_note_id', 'einvoice_status', 'einvoice_uuid', 'einvoice_submitted_at', 'einvoice_response', 'created_by',
        'autocount_sync_status', 'autocount_doc_no',
    ];

    protected function casts(): array
    {
        return [
            'credit_date' => 'date',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'einvoice_submitted_at' => 'datetime',
            'einvoice_response' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function consignmentNote(): BelongsTo
    {
        return $this->belongsTo(ConsignmentNote::class);
    }

    public function goodsReturnSlip(): BelongsTo
    {
        return $this->belongsTo(GoodsReturnSlip::class);
    }

    public function refundNote(): BelongsTo
    {
        return $this->belongsTo(RefundNote::class);
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function einvoiceLabel(): string
    {
        return match ($this->einvoice_status) {
            'valid' => 'Sent to LHDN',
            'failed' => 'LHDN failed',
            default => 'Not needed',
        };
    }
}
