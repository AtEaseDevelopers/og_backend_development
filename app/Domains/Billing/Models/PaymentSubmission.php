<?php

namespace App\Domains\Billing\Models;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSubmissionStatus;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A payment attempt submitted by the customer (portal) or recorded at the counter,
 * linked to the order's Proforma. Attempts are never deleted; they are approved or
 * rejected with an audit trail (section F).
 */
class PaymentSubmission extends Model
{
    use BelongsToCompany;
    use LogsActivity;

    protected $fillable = [
        'company_id', 'branch_id', 'quotation_id', 'proforma_invoice_id', 'customer_id',
        'submitted_by', 'submitted_channel', 'amount', 'payment_date', 'method', 'bank_account',
        'reference', 'receipt_path', 'receipt_paths', 'status', 'rejection_reason',
        'level1_by', 'level1_at', 'level2_by', 'level2_at', 'payment_id', 'remarks', 'payment_group', 'invoice_id', 'source_payment_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'status' => PaymentSubmissionStatus::class,
            'method' => PaymentMethod::class,
            'level1_at' => 'datetime',
            'level2_at' => 'datetime',
            'receipt_paths' => 'array',
        ];
    }

    /**
     * Every uploaded file of this submission, first file first (receipt_path plus the extra files in receipt_paths).
     *
     * @return list<string>
     */
    public function files(): array
    {
        return collect([$this->receipt_path, ...((array) ($this->receipt_paths ?? []))])
            ->filter(fn ($path) => is_string($path) && $path !== '')
            ->unique()
            ->values()
            ->all();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    /** The invoice this record paid, when it is the payment of an invoice and not of an order (user, 10 Dec 2026). */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Every payment is a line of Payment Records (user, 10 Dec 2026): one recorded straight away - against an
     * invoice, a CSN at the counter, a driver's COD collection - gets its record here, approved as recorded (it has
     * its receipt already). No order on the record (`quotation_id` empty): the order's own payment flow is not
     * touched; what it paid is read from the payment (invoice, CSN, order).
     */
    public static function forPayment(Payment $payment, ?User $actor = null, array $data = [], ?string $group = null): self
    {
        $record = static::query()->create([
            'company_id' => $payment->company_id,
            'branch_id' => $payment->source_branch_id,
            'quotation_id' => null,
            'invoice_id' => $payment->invoice_id,
            'customer_id' => $payment->customer_id,
            'submitted_by' => $actor?->id ?? $payment->received_by,
            'submitted_channel' => $payment->driver_id && $payment->method === 'cod' ? 'driver' : 'counter',
            'amount' => $payment->amount,
            'payment_date' => $data['payment_date'] ?? ($payment->created_at ?? now())->toDateString(),
            'method' => $payment->method,
            'bank_account' => $data['bank_account'] ?? null,
            'reference' => $payment->reference,
            'remarks' => $payment->remarks,
            'payment_group' => filled($group) ? $group.'-'.$payment->customer_id : null,
            'status' => PaymentSubmissionStatus::Approved,
            'level2_by' => $actor?->id ?? $payment->received_by,
            'level2_at' => $payment->created_at ?? now(),
            'payment_id' => $payment->id,
        ]);

        // the payment keeps no link to it (payment_submission_id stays empty): the order page lists such a
        // payment as recorded directly, as before
        return $record;
    }

    /** What the record paid, as one number: the invoice, else the order, else the payment's CSN or order. */
    public function documentNumber(): ?string
    {
        return $this->invoice?->number
            ?? $this->quotation?->orderNumber()
            ?? $this->payment?->consignmentNote?->number
            ?? $this->payment?->quotation?->orderNumber();
    }

    public function proformaInvoice(): BelongsTo
    {
        return $this->belongsTo(ProformaInvoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function level1Approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'level1_by');
    }

    public function level2Approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'level2_by');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * Extra money of a voided order used on this order (user, 15 Dec 2026): the payment that money came from. Such
     * a record has no payment number and no line of its own in Payment Records: its order is listed on the line of
     * the payment the money came from.
     */
    public function sourcePayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'source_payment_id');
    }

    /**
     * The records of other orders paid with money of this payment (extra money of a voided order).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, self>
     */
    public function paidFromThis(): \Illuminate\Database\Eloquent\Collection
    {
        $payments = $this->groupMembers()->pluck('payment_id')->filter();

        return $payments->isEmpty()
            ? $this->newCollection()
            : static::query()->whereIn('source_payment_id', $payments)->where('status', PaymentSubmissionStatus::Approved)->orderBy('id')->get();
    }

    public function method(): ?PaymentMethod
    {
        return $this->method instanceof PaymentMethod ? $this->method : PaymentMethod::tryFrom((string) $this->method);
    }

    /**
     * No second approver (user, 27 Oct 2026): a payment recorded with its slip is approved at once and the order moves
     * on (before, Cash / Pay-at-Counter needed a verify by one user and an approve by another).
     */
    public function requiresTwoApprovals(): bool
    {
        return false;
    }

    /**
     * The records of the one payment this record is part of (user, 10 Dec 2026: several orders of a customer paid
     * together are one payment): itself alone when it was paid on its own.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, self>
     */
    public function groupMembers(): \Illuminate\Database\Eloquent\Collection
    {
        return blank($this->payment_group)
            ? $this->newCollection([$this])
            : static::query()->where('payment_group', $this->payment_group)->orderBy('id')->get();
    }

    public function isOpen(): bool
    {
        return $this->status instanceof PaymentSubmissionStatus && $this->status->isOpen();
    }
}
