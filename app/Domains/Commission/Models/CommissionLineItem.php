<?php

namespace App\Domains\Commission\Models;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionLineItem extends Model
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
        'commission_slip_id', 'delivery_order_id', 'consignment_note_id',
        'driver_id', 'lorry_id', 'amount', 'system_amount', 'split_percent', 'line_type',
        'is_eligible', 'is_hidden', 'hidden_reason', 'is_carry_forward', 'notes',
        // its order was voided (user, 10 Dec 2026): the line stays, shown grey
        'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'split_percent' => 'decimal:2',
            'is_eligible' => 'boolean',
            'is_hidden' => 'boolean',
            'is_carry_forward' => 'boolean',
            'voided_at' => 'datetime',
        ];
    }

    public function slip(): BelongsTo
    {
        return $this->belongsTo(CommissionSlip::class, 'commission_slip_id');
    }

    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class);
    }

    public function consignmentNote(): BelongsTo
    {
        return $this->belongsTo(ConsignmentNote::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function lorry(): BelongsTo
    {
        return $this->belongsTo(Lorry::class);
    }
}
