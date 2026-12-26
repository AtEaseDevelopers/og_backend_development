<?php

namespace App\Domains\Commission\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionAdjustment extends Model
{
    use \App\Models\Concerns\GuardedByPeriodLock;

    /** Settings > Period Lock: the lock this document is under. */
    public function periodLockDocument(): ?string
    {
        return 'commission';
    }

    /** The date now and the date before a change. */
    public function periodLockDates(): array
    {
        return [filled($month = $this->slip?->batch?->month) ? $month.'-01' : null];
    }

    public function periodLockCompanyId(): ?int
    {
        return ((int) $this->slip?->company_id) ?: null;
    }

    protected $fillable = [
        'commission_slip_id', 'amount', 'reason', 'adjusted_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function slip(): BelongsTo
    {
        return $this->belongsTo(CommissionSlip::class, 'commission_slip_id');
    }

    public function adjustedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }
}
