<?php

namespace App\Domains\Billing\Models;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The COD money one lorry handed in (client, via user 19 Dec 2026): the CSNs scanned for it, what they should bring,
 * what was received, and the Payment Voucher of a shortage.
 */
class CodHandIn extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'session_code', 'company_id', 'source_branch_id', 'lorry_id', 'lorry_no', 'lorry_company', 'driver_id',
        'csn_count', 'expected_amount', 'received_amount', 'method', 'shortage_amount', 'payment_voucher_id', 'received_by', 'remarks',
    ];

    /** How the lorry's money was handed in (client's Daily COD Closing Report, 22 Dec 2026). */
    public const METHODS = ['cash' => 'Cash', 'bank_in' => 'Bank in'];

    public function methodLabel(): string
    {
        return self::METHODS[$this->method] ?? self::METHODS['cash'];
    }

    protected function casts(): array
    {
        return ['expected_amount' => 'decimal:2', 'received_amount' => 'decimal:2', 'shortage_amount' => 'decimal:2'];
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function lorry(): BelongsTo
    {
        return $this->belongsTo(Lorry::class)->withoutGlobalScopes();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withoutGlobalScopes();
    }

    public function paymentVoucher(): BelongsTo
    {
        return $this->belongsTo(PaymentVoucher::class)->withoutGlobalScopes();
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** The COD collections (one a CSN) handed in with this lorry. */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
