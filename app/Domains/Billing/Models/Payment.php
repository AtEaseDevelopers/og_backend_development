<?php

namespace App\Domains\Billing\Models;

use App\Models\Concerns\BelongsToCompany;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'source_branch_id', 'customer_id', 'consignment_note_id', 'invoice_id',
        'delivery_order_id', 'driver_id', 'method', 'amount', 'expected_amount',
        'shortage_amount', 'reference', 'status', 'reconciliation_status',
        'slip_path', 'slip_paths', 'remarks', 'received_by',
        'quotation_id', 'payment_submission_id', 'approved_by', 'approved_at',
        // the lorry's COD hand-in it was verified with (19 Dec 2026)
        'cod_hand_in_id',
    ];

    /**
     * The payment's own line of Payment Records follows it (user, 10 Dec 2026): its amount and method when the
     * payment is corrected or a COD collection is verified, cancelled when the payment is.
     */
    protected static function booted(): void
    {
        static::updated(function (Payment $payment): void {
            if (! $payment->wasChanged(['amount', 'method', 'status', 'reference'])) {
                return;
            }

            PaymentSubmission::query()->where('payment_id', $payment->id)->whereNull('quotation_id')->get()
                ->each(fn (PaymentSubmission $record) => $record->update([
                    'amount' => $payment->amount,
                    'method' => $payment->method,
                    'reference' => $payment->reference,
                    'status' => $payment->status === 'cancelled' ? \App\Enums\PaymentSubmissionStatus::Cancelled : $record->status,
                ]));
        });
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Quotation\Models\Quotation::class);
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(PaymentSubmission::class, 'payment_submission_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Cash Bill issued for this payment (cash orders). */
    public function cashBill(): HasOne
    {
        return $this->hasOne(Invoice::class, 'payment_id');
    }

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'amount' => 'decimal:2',
            'expected_amount' => 'decimal:2',
            'shortage_amount' => 'decimal:2',
            'slip_paths' => 'array',
        ];
    }

    /**
     * Every uploaded file of this payment, first file first (slip_path plus the extra files in slip_paths).
     *
     * @return list<string>
     */
    public function files(): array
    {
        return collect([$this->slip_path, ...((array) ($this->slip_paths ?? []))])
            ->filter(fn ($path) => is_string($path) && $path !== '')
            ->unique()
            ->values()
            ->all();
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function consignmentNote(): BelongsTo
    {
        return $this->belongsTo(ConsignmentNote::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }
}
