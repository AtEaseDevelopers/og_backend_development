<?php

namespace App\Domains\Billing\Models;

use App\Domains\MasterData\Models\Driver;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Advance (user, 12 Dec 2026): a record only - the money a driver took in advance from the company, when, how it was
 * paid out and how much was paid back. Nothing else in the system reads it.
 */
class DriverAdvance extends Model
{
    use BelongsToCompany;

    public const PAID_BY = ['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque'];

    protected $fillable = [
        'company_id', 'source_branch_id', 'advance_date', 'driver_id', 'driver_name', 'amount', 'repaid_amount',
        'paid_by', 'reference', 'reason', 'remarks', 'created_by',
    ];

    protected function casts(): array
    {
        return ['advance_date' => 'date', 'amount' => 'decimal:2', 'repaid_amount' => 'decimal:2'];
    }

    /** What is still owed. */
    public function balance(): float
    {
        return round(max(0, (float) $this->amount - (float) $this->repaid_amount), 2);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
