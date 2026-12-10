<?php

namespace App\Domains\Billing\Models;

use App\Domains\MasterData\Models\Driver;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Employee loan (client's Payment & Receipts module, via user 10 Dec 2026): a record only - who owes the company how
 * much and how much was paid back. A driver's COD shortage can be put here from its Payment Voucher.
 */
class EmployeeLoan extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'source_branch_id', 'loan_date', 'driver_id', 'employee_name', 'amount', 'repaid_amount',
        'reason', 'remarks', 'payment_voucher_id', 'created_by',
    ];

    protected function casts(): array
    {
        return ['loan_date' => 'date', 'amount' => 'decimal:2', 'repaid_amount' => 'decimal:2'];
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

    public function paymentVoucher(): BelongsTo
    {
        return $this->belongsTo(PaymentVoucher::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
