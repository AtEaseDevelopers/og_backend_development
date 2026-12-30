<?php

namespace App\Domains\Consignment\Models;

use App\Support\CurrentCompany;
use App\Models\Concerns\BelongsToCompany;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\ProformaInvoice;
use App\Domains\Delivery\Models\MissingCsnLog;
use App\Domains\Delivery\Models\ReturnedCsn;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\Subsheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Models\Quotation;
use App\Domains\Quotation\Models\QuotationDestination;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\TransferCode;
use App\Enums\CsnBillingType;
use App\Enums\CsnStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\ServiceType;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class ConsignmentNote extends Model
{
    use BelongsToCompany;

    use LogsActivity;

    protected $fillable = [
        'number', 'company_id', 'source_branch_id', 'quotation_id', 'quotation_destination_id',
        'customer_id', 'billing_type', 'period_month', 'issued_at', 'pickup_date', 'status', 'return_status', 'payment_status',
        'customer_name', 'customer_brn', 'customer_tin', 'customer_phone', 'customer_reference',
        'do_number', 'job_no', 'job_date', 'from_location_id', 'to_location_id',
        'consignor_address', 'consignor_name', 'consignor_phone',
        'consignee_name', 'consignee_pic', 'consignee_phone', 'delivery_address',
        'delivery_postcode', 'delivery_state', 'delivery_city', 'remarks',
        'profit_sharing_period', 'ps_job_no', 'ps_job_date',
        'gl_account', 'gl_account_name', 'tax_code', 'tax_code_name',
        'other_do_numbers', 'stops', 'marking',
        'transport_charges', 'master_charges', 'profit_sharing_amount', 'expenses',
        'subtotal', 'discount', 'tax_amount', 'tax_rate', 'rounding_amount', 'total_amount',
        'cost_center', 'is_taxable', 'advance_taken', 'issue_invoice',
        'storekeeper_id', 'qr_token', 'tracking_token', 'created_by', 'cancelled_at',
        // section H
        'salesperson_id', 'sa_location_id', 'sa_prefix', 'order_type', 'invoice_number', 'proforma_number',
        'transfer_code_id', 'customer_do_number', 'service_type', 'drop_off_type',
        'claimed_by', 'claimed_at', 'claim_channel', 'assigned_by', 'assigned_at', 'transfer_claim_pending',
        // moved to another company (user, 28 Oct 2026)
        'moved_to_company_id', 'moved_at', 'moved_by',
    ];

    protected static function booted(): void
    {
        // a Cash / COD CSN's total is rounded to 10 sen as its order record's (client, 9 Dec 2026); the rule starts
        // with the orders made from its first day, so a CSN follows its order's date
        static::saving(fn (self $csn) => \App\Support\CashRounding::apply($csn, $csn->quotation_id
            ? \Illuminate\Support\Facades\DB::table('quotations')->where('id', $csn->quotation_id)->value('created_at')
            : ($csn->exists ? $csn->created_at : null)));

        // the pickup date (client, 18 Nov 2026): the order record's, else the CSN date; CSN management lists by it
        static::creating(function (self $csn): void {
            if (blank($csn->pickup_date)) {
                $csn->pickup_date = ($csn->quotation_id ? \Illuminate\Support\Facades\DB::table('quotations')->where('id', $csn->quotation_id)->value('pickup_date') : null)
                    ?? $csn->issued_at ?? now()->toDateString();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'order_type' => OrderType::class,
            'service_type' => ServiceType::class,
            'claimed_at' => 'datetime',
            'assigned_at' => 'datetime',
            'transfer_claim_pending' => 'boolean',
            'moved_at' => 'datetime',
            'billing_type' => CsnBillingType::class,
            'status' => CsnStatus::class,
            'payment_status' => PaymentStatus::class,
            'issued_at' => 'date',
            'pickup_date' => 'date',
            'job_date' => 'date',
            'ps_job_date' => 'date',
            'transport_charges' => 'decimal:2',
            'master_charges' => 'decimal:2',
            'profit_sharing_amount' => 'decimal:2',
            'expenses' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'rounding_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'other_do_numbers' => 'array',
            'stops' => 'array',
            'is_taxable' => 'boolean',
            'advance_taken' => 'boolean',
            'issue_invoice' => 'boolean',
            'cancelled_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    /** The company a CSN was moved to (user, 28 Oct 2026): it may only assign the CSN to its lorry. */
    public function movedToCompany(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\MasterData\Models\Company::class, 'moved_to_company_id');
    }

    public function movedBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'moved_by');
    }

    /** Moved here from another company: the opened company is the one it was moved to, not its own. */
    public function isMovedIn(): bool
    {
        return $this->moved_to_company_id !== null
            && (int) $this->moved_to_company_id === (int) CurrentCompany::id()
            && (int) $this->company_id !== (int) CurrentCompany::id();
    }

    /** This company's CSN, moved to another company. */
    public function isMovedOut(): bool
    {
        return $this->moved_to_company_id !== null && ! $this->isMovedIn();
    }

    /** "→ KLG" (moved there) or "← KL" (moved here from); null when not moved. */
    public function movedLabel(): ?string
    {
        if ($this->moved_to_company_id === null) {
            return null;
        }

        return $this->isMovedIn() ? '← '.($this->company?->code ?? '?') : '→ '.($this->movedToCompany?->code ?? '?');
    }

    public function movedNote(): ?string
    {
        if ($this->moved_to_company_id === null) {
            return null;
        }

        $when = $this->moved_at?->format('d/m/Y H:i');
        $by = $this->movedBy?->name;

        return ($this->isMovedIn() ? 'Transferred here from '.($this->company?->name ?? '?') : 'Transferred to '.($this->movedToCompany?->name ?? '?'))
            .($by ? ' by '.$by : '').($when ? ' on '.$when : '').($this->isMovedIn() ? ' · here it can only be assigned to a lorry' : '');
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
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

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function quotationDestination(): BelongsTo
    {
        return $this->belongsTo(QuotationDestination::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CsnLine::class);
    }

    public function deliveryOrder(): HasOne
    {
        // the CSN's own delivery: not a subsheet's leg (which may exist before the CSN has a lorry)
        return $this->hasOne(DeliveryOrder::class)->whereNull('parent_do_id')->whereNull('subsheet_id');
    }

    /**
     * The customer's own DO numbers of this CSN: the one keyed on the order and the further ones. `other_do_numbers`
     * also holds the system's numbers of the CSN's subsheet delivery orders (CreateSubsheet) - those, and the CSN's
     * own system number, are left out (user, 30 Dec 2026: the commission page showed "10001, DO-KL-...").
     *
     * @return list<string>
     */
    public function customerDoNumbers(): array
    {
        $own = $this->deliveryOrders->pluck('number')->push($this->do_number)->filter()->map(fn ($n) => (string) $n)->all();

        return collect([$this->customer_do_number])->merge((array) ($this->other_do_numbers ?? []))
            ->filter()->map(fn ($n) => (string) $n)->reject(fn (string $n) => in_array($n, $own, true))->unique()->values()->all();
    }

    public function deliveryOrders(): HasMany
    {
        return $this->hasMany(DeliveryOrder::class);
    }

    public function subsheetDeliveryOrders(): HasMany
    {
        return $this->hasMany(DeliveryOrder::class)->where(fn ($query) => $query->whereNotNull('parent_do_id')->orWhereNotNull('subsheet_id'));
    }

    public function subsheets(): HasMany
    {
        return $this->hasMany(Subsheet::class);
    }

    /** Goods given back to the customer, and the Credit Notes issued for them (client, 6 Dec 2026). */
    public function goodsReturnSlips(): HasMany
    {
        return $this->hasMany(\App\Domains\Billing\Models\GoodsReturnSlip::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(\App\Domains\Billing\Models\CreditNote::class);
    }

    public function breakBulks(): HasMany
    {
        return $this->hasMany(\App\Domains\Delivery\Models\BreakBulk::class);
    }

    public function returnedCsn(): HasOne
    {
        return $this->hasOne(ReturnedCsn::class);
    }

    public function missingCsnLogs(): HasMany
    {
        return $this->hasMany(MissingCsnLog::class);
    }

    public function openMissingLog(): HasOne
    {
        return $this->hasOne(MissingCsnLog::class)
            ->whereIn('status', ['pending_return', 'missing'])
            ->latestOfMany();
    }

    public function isOriginalReturned(): bool
    {
        return $this->return_status === 'returned' || $this->returnedCsn()->exists();
    }


    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function proformaInvoice(): HasOne
    {
        return $this->hasOne(ProformaInvoice::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function isCashBillFullyPaid(): bool
    {
        return $this->billing_type === CsnBillingType::CashBill
            && $this->payment_status === PaymentStatus::Paid;
    }

    public function canAssignToLorry(): bool
    {
        if ($this->status === CsnStatus::Cancelled) {
            return false;
        }

        // Orders billed through the new flow (Invoice / Cash Bill issued before the CSN exists)
        // are already paid or released; the legacy cash-bill gate only applies to manual CSNs.
        if ($this->billing_type === CsnBillingType::CashBill && $this->invoice_number === null) {
            return $this->isCashBillFullyPaid();
        }

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Section H relations / helpers
    |--------------------------------------------------------------------------
    */

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function saLocation(): BelongsTo
    {
        return $this->belongsTo(SaLocation::class);
    }

    public function transferCode(): BelongsTo
    {
        return $this->belongsTo(TransferCode::class);
    }

    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(\App\Domains\Dispatch\Models\JobSheetTransfer::class);
    }

    public function notificationLogs(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(\App\Domains\Notification\Models\NotificationLog::class, 'notifiable');
    }

    public function isPendingAssignment(): bool
    {
        return $this->status instanceof CsnStatus && $this->status->isAwaitingAssignment();
    }

    public function isClaimed(): bool
    {
        return $this->claimed_by !== null;
    }

    /** Can this CSN be claimed right now (scan-to-claim, section H / J)? */
    public function isClaimable(): bool
    {
        if ($this->status === CsnStatus::Cancelled || $this->cancelled_at !== null) {
            return false;
        }

        if ($this->transfer_claim_pending) {
            return true;
        }

        return $this->isPendingAssignment() && ! $this->isClaimed();
    }

    /**
     * The amount before tax (user, 2 Dec 2026): what the system's lists show and what the commission is worked from.
     * The total with its tax is for the documents and for what the customer pays.
     */
    /** The CSN's additional charges (Forklift, Manpower ...): the Expenses of the commission pages (client, 23 Dec 2026). */
    public function extraChargesTotal(): float
    {
        return round((float) $this->lines->where('charge_type', 'extra')->sum('line_total'), 2);
    }

    public function amountBeforeTax(): float
    {
        // the rounding of a Cash / COD total is not a charge (client, 9 Dec 2026)
        return max(0.0, round((float) $this->total_amount - (float) $this->tax_amount - (float) $this->rounding_amount, 2));
    }
}
