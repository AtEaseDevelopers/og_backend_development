<?php

namespace App\Domains\Billing\Models;

use App\Models\Concerns\BelongsToCompany;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Driver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentVoucher extends Model
{
    use \App\Models\Concerns\GuardedByPeriodLock;

    /** Settings > Period Lock: the lock this document is under. */
    public function periodLockDocument(): ?string
    {
        return 'payment_voucher';
    }

    /** The date now and the date before a change. */
    public function periodLockDates(): array
    {
        return [$this->voucher_date ?? $this->created_at ?? now(), $this->getOriginal('voucher_date')];
    }

    use BelongsToCompany;

    protected $fillable = [
        'number', 'company_id', 'source_branch_id', 'driver_id', 'amount',
        'reason', 'status', 'autocount_sync_status',
        // the COD collection it came from: what should have been handed over and what was (user, 10 Dec 2026)
        'payment_id', 'expected_amount', 'received_amount',
        // of a lorry's COD hand-in, or made by hand (client, via user 19 Dec 2026)
        'cod_hand_in_id', 'pay_to', 'voucher_date', 'remarks', 'created_by',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'expected_amount' => 'decimal:2', 'received_amount' => 'decimal:2', 'voucher_date' => 'date'];
    }

    public function codHandIn(): BelongsTo
    {
        return $this->belongsTo(CodHandIn::class);
    }

    /** Who the voucher is for: the driver, else the name keyed in on a voucher made by hand. */
    public function payeeName(): ?string
    {
        return $this->driver?->name ?: ($this->pay_to ?: null);
    }

    /** The voucher's date: the one keyed in, else the day it was made. */
    public function dateShown(): ?\Illuminate\Support\Carbon
    {
        return $this->voucher_date ?? $this->created_at;
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function employeeLoan(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(EmployeeLoan::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
