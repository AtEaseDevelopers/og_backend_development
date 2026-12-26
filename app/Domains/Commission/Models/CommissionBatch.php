<?php

namespace App\Domains\Commission\Models;

use App\Models\Concerns\BelongsToCompany;

use App\Domains\MasterData\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CommissionBatch extends Model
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
        return [filled($this->month) ? $this->month.'-01' : null, filled($this->getOriginal('month')) ? $this->getOriginal('month').'-01' : null];
    }

    use BelongsToCompany;

    protected $fillable = [
        'number', 'company_id', 'source_branch_id', 'month', 'cutoff_date', 'status',
        'confirmed_by', 'confirmed_at', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'cutoff_date' => 'date',
            'confirmed_at' => 'datetime',
        ];
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function slips(): HasMany
    {
        return $this->hasMany(CommissionSlip::class);
    }

    /** The returned CSNs taken into this batch (returned on or before its cutoff date). */
    public function csns(): HasMany
    {
        return $this->hasMany(CommissionBatchCsn::class);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }
}
