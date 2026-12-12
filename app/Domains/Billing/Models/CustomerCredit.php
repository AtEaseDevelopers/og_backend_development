<?php

namespace App\Domains\Billing\Models;

use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Models\Quotation;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The customer's extra money (user, 12 Dec 2026): an order voided without a Credit Note keeps what was paid for it
 * with the company. A new order of the customer can be paid with it (Create order, a tick box) for 3 days; then - or
 * as soon as any of it is used - the Credit Note for the voided order's CSNs is made (App\Domains\Billing\Actions\
 * SettleVoidCredit). A row with amount 0 (nothing was paid) only waits for its Credit Note.
 */
class CustomerCredit extends Model
{
    use BelongsToCompany;

    public const OPEN = 'open';

    public const USED = 'used';

    public const CLOSED = 'closed';

    /**
     * Days the money can pay a new order before the Credit Note is made by itself. Null = no limit: the 3 days rule is
     * off until the client clarifies it (user, 12 Dec 2026) - the money stays until it is used. Set 3 to turn it on.
     */
    public const DAYS = null;

    protected $fillable = [
        'company_id', 'source_branch_id', 'customer_id', 'quotation_id', 'amount', 'used_amount',
        'expires_at', 'credit_note_made_at', 'status', 'reason', 'created_by',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'used_amount' => 'decimal:2', 'expires_at' => 'datetime', 'credit_note_made_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class)->withoutGlobalScopes();
    }

    public function balance(): float
    {
        return round(max(0, (float) $this->amount - (float) $this->used_amount), 2);
    }

    /** The rows whose money can still pay a new order. */
    public function scopeUsable(Builder $query): void
    {
        $query->where('status', self::OPEN)->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->whereColumn('used_amount', '<', 'amount');
    }

    /** The customer's extra money that can pay a new order now. */
    public static function availableFor(?int $customerId): float
    {
        if (! $customerId) {
            return 0.0;
        }

        return round((float) static::query()->withoutGlobalScopes()->where('customer_id', $customerId)->usable()
            ->get()->sum(fn (self $credit) => $credit->balance()), 2);
    }
}
