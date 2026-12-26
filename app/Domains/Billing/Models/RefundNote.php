<?php

namespace App\Domains\Billing\Models;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Models\Quotation;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Refund Note, created by hand on Billing -> Refund Notes (user, 10 Dec 2026). Synchronised to
 * AutoCount once completed (queued with the applicable EOD in a later phase).
 */
class RefundNote extends Model
{
    use \App\Models\Concerns\GuardedByPeriodLock;

    /** Settings > Period Lock: the lock this document is under. */
    public function periodLockDocument(): ?string
    {
        return 'refund_note';
    }

    /** The date now and the date before a change. */
    public function periodLockDates(): array
    {
        return [$this->created_at ?? now()];
    }

    use BelongsToCompany;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'number', 'company_id', 'source_branch_id', 'customer_id', 'quotation_id', 'invoice_id',
        'payment_id', 'amount', 'bank_account', 'knock_off_invoice_number', 'remarks', 'status',
        'autocount_sync_status', 'completed_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'completed_at' => 'datetime',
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

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The CSNs of the note's order. @return \Illuminate\Support\Collection<int, \App\Domains\Consignment\Models\ConsignmentNote> */
    public function consignmentNotes(): \Illuminate\Support\Collection
    {
        return $this->quotation_id
            ? \App\Domains\Consignment\Models\ConsignmentNote::query()->where('quotation_id', $this->quotation_id)->orderBy('id')->get(['id', 'number', 'quotation_id'])
            : collect();
    }

    /**
     * The Goods Return Slips of the note's order (user, 19 Dec 2026: the slip made on Void order goes with the Refund
     * Note - shown on its page and printed on its PDF).
     *
     * @return \Illuminate\Support\Collection<int, GoodsReturnSlip>
     */
    public function goodsReturnSlips(): \Illuminate\Support\Collection
    {
        $csnIds = $this->consignmentNotes()->pluck('id');

        return $csnIds->isEmpty()
            ? collect()
            : GoodsReturnSlip::query()->with('consignmentNote:id,number')->whereIn('consignment_note_id', $csnIds)->orderBy('id')->get();
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }
}
