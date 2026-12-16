<?php

namespace App\Domains\Quotation\Models;

use App\Models\Concerns\BelongsToCompany;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Billing\Models\ProformaInvoice;
use App\Domains\Billing\Models\RefundNote;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Notification\Models\NotificationLog;
use App\Enums\BillingStatus;
use App\Enums\OrderType;
use App\Enums\PaymentSubmissionStatus;
use App\Enums\QuotationStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Quotation extends Model
{
    use BelongsToCompany;

    use LogsActivity;

    protected $fillable = [
        'number', 'company_id', 'branch_id', 'customer_id', 'consignor_name', 'salesperson_id', 'portal_enquiry_id',
        'status', 'valid_until', 'title', 'is_active', 'quoted_at', 'expected_delivery_date', 'pickup_date', 'lorry_id', 'transfer_code_id', 'csn_assignments',
        'from_location_id', 'to_location_id',
        'consignor_brn', 'pickup_location', 'consignee_name', 'consignee_brn',
        'consignee_address', 'drop_off_location', 'customer_address',
        // consignor picked up or brought to a store (service_type + store_id; store_branch_id = the store's branch);
        // person in charge per side
        'store_branch_id', 'store_id', 'consignee_store_id', 'consignor_pic_name', 'consignor_pic_phone', 'consignee_pic_name', 'consignee_pic_phone',
        // the customer's person in charge (attention) and contact number
        'attention', 'customer_pic_phone', 'customer_fax', 'customer_phone_alt', 'issued_by_name', 'terms_of_payment',
        'pricing_source', 'subtotal', 'tax_amount', 'rounding_amount',
        'total_amount', 'notes', 'admin_notes', 'stops', 'rejection_reason', 'sent_at', 'confirmed_at',
        'converted_at', 'created_by',
        // order-flow (sections A–G)
        'version', 'root_quotation_id', 'revision_of_id', 'accepted_version',
        'confirmation_channel', 'confirmed_by_name', 'consent_evidence',
        'order_type', 'service_type', 'payment_method', 'customer_do_number', 'sa_location_id', 'salesperson_locked',
        // a Store order's goods confirmed at the store (Ready for CSN)
        'item_received_at', 'item_received_by',
        'pricing_override_reason', 'price_overrides',
        // photos per product: {product name: [{path, name, mime, …}]}
        'attachments', 'item_attachments', 'destination_types', 'pricing_reconfirmation_required',
        'rejection_category', 'pending_review_since', 'closed_at', 'closed_reason',
        // voided (user, 10 Dec 2026): VoidOrder
        'voided_at', 'voided_by', 'void_reason',
        'cod_blocked', 'cod_block_reason', 'cod_blocked_by', 'cod_blocked_at',
        'released_at', 'released_by', 'release_reason', 'release_outstanding',
        'billing_status', 'billing_error', 'billed_at', 'paid_amount',
        'locked_by', 'locked_at', 'lock_heartbeat_at',
    ];

    protected static function booted(): void
    {
        // the pickup date (client, 18 Nov 2026): the date the customer gave on the portal, else the order date
        // (client, 27 Nov 2026; was the day after); staff can change it on the order page, and the record's CSNs follow it
        static::creating(function (self $order): void {
            if (blank($order->pickup_date)) {
                $enquiry = $order->portal_enquiry_id ? PortalEnquiry::query()->withoutGlobalScopes()->find($order->portal_enquiry_id) : null;
                $order->pickup_date = $enquiry?->pickupDate()?->toDateString()
                    ?? ($enquiry?->created_at ?? now())->toDateString();
            }
        });

        // a Cash / COD record's total is rounded to 10 sen (client, 9 Dec 2026); a Term record's is not
        static::saving(fn (self $order) => \App\Support\CashRounding::apply($order, $order->exists ? $order->created_at : null));

        static::updated(function (self $order): void {
            if ($order->wasChanged('pickup_date') && $order->pickup_date) {
                \App\Domains\Consignment\Models\ConsignmentNote::query()->withoutGlobalScopes()
                    ->where('quotation_id', $order->id)->update(['pickup_date' => $order->pickup_date->toDateString()]);
            }
        });

        // the consignor / consignee addresses keyed on the order are kept in Master Data → Consignor / Consignee
        // (user, 16 Nov 2026), so a company with several addresses is offered once per address next time
        static::saved(function (self $order): void {
            if ($order->wasRecentlyCreated || $order->wasChanged(['consignor_name', 'pickup_location', 'consignee_name', 'drop_off_location', 'consignee_address', 'stops'])) {
                \App\Domains\MasterData\Models\ConsignorConsignee::rememberFromOrder($order);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => QuotationStatus::class,
            'csn_assignments' => 'array',
            'order_type' => OrderType::class,
            'service_type' => \App\Enums\ServiceType::class,
            'item_received_at' => 'datetime',
            'stops' => 'array',
            'price_overrides' => 'array',
            'billing_status' => BillingStatus::class,
            'attachments' => 'array',
            'item_attachments' => 'array',
            'destination_types' => 'array',
            'salesperson_locked' => 'boolean',
            'pricing_reconfirmation_required' => 'boolean',
            'cod_blocked' => 'boolean',
            'paid_amount' => 'decimal:2',
            'release_outstanding' => 'decimal:2',
            'pending_review_since' => 'datetime',
            'closed_at' => 'datetime',
            'voided_at' => 'datetime',
            'cod_blocked_at' => 'datetime',
            'released_at' => 'datetime',
            'billed_at' => 'datetime',
            'locked_at' => 'datetime',
            'lock_heartbeat_at' => 'datetime',
            'valid_until' => 'date',
            'quoted_at' => 'date',
            'pickup_date' => 'date',
            'is_active' => 'boolean',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'rounding_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'sent_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'converted_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\MasterData\Models\Location::class, 'from_location_id')->withTrashed();
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\MasterData\Models\Location::class, 'to_location_id')->withTrashed();
    }

    /** The branch of the store the consignor brings the goods to (older Store records: the store itself). */
    public function storeBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'store_branch_id');
    }

    /** The store (Master Data → Stores) the consignor brings the goods to, when service_type is Store. */
    public function store(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\MasterData\Models\Store::class);
    }

    /** The store (a branch) the goods go to for the customer to collect (consignee \"Store\", user 27 Oct 2026). */
    public function consigneeStore(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\MasterData\Models\Store::class, 'consignee_store_id');
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function destinations(): HasMany
    {
        return $this->hasMany(QuotationDestination::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(QuotationLine::class);
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(QuotationStatusLog::class);
    }

    public function consignmentNotes(): HasMany
    {
        return $this->hasMany(ConsignmentNote::class);
    }

    /** The lorry chosen when the order was keyed in (client, 23 Nov 2026): its CSN goes on it when created. */
    public function lorry(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\MasterData\Models\Lorry::class);
    }

    public function portalEnquiry(): BelongsTo
    {
        return $this->belongsTo(PortalEnquiry::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Order-flow relations (sections A–G)
    |--------------------------------------------------------------------------
    */

    public function saLocation(): BelongsTo
    {
        return $this->belongsTo(SaLocation::class);
    }

    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_quotation_id');
    }

    public function revisionOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revision_of_id');
    }

    /** Every version sharing this quotation's root, oldest first. */
    public function versions(): HasMany
    {
        return $this->hasMany(self::class, 'root_quotation_id', 'root_quotation_id')->orderBy('version');
    }

    public function newerVersion(): HasOne
    {
        return $this->hasOne(self::class, 'revision_of_id');
    }

    public function proformaInvoice(): HasOne
    {
        return $this->hasOne(ProformaInvoice::class)->latestOfMany();
    }

    /**
     * The invoices that bill this record. The records of one order share their invoice (client, 11 Nov 2026:
     * 1 Order → 2 CSNs → 1 Invoice), so an invoice can belong to several records (invoice_quotation).
     */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_quotation');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function paymentSubmissions(): HasMany
    {
        return $this->hasMany(PaymentSubmission::class);
    }

    public function onlinePayments(): HasMany
    {
        return $this->hasMany(\App\Domains\Billing\Models\OnlinePayment::class);
    }

    public function creditApprovalRequests(): HasMany
    {
        return $this->hasMany(CreditApprovalRequest::class);
    }

    public function refundNotes(): HasMany
    {
        return $this->hasMany(RefundNote::class);
    }

    public function notificationLogs(): MorphMany
    {
        return $this->morphMany(NotificationLog::class, 'notifiable');
    }

    public function codBlocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cod_blocked_by');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** The order number shared by every record created from the same enquiry / admin entry. */
    public function orderNumber(): string
    {
        return $this->portalEnquiry?->order_number ?: $this->number;
    }

    public function rootId(): int
    {
        return (int) ($this->root_quotation_id ?? $this->id);
    }

    /** Only the latest issued version of an order may be accepted (flowchart step 7). */
    public function isLatestVersion(): bool
    {
        return ! self::query()->where('revision_of_id', $this->id)->exists();
    }

    public function orderType(): ?OrderType
    {
        return $this->order_type instanceof OrderType ? $this->order_type : OrderType::tryFrom((string) $this->order_type);
    }

    /**
     * Payment terms this record can have: those of its customer's type (Customer::allowedOrderTypes - Credit: Credit /
     * Term, COD, Cash; COD: COD, Cash; Cash: Cash) and the one it has now, until the customer confirms or a payment
     * is recorded; after that the payment term is fixed.
     *
     * @return list<OrderType>
     */
    public function allowedOrderTypes(): array
    {
        $current = $this->orderType();

        if ($current && $this->paymentTermLocked()) {
            return [$current];
        }

        // no customer on the record (an older one): Cash or COD, as before
        $allowed = $this->customer ? $this->customer->allowedOrderTypes() : [OrderType::Cash, OrderType::Cod];

        return array_values(array_filter(
            OrderType::cases(),
            fn (OrderType $type) => $type === $current || in_array($type, $allowed, true),
        ));
    }

    /** The payment term is fixed once the customer has confirmed or any payment has been recorded for the record. */
    public function paymentTermLocked(): bool
    {
        if ($this->status instanceof QuotationStatus && $this->status->isConfirmedOrLater()) {
            return true;
        }

        return (float) $this->paid_amount > 0
            || $this->payments()->exists()
            || $this->paymentSubmissions()->whereNotIn('status', [PaymentSubmissionStatus::Rejected->value, PaymentSubmissionStatus::Cancelled->value])->exists();
    }

    public function canChangeOrderTypeTo(OrderType $to): bool
    {
        return in_array($to, $this->allowedOrderTypes(), true);
    }

    public function billingStatus(): BillingStatus
    {
        return $this->billing_status instanceof BillingStatus
            ? $this->billing_status
            : (BillingStatus::tryFrom((string) $this->billing_status) ?? BillingStatus::NotStarted);
    }

    public function outstandingAmount(): float
    {
        return max(0, round((float) $this->total_amount - (float) $this->paid_amount, 2));
    }

    public function isFullyPaid(): bool
    {
        return (float) $this->total_amount > 0 && (float) $this->paid_amount + 0.005 >= (float) $this->total_amount;
    }

    public function isReleased(): bool
    {
        return $this->released_at !== null;
    }

    /** True when the confirmed version can no longer be edited without a new version. */
    public function isLocked(): bool
    {
        return $this->status instanceof QuotationStatus
            ? ($this->status->isConfirmedOrLater() || $this->status === QuotationStatus::Superseded)
            : false;
    }

    /** Section F/G gate: may this order proceed to Invoice / Cash Bill and CSN? */
    public function isEligibleForBilling(): bool
    {
        if ($this->status !== QuotationStatus::Confirmed) {
            return false;
        }

        return match ($this->orderType()) {
            OrderType::Cash => $this->isFullyPaid() || $this->isReleased(),
            OrderType::Cod => ! $this->cod_blocked,
            OrderType::Term => $this->isReleased(),
            default => $this->isFullyPaid() || $this->isReleased(),
        };
    }

    /** Human reason why billing cannot run yet (null when eligible). */
    public function billingBlockReason(): ?string
    {
        if ($this->status !== QuotationStatus::Confirmed) {
            return 'Order is not confirmed yet.';
        }

        return match ($this->orderType()) {
            OrderType::Cash => $this->isFullyPaid() || $this->isReleased()
                ? null
                : 'Cash order requires full payment (or an authorised Admin release).',
            OrderType::Cod => $this->cod_blocked ? 'COD order is blocked by Admin.' : null,
            OrderType::Term => $this->isReleased() ? null : 'Credit / Term order requires an Admin release.',
            default => $this->isFullyPaid() || $this->isReleased() ? null : 'Order type is not set.',
        };
    }

    /**
     * A Store order (the customer brings the goods to the store, user 21 Oct 2026) whose goods are not confirmed at
     * the store yet: its CSN waits for "Ready for CSN".
     */
    public function awaitsItem(): bool
    {
        return $this->service_type === \App\Enums\ServiceType::Store && $this->item_received_at === null;
    }

    /** Paid / released and billed, but its CSN waits for the goods at the store (Pending item). */
    public function isBilledAwaitingItem(): bool
    {
        return $this->awaitsItem()
            && $this->status === \App\Enums\QuotationStatus::Confirmed
            && $this->billingStatus() === \App\Enums\BillingStatus::Generated
            && ! $this->consignmentNotes()->exists();
    }

    /**
     * The amount before tax (user, 2 Dec 2026): what the system's lists show and what the commission is worked from.
     * The total with its tax is for the documents and for what the customer pays.
     */
    public function amountBeforeTax(): float
    {
        return max(0.0, round((float) $this->total_amount - (float) $this->tax_amount, 2));
    }
}
