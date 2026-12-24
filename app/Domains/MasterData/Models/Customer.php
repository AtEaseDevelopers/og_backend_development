<?php

namespace App\Domains\MasterData\Models;

use App\Enums\OrderType;
use App\Models\Concerns\BelongsToCompany;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'branch_id', 'code', 'control_account', 'debtor_type', 'is_group_company',
        'company_name', 'brn', 'tin', 'sst_registration_no', 'msic_code', 'business_type',
        'email', 'phone', 'fax', 'website', 'attention', 'business_nature', 'salesperson_id',
        'address', 'address_street', 'city', 'state', 'area', 'currency', 'statement_type', 'aging_on',
        'einvoice_buyer_name', 'einvoice_tin', 'einvoice_id_type',
        'einvoice_id_value', 'einvoice_address',
        'is_credit', 'credit_limit', 'credit_term_days', 'credit_control', 'credit_overdue_limit',
        'credit_control_scope', 'sales_tax_exemption_no', 'sales_tax_exemption_expiry',
        'discount_percent', 'tax_type', 'charges_sst', 'price_category', 'account_group', 'notes',
        'status', 'portal_approved', 'payment_methods', 'email_notifications',
        'pricing_reconfirmation_required', 'consent_letter_type', 'consent_valid_from',
        'consent_valid_until', 'consent_document_path', 'default_order_type',
        // the client's Customer Information workbook columns (user, 25 Oct 2026)
        'display_term', 'postcode', 'phone_2', 'mobile', 'contact_person_3', 'phone_3', 'contact_person_4', 'phone_4',
        'gst_no', 'msic_code_2', 'msic_code_3', 'own_note', 'mailing_statement_remark', 'payment_note',
        // the client's Customer Master Data V2 (user, 16 Nov 2026)
        'account_opening_date', 'mailing_address',
    ];

    /** The SST tax code a customer starts with: every new customer pays SST (client, 23 Nov 2026); Charge SST switches it off. */
    public const DEFAULT_SST_CODE = 'SV-6';

    protected static function booted(): void
    {
        // every customer is also a consignor / consignee (user, 25 Oct 2026)
        static::saved(fn (Customer $customer) => ConsignorConsignee::syncFromCustomer($customer));

        // Debtor type (Cash / Credit / COD, the client's Customer Master Data V2): kept as the customer's order type;
        // Credit is a credit customer, Cash and COD are not — the two always agree when the type is set
        static::saving(function (Customer $customer): void {
            // the billing address was changed as one line (Master Data, an import): the boxes of the portal's Company
            // profile no longer describe it, so they are emptied and the portal shows the line again
            if ($customer->exists && $customer->isDirty('address') && filled($customer->address_street)
                && trim((string) $customer->address) !== static::addressLine($customer->address_street, $customer->postcode, $customer->city, $customer->state)) {
                $customer->address_street = null;
                // a City keyed on Master Data in the same save stays (client, 23 Dec 2026)
                if (! $customer->isDirty('city')) {
                    $customer->city = null;
                }
                // a State chosen on Master Data in the same save stays
                if (! $customer->isDirty('state')) {
                    $customer->state = null;
                }
            }

            if ($customer->isDirty('default_order_type') && in_array($customer->default_order_type, ['cash', 'term', 'cod'], true)) {
                $customer->is_credit = $customer->default_order_type === 'term';
            }

            // The Charge SST switch decides the SST; the SST tax code is the code only (user, 23 Dec 2026: the switch
            // is back on the form; from 23 Nov the code alone decided it).
            // A new customer pays SST by default (client, 23 Nov 2026): the switch on and the code SV-6, unless given.
            // One made with a code and no switch (the customer import) follows its code.
            if (! $customer->exists) {
                $coded = array_key_exists('tax_type', $customer->getAttributes());

                if (! array_key_exists('charges_sst', $customer->getAttributes())) {
                    $customer->charges_sst = $coded ? filled(trim((string) $customer->tax_type)) : true;
                }

                if (! $coded) {
                    $customer->tax_type = self::DEFAULT_SST_CODE;
                }
            }
        });

        // the special prices are kept by debtor code: a code changed on the customer takes them along (user, 11 Nov
        // 2026: a customer created by the price list import gets a generated code, corrected later)
        static::updating(function (Customer $customer): void {
            $old = trim((string) $customer->getOriginal('code'));
            $new = trim((string) $customer->code);

            if ($customer->isDirty('code') && $old !== '' && $new !== '' && strcasecmp($old, $new) !== 0) {
                UomRateTier::query()->where('customer_code', $old)->update(['customer_code' => strtoupper($new)]);
                CharteredLorryRate::query()->where('customer_code', $old)->update(['customer_code' => strtoupper($new)]);
            }
        });
    }

    /** Consent letter types (section C). */
    public const CONSENT_NONE = 'none';

    public const CONSENT_NO_RECONFIRMATION = 'no_reconfirmation';

    public const CONSENT_RECONFIRMATION_REQUIRED = 'reconfirmation_required';

    /** @return array<string, string> */
    public static function consentOptions(): array
    {
        return [
            self::CONSENT_NONE => 'No consent letter on file',
            self::CONSENT_NO_RECONFIRMATION => 'No pricing reconfirmation required (approved special price)',
            self::CONSENT_RECONFIRMATION_REQUIRED => 'Pricing reconfirmation required',
        ];
    }

    /**
     * Credit-term customer with a valid "no reconfirmation" consent: quotations at the
     * agreed special price proceed without asking the customer to confirm again.
     */
    public function consentSkipsReconfirmation(): bool
    {
        if (! $this->is_credit || $this->pricing_reconfirmation_required) {
            return false;
        }

        if ($this->consent_letter_type !== self::CONSENT_NO_RECONFIRMATION) {
            return false;
        }

        $today = now()->toDateString();

        if ($this->consent_valid_from && $this->consent_valid_from->toDateString() > $today) {
            return false;
        }

        if ($this->consent_valid_until && $this->consent_valid_until->toDateString() < $today) {
            return false;
        }

        return true;
    }

    /**
     * Customer type (Cash, COD or Credit): the default order type when set,
     * otherwise Credit for credit-term customers and Cash for everyone else.
     */
    /**
     * The billing address as one line from its boxes (user, 1 Dec 2026): "street, postcode city, state". A part the
     * street line names already is not written twice (an address typed whole in the street box stays as it is).
     */
    public static function addressLine(?string $street, ?string $postcode, ?string $city, ?string $state): string
    {
        // a box typed with a comma at its end ("12 Jalan Demo,") is not followed by a second one
        $clean = fn (?string $part) => trim((string) $part, " \t\n\r,");
        $line = $clean($street);
        // named = standing as a piece of its own, not inside another name ("Taman Johor Jaya" is not the state Johor)
        $has = fn (?string $part, string $kind) => \App\Support\AddressNames::has($line, $clean($part), $kind);
        $town = trim(implode(' ', array_filter([
            ! $has($postcode, \App\Support\AddressNames::POSTCODE) ? $clean($postcode) : null,
            ! $has($city, \App\Support\AddressNames::CITY) ? $clean($city) : null,
        ])));

        // behind a street written in capitals the town and state are in capitals too (client, 24 Dec 2026)
        $case = fn (?string $part) => $part === null ? null : \App\Support\AddressNames::inCaseOf($line, $part);

        return implode(', ', array_filter([$line, $case($town), ! $has($state, \App\Support\AddressNames::STATE) ? $case($clean($state)) : null], fn ($part) => $part !== '' && $part !== null));
    }

    /** The boxes of the billing address: as saved, else the whole line in the street box with the customer's postcode. */
    /**
     * The billing address as Master Data keeps it, in one line: the address with its Postcode, City and State at the
     * end when it does not name them already. Every form and document that falls back on the customer's address uses
     * this, never the bare address line (client, 24 Dec 2026).
     */
    public function fullAddress(): string
    {
        return \App\Filament\Pages\CreateOrder::addressWithPostcodeState($this->address, $this->postcode, $this->state, $this->city);
    }

    public function billingAddressParts(): array
    {
        return filled($this->address_street)
            ? ['street' => (string) $this->address_street, 'city' => (string) $this->city, 'postcode' => (string) $this->postcode, 'state' => (string) $this->state]
            : ['street' => (string) $this->address, 'city' => (string) $this->city, 'postcode' => (string) $this->postcode, 'state' => (string) $this->state];
    }

    public function customerType(): OrderType
    {
        return OrderType::tryFrom((string) $this->default_order_type)
            ?? ($this->is_credit ? OrderType::Term : OrderType::Cash);
    }

    /**
     * The payment terms an order of this customer may have (client, 23 Nov 2026 - one rule for Create order, Edit
     * order, the order page and the customer portal): a Credit customer Credit / Term, COD or Cash; a COD customer
     * COD or Cash; a Cash customer Cash only. Credit / Term also needs credit (is_credit): the credit check on
     * acceptance runs for credit customers only.
     *
     * @return list<OrderType>
     */
    public function allowedOrderTypes(): array
    {
        $allowed = match ($this->customerType()) {
            OrderType::Term => [OrderType::Term, OrderType::Cod, OrderType::Cash],
            OrderType::Cod => [OrderType::Cod, OrderType::Cash],
            OrderType::Cash => [OrderType::Cash],
        };

        return $this->is_credit ? $allowed : array_values(array_filter($allowed, fn (OrderType $type) => $type !== OrderType::Term));
    }

    /** customerType() as a query: customers of the given type ('cash', 'cod' or 'term'). */
    public function scopeOfCustomerType(Builder $query, string $type): void
    {
        $query->where(function (Builder $query) use ($type): void {
            $query->where('default_order_type', $type);

            // No usable default order type: is_credit decides between Credit and Cash
            if ($type !== OrderType::Cod->value) {
                $query->orWhere(fn (Builder $fallback) => $fallback
                    ->where(fn (Builder $unset) => $unset
                        ->whereNull('default_order_type')
                        ->orWhereNotIn('default_order_type', array_column(OrderType::cases(), 'value')))
                    ->where('is_credit', $type === OrderType::Term->value));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'pricing_reconfirmation_required' => 'boolean',
            'consent_valid_from' => 'date',
            'consent_valid_until' => 'date',
            'is_credit' => 'boolean',
            'account_opening_date' => 'date',
            'charges_sst' => 'boolean',
            'is_group_company' => 'boolean',
            'portal_approved' => 'boolean',
            'email_notifications' => 'boolean',
            'credit_limit' => 'decimal:2',
            'credit_overdue_limit' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'sales_tax_exemption_expiry' => 'date',
            'payment_methods' => 'array',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function pics(): HasMany
    {
        return $this->hasMany(CustomerPic::class);
    }

    /**
     * The customer's PIC list from its contact columns (user, 10 Nov 2026), for a customer that has none yet (the
     * migration, an imported customer): attention + phone 1, phone 2, contact person 3 + phone 3, contact person 4
     * + phone 4. The first is the default.
     */
    public function createPicsFromContactColumns(): void
    {
        if ($this->pics()->exists()) {
            return;
        }

        $rows = collect([
            [$this->attention, $this->phone],
            [null, $this->phone_2],
            [$this->contact_person_3, $this->phone_3],
            [$this->contact_person_4, $this->phone_4],
        ])->map(fn (array $row) => ['name' => trim((string) $row[0]) ?: null, 'phone' => trim((string) $row[1]) ?: null])
            ->filter(fn (array $row) => $row['name'] !== null || $row['phone'] !== null)
            ->values();

        foreach ($rows as $index => $row) {
            $this->pics()->create($row + ['is_default' => $index === 0]);
        }
    }

    /**
     * After the PIC list changes (user, 10 Nov 2026): one default (the first unless one is marked), and the customer's
     * attention / phone 1 follow it (orders, documents and the portal read those); the older contact person 3 – 4 and
     * phone 2 – 4 columns are emptied, their values being in the list.
     */
    public function syncContactFromPics(): void
    {
        $pics = $this->pics()->orderByDesc('is_default')->orderBy('id')->get();
        $default = $pics->first();

        if ($default && ! $default->is_default) {
            $default->forceFill(['is_default' => true])->saveQuietly();
        }

        $pics->skip(1)->filter->is_default->each(fn (CustomerPic $pic) => $pic->forceFill(['is_default' => false])->saveQuietly());

        $this->forceFill([
            'attention' => $default?->name,
            'phone' => $default?->phone,
            'phone_2' => null,
            'phone_3' => null,
            'phone_4' => null,
            'contact_person_3' => null,
            'contact_person_4' => null,
        ])->saveQuietly();
    }

    public function pricing(): HasMany
    {
        return $this->hasMany(CustomerPricing::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('status')->withTimestamps();
    }

    public function portalLinks(): HasMany
    {
        return $this->hasMany(CustomerPortalLink::class);
    }

    public function profileChanges(): HasMany
    {
        return $this->hasMany(CustomerProfileChange::class);
    }
}
