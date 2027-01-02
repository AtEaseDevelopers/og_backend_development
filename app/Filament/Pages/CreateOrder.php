<?php

namespace App\Filament\Pages;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\ConsignorConsignee;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\CustomerPricing;
use App\Domains\MasterData\Models\CustomerAddress;
use App\Domains\MasterData\Models\Location;
use App\Domains\Quotation\Models\Quotation;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Store;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Domains\Billing\Actions\RecordOrderCreationPayment;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Enums\DropOffType;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\ServiceType;
use App\Filament\Resources\StoreResource;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\PaymentAllocation;
use App\Support\CustomerQuotationPriceHistory;
use App\Support\OrderFormOptions;
use App\Support\OrderMinimumCharge;
use App\Support\PriceListRates;
use App\Support\QuotationPricingLookup;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Admin-assisted order entry: customer & ownership once, then one Consignor & consignee block
 * per delivery (each becomes its own order record under the same order number).
 */
class CreateOrder extends Page
{
    /** Open to the roles ticked for "orders.create" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canAccess(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    use WithFileUploads;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'orders/new';

    protected static string $view = 'filament.pages.create-order';

    /**
     * Section 1 of the order being worked on. Every order of the page is in $orders (the page binds its fields as
     * orders.{n}.form / orders.{n}.pairs); $form, $pairs, $payNow and $billingAddresses are the working copies of
     * order $activeOrder, which the page logic (prices, PIC, payment terms, validation) works on.
     */
    protected array $form = [];

    /**
     * One consignor & consignee block per entry. Each product row keeps its photos picked on the page (not saved
     * yet) in 'photos' (TemporaryUploadedFile list) and the ones already saved on an edited record in
     * 'existing_photos'; 'manual_price' is the unit price box: filled with the special / default price and
     * editable ('price_edited' once changed by hand), or keyed in for a product without a rate.
     *
     * @var list<array<string, mixed>>
     */
    protected array $pairs = [];

    /**
     * Photo picker of each product row ([order][block index][row index] => files just uploaded): moved into that row's
     * 'photos' as soon as the upload finishes, so picking more files adds to the ones already chosen.
     *
     * @var array<int|string, mixed>
     */
    public array $photoUploads = [];

    /** Photos / DO attachments: images or PDF, up to 8 MB each (same rule as the earlier order-level upload). */
    public const PHOTO_RULE = 'file|mimes:jpg,jpeg,png,webp,pdf|max:8192';

    /**
     * Billing address entered per customer on this page (customer id => address): picking that customer
     * again brings it back instead of the customer's saved address.
     *
     * @var array<int|string, string>
     */
    protected array $billingAddresses = [];

    /** Section 1's PIC / contact number before the change being made (consignors still holding it follow it). */
    public array $previousCustomerPic = [];

    /**
     * Several orders on one page (user, 20 Oct 2026), every one open and editable, in page order: each
     * {form, pairs, pay_now, billingAddresses}. One Save creates them all.
     *
     * @var list<array<string, mixed>>
     */
    public array $orders = [];

    /** The order the working copies ($form, $pairs …) belong to: the one last changed. */
    public int $activeOrder = 0;

    /** The order whose fields carry the errors on the page (the one last checked); null = the working order. */
    public ?int $errorOrder = null;

    /** The working order is paid now (its Cash records): ticked in the Amount summary. */
    protected bool $payNow = false;

    /** The payment recorded while creating, for every order ticked "Pay now": method, payment_date, reference. */
    public array $payment = [];

    /** Its proof files (slip / receipt), kept with every order paid now. */
    public array $paymentProofs = [];

    /** "Confirm, pay & print" (client, 1 Nov 2026): after saving, the order page opens the Cash Bill and CSN to print. */
    protected bool $printAfterSave = false;

    /** Colours telling the orders of the page apart: [border / accent, tint]. */
    public const ORDER_COLORS = [
        ['#2563eb', 'rgba(37, 99, 235, .07)'],
        ['#059669', 'rgba(5, 150, 105, .07)'],
        ['#d97706', 'rgba(217, 119, 6, .08)'],
        ['#7c3aed', 'rgba(124, 58, 237, .07)'],
        ['#db2777', 'rgba(219, 39, 119, .07)'],
        ['#0891b2', 'rgba(8, 145, 178, .08)'],
    ];

    /**
     * The customer selected before this request changed it (set by updatingForm, this request only): the
     * billing address on the page belongs to that customer, even when its typed value arrives in the same
     * request as the new customer (deferred textarea + live select).
     */
    protected ?string $outgoingCustomerId = null;

    /** The order number this new order was prefilled from (the Duplicate icon on the Orders list, user 27 Oct 2026). */
    public ?string $duplicatedFrom = null;

    public function mount(): void
    {
        $this->form = $this->formTemplate();
        $this->pairs = [$this->pairTemplate()];
        $this->payment = $this->paymentTemplate();

        if (($duplicate = (int) request()->query('duplicate')) > 0) {
            $this->duplicateFrom($duplicate);
        }

        if (($deliveryOrder = (int) request()->query('from_do')) > 0 && ! $this->isQuote()) {
            $this->prefillFromDeliveryOrder($deliveryOrder);
        }

        $this->orders = [$this->snapshotActive()];
        $this->activeOrder = 0;

        if ($this->duplicatedFrom !== null) {
            $this->fillItemKinds();
        }
    }

    /**
     * Prefills the page from an existing order (every record of it, latest versions): customer, salesperson, payment
     * term, each consignor & consignee block and its products. Nothing is created until Save; the record numbers,
     * DO numbers, delivery dates, photos and locks are not copied. The prices are the duplicated order's (user,
     * 15 Dec 2026: a price keyed in by hand came back as 0, as the prices were only looked up again); a product the
     * order had no price for takes the price list's.
     */
    protected function duplicateFrom(int $id): void
    {
        $order = Quotation::query()->with('portalEnquiry')->find($id);

        if (! $order || (CurrentCompany::id() && (int) $order->company_id !== (int) CurrentCompany::id())) {
            return;
        }

        $enquiry = $order->portalEnquiry;
        $records = ($enquiry
            ? Quotation::query()->where('portal_enquiry_id', $enquiry->id)->orderBy('id')->get()
            : collect([$order]))
            ->filter(fn (Quotation $q) => $q->status !== \App\Enums\QuotationStatus::Superseded && $q->isLatestVersion())
            ->values();

        if ($records->isEmpty()) {
            return;
        }

        // the Edit order page's loaders build the blocks from the records
        $loader = new EditOrder();
        $this->form = array_merge($this->form, $loader->formFrom($enquiry, $records));
        $this->pairs = array_values(array_map(function (array $pair): array {
            // the prices of the order duplicated, by product: put back after the price list lookup below
            $kept = $pair['existing_prices'] ?? [];
            unset($pair['record_id'], $pair['record_number'], $pair['original_order_type'], $pair['lock_label'], $pair['lock_note'], $pair['existing_prices'], $pair['payload_index'], $pair['pickup_restore'], $pair['legacy_store_branch_id']);
            $pair['locked'] = false;
            $pair['existing_photos'] = [];
            $pair['customer_do_number'] = '';
            $pair['expected_delivery_date'] = '';
            $pair['items'] = array_values(array_map(fn (array $item) => array_merge($item, [
                'unit_price' => null, 'tier' => null, 'source' => null, 'manual_price' => '', 'price_edited' => false, 'photos' => [], 'existing_photos' => [], 'base_item' => '',
            ]), $pair['items']));

            return array_merge($this->pairTemplate(), $pair, ['duplicated_prices' => $kept]);
        }, $loader->pairsFromRecords($records, $enquiry)));

        foreach ($this->pairs as $i => $pair) {
            foreach (array_keys($pair['items']) as $j) {
                $this->refreshItemPrice($i, $j);

                // the duplicated order's price in the unit price box: a change by hand when it is not the list price
                $item = &$this->pairs[$i]['items'][$j];
                $kept = collect($pair['duplicated_prices'] ?? [])->firstWhere('name', (string) ($item['item_name'] ?? ''));

                if ($kept && $kept['price'] !== null) {
                    $item['manual_price'] = $this->priceText((float) $kept['price']);
                    $item['price_edited'] = ($item['unit_price'] ?? null) === null || abs((float) $kept['price'] - (float) $item['unit_price']) >= 0.005;
                    $this->fillLineTotal($item);
                }

                unset($item);
            }

            unset($this->pairs[$i]['duplicated_prices']);
        }

        $this->duplicatedFrom = (string) ($enquiry?->order_number ?: $order->number);
    }

    /** Order date is shown (user, 19 Dec 2026): to who holds "orders.backdate"; Edit order adds its own rule. */
    public function canSetOrderDate(): bool
    {
        return \App\Support\Permissions::allows('orders.backdate', auth()->user());
    }

    /** @return array<string, mixed> section 1 of a new order */
    protected function formTemplate(): array
    {
        return [
            'customer_id' => '',
            // the order's date (user, 19 Dec 2026): today, or an earlier day for who holds "orders.backdate"
            'order_date' => now()->toDateString(),
            // the order's billing address (every record's customer_address), prefilled from the customer
            'customer_address' => '',
            // the customer's person in charge and contact number (every record's attention / customer_pic_phone)
            'customer_pic_name' => '',
            'customer_pic_phone' => '',
            // more PICs of the customer (user, 10 Nov 2026): [{name, phone}], saved with the first as "A / B"
            'customer_pics_extra' => [],
            // the first PIC typed instead of picked from the customer's saved PICs
            'customer_pic_typed' => false,
            // optional: how the order reached us
            'received_through' => '',
            'salesperson_id' => '',
            // HQ / super admin without a branch of their own picks the branch (prefix) of the order (client, 17 Nov 2026)
            'sa_location_id' => (string) ($this->needsBranchChoice() ? (SaLocation::query()->where('branch_id', CurrentCompany::branchId())->where('is_active', true)->orderBy('id')->value('id') ?? '') : ''),
            // a quotation's contact person (client, 6 Nov 2026): the staff named at the foot of the PDF; the user who
            // creates it unless another is chosen (orders ignore it)
            'contact_person_id' => (string) auth()->id(),
            // follows the customer's type once a customer is picked (see orderTypeOptions)
            'order_type' => OrderType::Cash->value,
            // service (pickup / store) is chosen per consignor block; the payment method is captured when the payment is recorded
        ];
    }

    /** @return array{method: string, payment_date: string, reference: string} */
    protected function paymentTemplate(): array
    {
        // amount_received: blank = the full amount; less = split over the orders paid now (allocations "o0" → RM)
        return ['method' => PaymentMethod::BankTransfer->value, 'payment_date' => now()->toDateString(), 'reference' => '', 'amount_received' => '', 'allocations' => []];
    }

    /*
    |--------------------------------------------------------------------------
    | Several orders on one page
    |--------------------------------------------------------------------------
    */

    public function canAddOrder(): bool
    {
        return ! $this->isEditing();
    }

    /** Every request: the working copies are the active order's again (they are not kept between requests). */
    public function hydrate(): void
    {
        $this->useOrder($this->activeOrder);
    }

    /** After the page is drawn: the working copies go back into $orders. */
    public function dehydrate(): void
    {
        $this->splitPostcodeState();
        $this->stashActive();
        $this->fillItemKinds();

        // the Paying boxes of a short payment: the amounts entered, the missing ones filled in order
        if ($this->paysAny() && is_numeric($this->payment['amount_received'] ?? null)) {
            $this->payment['allocations'] = PaymentAllocation::amounts($this->payDues(), (float) $this->payment['amount_received'], (array) ($this->payment['allocations'] ?? []));
        }
    }

    /** Rows of a saved order or quotation: their type (and a measurement product's sub-category) from the product. */
    protected function fillItemKinds(): void
    {
        foreach ($this->orders as $o => $order) {
            foreach ($order['pairs'] ?? [] as $p => $pair) {
                foreach ($pair['items'] ?? [] as $i => $item) {
                    if (filled($item['kind'] ?? null) || blank($item['catalog_key'] ?? null)) {
                        continue;
                    }

                    $kind = $this->itemKind($item);
                    $this->orders[$o]['pairs'][$p]['items'][$i]['kind'] = $kind;

                    // every type picks a sub-category before the product (user, 25 Oct 2026); an Item row its base item too
                    $uom = Uom::query()->whereKey(explode(':', (string) $item['catalog_key'], 2)[1] ?? 0)->first(['sub_category', 'base_item']);

                    if (blank($item['sub_category'] ?? null)) {
                        $this->orders[$o]['pairs'][$p]['items'][$i]['sub_category'] = (string) $uom?->sub_category;
                    }

                    if ($kind === Uom::ITEM && blank($item['base_item'] ?? null)) {
                        $this->orders[$o]['pairs'][$p]['items'][$i]['base_item'] = (string) ($uom?->base_item ?: $uom?->sub_category);
                    }
                }
            }
        }
    }

    /** The active saved consignors / consignees of this company, loaded once per request (both roles). */
    private ?\Illuminate\Support\Collection $savedPartyRows = null;

    /**
     * Saved consignors or consignees (Master Data → Consignor / Consignee) for a block: those tagged to the selected
     * customer first, then the others. The customers are among them (user, 25 Oct 2026), tagged "Customer".
     *
     * @return array{tagged: array<int, array{label: string, tag: string, sub: string}>, others: array<int, array{label: string, tag: string, sub: string}>}
     */
    public function savedParties(string $role): array
    {
        $customerId = filled($this->form['customer_id'] ?? null) ? (int) $this->form['customer_id'] : null;
        $this->savedPartyRows ??= ConsignorConsignee::query()
            ->where('is_active', true)
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->with(['customers:id', 'location:id,name', 'customer:id,code'])
            ->orderBy('name')
            ->get();
        // one shared list for consignors and consignees (client, 16 Nov 2026: no "Used as")
        $parties = $this->savedPartyRows;
        $option = fn (ConsignorConsignee $party) => [
            'label' => ($party->customer?->code ? $party->customer->code.' — ' : '').$party->name
                .collect([$party->pic_name, $party->location?->name])->filter()->map(fn ($part) => ' · '.$part)->implode(''),
            'tag' => $party->isFromCustomer() ? 'Customer' : '',
            'sub' => $party->fullAddress(),
        ];
        $tagged = $customerId ? $parties->filter(fn (ConsignorConsignee $party) => $party->customers->contains('id', $customerId)) : collect();

        return [
            'tagged' => $tagged->mapWithKeys(fn (ConsignorConsignee $party) => [$party->id => $option($party)])->all(),
            'others' => $parties->reject(fn (ConsignorConsignee $party) => $tagged->contains('id', $party->id))->mapWithKeys(fn (ConsignorConsignee $party) => [$party->id => $option($party)])->all(),
        ];
    }

    /** The sub-category for a product not in the system: its name and price are keyed in on the order. */
    public const OTHER_PRODUCT = '__other__';

    /**
     * The DO numbers of a block already on another order (client, 26 Nov 2026): each number between the commas is
     * checked on its own - "12345, 7374" warns for 7374 only. A warning, never a refusal: the order is still saved.
     * The customer's orders when a customer is chosen, else the company's; the record being edited is left out.
     *
     * @return array<string, list<string>> DO number => the order numbers it is on
     */
    public function usedDoNumbers(int $index): array
    {
        $pair = $this->pairs[$index] ?? [];
        $numbers = collect(preg_split('/[,;]+/', (string) ($pair['customer_do_number'] ?? '')) ?: [])
            ->map(fn ($n) => trim((string) $n))->filter(fn ($n) => mb_strlen($n) >= 2)->unique()->values();

        if ($numbers->isEmpty()) {
            return [];
        }

        $recordId = (int) ($pair['record_id'] ?? 0);
        $used = [];

        $records = Quotation::query()
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->when(filled($this->form['customer_id'] ?? null), fn ($q) => $q->where('customer_id', (int) $this->form['customer_id']))
            ->when($recordId > 0, fn ($q) => $q->where('id', '!=', $recordId)->where(fn ($w) => $w->whereNull('root_quotation_id')->orWhere('root_quotation_id', '!=', (int) (Quotation::query()->whereKey($recordId)->value('root_quotation_id') ?? $recordId))))
            ->whereNotIn('status', [\App\Enums\QuotationStatus::Cancelled->value, \App\Enums\QuotationStatus::Superseded->value])
            ->where(fn ($q) => $numbers->each(fn ($n) => $q->orWhere('customer_do_number', 'like', '%'.$n.'%')))
            ->limit(200)
            ->get(['id', 'number', 'portal_enquiry_id', 'customer_do_number']);

        foreach ($records as $record) {
            $theirs = collect(preg_split('/[,;]+/', (string) $record->customer_do_number) ?: [])->map(fn ($n) => mb_strtolower(trim((string) $n)));

            foreach ($numbers as $n) {
                if ($theirs->contains(mb_strtolower($n))) {
                    $used[$n][] = $record->orderNumber() ?: $record->number;
                }
            }
        }

        return array_map(fn (array $orders) => array_values(array_unique($orders)), $used);
    }

    /** The Delivery Order this order was filled from (Upload Delivery Order): its file name and what was not found. */
    public ?array $fromDeliveryOrder = null;

    /**
     * Upload Delivery Order (user, 26 Nov 2026): the customer's DO, read by the OCR, fills the order - the customer
     * (matched by name), the consignee and its address, the DO number and the goods (as 'Others' products with
     * their quantity). Everything stays editable; what was not found is listed for the user to fill.
     */
    protected function prefillFromDeliveryOrder(int $uploadId): void
    {
        $upload = \App\Domains\Quotation\Models\OcrUpload::query()
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->find($uploadId);
        $data = (array) ($upload?->extracted_data ?? []);

        if (! $upload || $data === []) {
            return;
        }

        $missing = [];
        $name = trim((string) ($data['customer_name'] ?? ''));
        $customer = static::customerByName($name);

        if ($customer) {
            $this->updatingForm((string) $customer->id, 'customer_id');
            $this->form['customer_id'] = (string) $customer->id;
            $this->updatedForm((string) $customer->id, 'customer_id');
        } else {
            $missing[] = 'customer'.($name !== '' ? ' ("'.$name.'" is not a customer)' : '');
        }

        // the consignor and the consignee of Master Data, found by name (client, 24 Dec 2026): picked as if chosen in
        // their fields, so the PIC, telephone, address and area follow the saved record
        $party = fn (string $text) => static::savedPartyByName($text);

        // the consignor is the company that issued the DO: the customer's own when the customer was found, else a
        // saved consignor of that name
        if (! $customer && ($consignor = $party($name))) {
            $this->pairs[0]['consignor_party_id'] = (string) $consignor->id;
            $this->updatedPairs((string) $consignor->id, '0.consignor_party_id');
        }

        $consignee = trim((string) ($data['consignee_name'] ?? ''));
        $address = trim((string) (($data['deliver_to_address'] ?? null) ?: ($data['delivery_address'] ?? '')));
        $saved = mb_strtolower($consignee) !== mb_strtolower($name) ? $party($consignee) : null;

        if ($saved) {
            $this->pairs[0]['consignee_party_id'] = (string) $saved->id;
            $this->updatedPairs((string) $saved->id, '0.consignee_party_id');
        }

        $pair = &$this->pairs[0];

        if ($saved) {
            // a saved consignee with an address: its own address stays, the one read off the DO is not used
            $address = filled($saved->address) ? '' : $address;
        } elseif ($consignee !== '' && mb_strtolower($consignee) !== mb_strtolower($name)) {
            $pair['consignee_name'] = $consignee;
        } else {
            $missing[] = 'consignee';
        }

        if (filled($data['consignee_phone'] ?? null) && blank($pair['consignee_pic_phone'] ?? null)) {
            $pair['consignee_pic_phone'] = (string) $data['consignee_phone'];
        }

        if ($saved && filled($saved->address)) {
            // nothing: the block has the saved consignee's address and area
        } elseif ($address !== '') {
            $pair['drop_off_preset'] = OrderFormOptions::NEW_ADDRESS;
            $pair['drop_off_location'] = $address;
            $area = OrderFormOptions::areaIdFromAddress($address, CurrentCompany::branch()?->code, destination: true);

            if ($area !== null) {
                $pair['to_location_id'] = $area;
            }
        } else {
            $missing[] = 'drop-off address';
        }

        if (filled($data['do_number'] ?? null)) {
            $pair['customer_do_number'] = (string) $data['do_number'];
        } else {
            $missing[] = 'DO number';
        }

        $items = [];

        foreach ((array) ($data['lines'] ?? []) as $line) {
            $itemName = trim((string) ($line['item_name'] ?? ''));

            if ($itemName === '' || $itemName === 'Extracted goods / service') {
                continue;
            }

            $items[] = array_merge($this->itemTemplate(), [
                'kind' => Uom::MEASUREMENT,
                'sub_category' => self::OTHER_PRODUCT,
                'item_name' => mb_substr($itemName, 0, 255),
                'quantity' => max(1, (int) round((float) ($line['quantity'] ?? 1))),
            ]);
        }

        if ($items !== []) {
            $pair['items'] = $items;
        } else {
            $missing[] = 'goods';
        }

        unset($pair);
        $this->fromDeliveryOrder = ['file' => (string) $upload->original_filename, 'missing' => $missing];
    }

    /** The customer of this company with the name read off a Delivery Order: the same name, else one that holds its first 20 letters. */
    public static function customerByName(string $name): ?Customer
    {
        $name = trim($name);

        return $name === '' ? null : Customer::query()
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->where(fn ($q) => $q->whereRaw('LOWER(company_name) = ?', [mb_strtolower($name)])
                ->orWhere('company_name', 'like', '%'.mb_substr($name, 0, 20).'%'))
            ->orderByRaw('LOWER(company_name) = ? DESC', [mb_strtolower($name)])
            ->first();
    }

    /** The saved consignor / consignee of Master Data with that name, found the same way. */
    public static function savedPartyByName(string $name): ?ConsignorConsignee
    {
        $name = trim($name);

        return $name === '' ? null : ConsignorConsignee::query()
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->orWhere('name', 'like', '%'.mb_substr($name, 0, 20).'%'))
            ->orderByRaw('LOWER(name) = ? DESC', [mb_strtolower($name)])
            ->first();
    }

    /** The product types of the price list (Master Data → Measurements, Items and Chartered Lorry). @return array<string, string> */
    public function productKinds(): array
    {
        return Uom::CATEGORIES;
    }

    /** A row's type: the one chosen, else its product's category. */
    public function itemKind(array $item): string
    {
        if (filled($item['kind'] ?? null)) {
            return (string) $item['kind'];
        }

        [$type, $id] = array_pad(explode(':', (string) ($item['catalog_key'] ?? ''), 2), 2, null);

        return match ($type) {
            'uom' => (string) (Uom::query()->whereKey($id)->value('category') ?: Uom::MEASUREMENT),
            'chartered' => Uom::LORRY,
            default => '',
        };
    }

    /** Measurement products to choose (their sub-categories: Carton, Pallet, …). @return array<string, string> */
    public function measurementOptions(): array
    {
        return Uom::query()
            ->whereIn('id', $this->offeredProductIds())
            ->where('category', Uom::MEASUREMENT)
            ->whereNotNull('sub_category')
            ->distinct()
            ->orderBy('sub_category')
            ->pluck('sub_category')
            ->mapWithKeys(fn (string $sub) => [$sub => $sub])
            ->all();
    }

    /**
     * The sizes (size bands) of a Measurement product, to start a row from: choosing one fills L, W, H and the weight,
     * which stay editable. **On Create quotation only** (user, 2 Dec 2026: taken off Create order and Edit order
     * again; it was added 25 Nov, removed 26 Nov, back on the order pages 30 Nov, on the quotation 1 Dec).
     * @return array<int, string>
     */
    public function sizeBandOptions(string $subCategory): array
    {
        if (trim($subCategory) === '' || ! $this->isQuote()) {
            return [];
        }

        return array_replace(...array_values($this->sizeBandGroups($subCategory)) ?: [[]]);
    }

    /**
     * The same sizes under a heading per product, from the smallest to the biggest (client, 7 Dec 2026):
     * Uom::groupedSizes. @return array<string, array<int, string>> product => [id => size]
     */
    public function sizeBandGroups(string $subCategory): array
    {
        if (trim($subCategory) === '' || ! $this->isQuote()) {
            return [];
        }

        return Uom::groupedSizes(Uom::query()
            ->whereIn('id', $this->offeredProductIds())
            ->where('category', Uom::MEASUREMENT)
            ->where('sub_category', $subCategory)
            ->get());
    }

    /**
     * The sub-categories of a type's offered products (Pipe, Ladder, … for Item), chosen before the product
     * (user, 25 Oct 2026). Measurement's are measurementOptions(). @return array<string, string>
     */
    public function subCategoryOptions(string $kind): array
    {
        return Uom::query()
            ->whereIn('id', $this->offeredProductIds())
            ->where('category', $kind)
            ->whereNotNull('sub_category')
            ->where('sub_category', '!=', '')
            ->distinct()
            ->orderBy('sub_category')
            ->pluck('sub_category')
            ->mapWithKeys(fn (string $sub) => [$sub => $sub])
            ->all();
    }

    /**
     * The items of an Item sub-category (user, 2 Nov 2026): Cable → Cable Drum, Coil — the base items, not their size
     * bands; the band is found from the sizes entered. @return array<string, string>
     */
    public function baseItemOptions(string $subCategory): array
    {
        return Uom::query()
            ->whereIn('id', $this->offeredProductIds())
            ->where('category', Uom::ITEM)
            ->where('sub_category', $subCategory)
            ->get(['base_item', 'name', 'sub_category'])
            ->map(fn (Uom $uom) => $uom->base_item ?: $uom->sub_category)
            ->unique()
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->mapWithKeys(fn (string $base) => [$base => $base])
            ->all();
    }

    /** The bands of an item (its products), among those offered. @return \Illuminate\Support\Collection<int, Uom> */
    protected function itemBands(string $subCategory, string $baseItem): \Illuminate\Support\Collection
    {
        return Uom::query()
            ->whereIn('id', $this->offeredProductIds())
            ->where('category', Uom::ITEM)
            ->where('sub_category', $subCategory)
            ->get()
            ->filter(fn (Uom $uom) => ($uom->base_item ?: $uom->sub_category) === $baseItem)
            ->values();
    }

    /** The sizes an item asks for: those its bands use (Cable Drum: L and weight; Coil: weight; a compressor: none). @return list<string> */
    public function itemLimits(string $subCategory, string $baseItem): array
    {
        return \App\Support\MeasurementBand::limitsUsed($this->itemBands($subCategory, $baseItem));
    }

    /** An item whose minimum is per piece by its diameter (a cable drum): its L reads Diameter and is optional. */
    public function drumItem(string $subCategory, string $baseItem): bool
    {
        return $this->itemBands($subCategory, $baseItem)->contains(fn (Uom $uom) => (bool) $uom->min_charge_per_piece);
    }

    /** The band of an Item row from its sizes (one value each); the product itself when it has no limits. */
    public function itemProduct(array $item): ?Uom
    {
        $sub = trim((string) ($item['sub_category'] ?? ''));
        $base = trim((string) ($item['base_item'] ?? ''));

        if ($sub === '' || $base === '') {
            return null;
        }

        // only the sizes its bands use pick the band: the other sizes of the row are information (client, 19 Dec 2026)
        $bands = $this->itemBands($sub, $base);

        return \App\Support\MeasurementBand::pickFromValues(array_intersect_key($item, array_flip(\App\Support\MeasurementBand::limitsUsed($bands))), $bands);
    }

    /** The note under an Item row's size fields. */
    public function itemNote(array $item): string
    {
        $sub = trim((string) ($item['sub_category'] ?? ''));
        $base = trim((string) ($item['base_item'] ?? ''));
        $limits = $sub !== '' && $base !== '' ? $this->itemLimits($sub, $base) : [];
        $drum = $limits !== [] && $this->drumItem($sub, $base);
        $labels = ['length' => $drum ? 'diameter' : 'L', 'width' => 'W', 'height' => 'H', 'weight' => 'weight'];
        $asked = implode(', ', array_map(fn (string $d) => $labels[$d], $limits));
        // a drum's diameter may be left empty: it is then the smallest size (the lowest minimum)
        $missing = array_filter($limits, fn (string $d) => ! is_numeric($item[$d] ?? null) && ! ($drum && $d === 'length'));

        if ($limits === []) {
            return '';
        }

        if ($missing !== []) {
            return $this->isQuote()
                ? 'Enter the '.$asked.': the size band they fit sets the price.'
                : 'Optional: enter the '.$asked.' and the size band they fit sets the price · or key in the price.';
        }

        return filled($item['catalog_key'] ?? null)
            ? 'Size band: '.$item['item_name'].($drum && ! is_numeric($item['length'] ?? null) ? ' · no diameter entered: the smallest size, so the lowest minimum per drum' : '')
            : 'No '.$base.' size band fits · key in the price, or check the size.';
    }

    /** Item or Lorry products to choose, of the sub-category when one is chosen. @return array<string, string> */
    public function kindProductOptions(string $kind, ?string $subCategory = null): array
    {
        $options = $kind === Uom::LORRY ? $this->catalogOptions('lorry') : $this->catalogOptions('uom');
        $ids = Uom::query()->whereIn('id', $this->offeredProductIds())->where('category', $kind)
            ->when(filled($subCategory), fn ($q) => $q->where('sub_category', $subCategory))
            ->pluck('id')->all();

        $options = array_filter($options, fn (string $label, string $key) => in_array((int) (explode(':', $key, 2)[1] ?? 0), $ids, true), ARRAY_FILTER_USE_BOTH);

        if ($kind !== Uom::LORRY) {
            return $options;
        }

        // a chartered lorry is listed with its weight in brackets (user, 30 Nov 2026)
        $weights = Uom::query()->whereIn('id', $ids)->pluck('max_weight', 'id');

        foreach ($options as $key => $label) {
            $options[$key] = Uom::lorryLabel($label, $weights[(int) (explode(':', $key, 2)[1] ?? 0)] ?? null);
        }

        return $options;
    }

    /** The products offered on this page (priced by default, or specially for this customer). @return list<int> */
    protected function offeredProductIds(): array
    {
        return array_map(fn (string $key) => (int) (explode(':', $key, 2)[1] ?? 0), array_keys($this->catalogOptions('uom') + $this->catalogOptions('lorry')));
    }

    /**
     * The L, W and H of a Measurement row as [min, max] ranges and its weight; null where not entered. Create quotation
     * enters ranges (user, 28 Oct 2026); Create order enters one value each (user, 2 Nov 2026), so min = max.
     */
    protected function measurementRanges(array $item): array
    {
        $num = fn (string $key) => is_numeric($item[$key] ?? null) ? (float) $item[$key] : null;
        $range = fn (string $key) => $this->isQuote() ? [$num($key), $num($key.'_max')] : [$num($key), $num($key)];

        return [
            'l' => $range('length'),
            'w' => $range('width'),
            'h' => $range('height'),
            'kg' => $num('weight'),
        ];
    }

    /**
     * The size band of a Measurement row: the product of its sub-category whose limits the goods' L, W, H and weight
     * fit (see MeasurementBand); null while a size is missing (Create order: the size is optional, the line is then
     * named by the sub-category and its price keyed in).
     */
    public function measurementProduct(array $item): ?Uom
    {
        $sub = trim((string) ($item['sub_category'] ?? ''));
        $size = $this->measurementRanges($item);

        if ($sub === '' || $size['kg'] === null || in_array(null, [...$size['l'], ...$size['w'], ...$size['h']], true)) {
            return null;
        }

        return \App\Support\MeasurementBand::pick($size, Uom::query()
            ->whereIn('id', $this->offeredProductIds())
            ->where('category', Uom::MEASUREMENT)
            ->where('sub_category', $sub)
            ->get());
    }

    /** "10 – 20" (or "15" when both ends agree) for the size text. */
    protected static function rangeText(array $range): string
    {
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');

        return abs($range[0] - $range[1]) < 0.0001 ? $fmt($range[0]) : $fmt(min($range)).' – '.$fmt(max($range));
    }

    /** "Bundle · L 100 – 150 × W 100 × H 20 – 25 cm · 100 kg" once the product and its full size are entered. */
    protected function measurementSize(array $item): ?string
    {
        $sub = trim((string) ($item['sub_category'] ?? ''));
        $size = $this->measurementRanges($item);

        if ($sub === '' || $size['kg'] === null || in_array(null, [...$size['l'], ...$size['w'], ...$size['h']], true)) {
            return null;
        }

        return "{$sub} · L ".static::rangeText($size['l']).' × W '.static::rangeText($size['w']).' × H '.static::rangeText($size['h']).' cm · '.static::rangeText([$size['kg'], $size['kg']]).' kg';
    }

    /** The note under a Measurement row's size fields. */
    public function measurementNote(array $item): string
    {
        $sub = trim((string) ($item['sub_category'] ?? ''));
        $quote = $this->isQuote();

        if ($sub === '') {
            return $quote ? '' : 'Choose the product. Enter its size and weight for the list price, or key in the price.';
        }

        $size = $this->measurementRanges($item);
        $complete = $size['kg'] !== null && ! in_array(null, [...$size['l'], ...$size['w'], ...$size['h']], true);
        $matched = filled($item['catalog_key'] ?? null);

        if (! $complete) {
            if ($quote) {
                return $matched ? 'Size band: '.$item['item_name'].' · enter the L, W, H ranges and weight to check it.' : 'Optional: enter the L, W, H ranges (min – max) and weight to find the size band and its list price · or key in the price below.';
            }

            // Create order: L, W, H and the weight are optional (user, 26 Nov 2026)
            return 'Optional: enter L, W, H and the weight for the list price of the size band they fit · or key in the price.';
        }

        return $matched
            ? 'Size band: '.$item['item_name']
            : 'No '.$sub.' size band fits L '.static::rangeText($size['l']).' × W '.static::rangeText($size['w']).' × H '.static::rangeText($size['h']).' cm, '.static::rangeText([$size['kg'], $size['kg']]).' kg · key in the unit price, or check the size / choose another product.';
    }

    /** @return array<string, mixed> the working order as it is now */
    protected function snapshotActive(): array
    {
        return [
            'form' => $this->form,
            'pairs' => array_values($this->pairs),
            'pay_now' => $this->payNow,
            'billingAddresses' => $this->billingAddresses,
        ];
    }

    /** The working copies into $orders (the working order). */
    public function stashActive(): void
    {
        if ($this->form !== [] || $this->pairs !== []) {
            $this->orders[$this->activeOrder] = $this->snapshotActive();
        }
    }

    /** Work on order $index: its data into the working copies. */
    public function useOrder(int $index): void
    {
        if (! isset($this->orders[$index])) {
            return;
        }

        $order = $this->orders[$index];
        $this->activeOrder = $index;
        $this->form = $order['form'] ?? $this->formTemplate();
        $this->pairs = array_values($order['pairs'] ?? []);
        $this->payNow = (bool) ($order['pay_now'] ?? false);
        $this->billingAddresses = $order['billingAddresses'] ?? [];
        $this->previousCustomerPic = [];
    }

    /** Switch the working copies to another order (the current one kept in $orders first). */
    protected function switchToOrder(int $index): void
    {
        if ($index !== $this->activeOrder && isset($this->orders[$index])) {
            $this->stashActive();
            $this->useOrder($index);
        }
    }

    /** "orders.{n}.form.x" / "orders.{n}.pairs.i.x" → [n, 'form' | 'pairs' | …, the rest] */
    protected function orderKey(string $key): array
    {
        $parts = explode('.', $key, 3);

        return [(int) ($parts[0] ?? 0), (string) ($parts[1] ?? ''), (string) ($parts[2] ?? '')];
    }

    /** A field of order n is about to change: that order becomes the working one (section 1 remembers its old values). */
    public function updatingOrders(mixed $value, string $key): void
    {
        [$index, $section, $rest] = $this->orderKey($key);
        $this->switchToOrder($index);

        if ($section === 'form') {
            $this->updatingForm($value, $rest);
        }
    }

    /** A field of order n changed: the page logic of that field runs on the order, then it is kept in $orders. */
    public function updatedOrders(mixed $value, string $key): void
    {
        [$index, $section, $rest] = $this->orderKey($key);

        if (! isset($this->orders[$index])) {
            return;
        }

        // a change that arrives for a row (or a product of it) that is no longer there - its field was still on the
        // page while the rows moved - is dropped: Livewire has just made a stub of that row, which is not an order row
        if ($section === 'pairs' && preg_match('/^(\d+)(?:\.items\.(\d+))?/', $rest, $m)) {
            $row = $this->orders[$index]['pairs'][(int) $m[1]] ?? null;

            if (! is_array($row) || count($row) < 5) {
                unset($this->orders[$index]['pairs'][(int) $m[1]]);
                $this->orders[$index]['pairs'] = array_values($this->orders[$index]['pairs']);

                return;
            }

            if (isset($m[2]) && ! array_key_exists('item_name', (array) ($row['items'][(int) $m[2]] ?? []))) {
                unset($this->orders[$index]['pairs'][(int) $m[1]]['items'][(int) $m[2]]);
                $this->orders[$index]['pairs'][(int) $m[1]]['items'] = array_values($this->orders[$index]['pairs'][(int) $m[1]]['items']);

                return;
            }
        }

        // the new value is in $orders already: take the order as it now is
        $this->form = $this->orders[$index]['form'] ?? $this->form;
        $this->pairs = array_values($this->orders[$index]['pairs'] ?? $this->pairs);
        $this->activeOrder = $index;

        if ($section === 'form' && $rest !== '') {
            $this->updatedForm($value, $rest);
        } elseif ($section === 'pairs' && $rest !== '') {
            $this->updatedPairs($value, $rest);
        }

        $this->stashActive();
    }

    /** A button of order n (add / remove a block or product, consignor quick actions, remove a photo). */
    public function inOrder(int $index, string $method, mixed ...$arguments): void
    {
        $allowed = ['addPair', 'removePair', 'addItem', 'removeItem', 'addExtraCharge', 'removeExtraCharge', 'clearConsignor', 'useCustomerAsConsignor', 'removePhoto', 'addStop', 'removeStop', 'addPic', 'removePic', 'usePicList', 'addStopPic', 'removeStopPic', 'addDropPic', 'removeDropPic'];

        if (! in_array($method, $allowed, true) || ! isset($this->orders[$index])) {
            return;
        }

        $this->switchToOrder($index);
        // only the numbers are cast: the side ('pickup' / 'dropoff') of addStop / removeStop must stay a string
        // (it was cast to 0, so "+ Add address" on the consignee side added a pick-up stop; user, 10 Nov 2026)
        $this->{$method}(...array_map(fn ($a) => is_numeric($a) ? (int) $a : $a, $arguments));
        $this->stashActive();
    }

    /** "+ Add another order": a new order below the others (they stay open as they are). */
    public function addOrder(): void
    {
        if (! $this->canAddOrder()) {
            return;
        }

        $this->stashActive();
        $this->form = $this->formTemplate();
        $this->billingAddresses = [];
        $this->payNow = false;
        $this->pairs = [$this->pairTemplate()];
        $this->activeOrder = count($this->orders);
        $this->orders[] = $this->snapshotActive();
        $this->dispatch('og-order-opened', order: $this->activeOrder);
    }

    public function removeOrder(int $index): void
    {
        if ($this->isEditing() || count($this->orders) <= 1 || ! isset($this->orders[$index])) {
            return;
        }

        $this->stashActive();
        unset($this->orders[$index]);
        $this->orders = array_values($this->orders);
        $this->photoUploads = [];
        $this->useOrder(min($index, count($this->orders) - 1));
        $this->resetErrorBag();
    }

    /** "Pay now" of an order in the Amount summary: its Cash records are paid with the payment below on save. */
    public function togglePayOrder(int $index): void
    {
        if ($this->isEditing() || ! isset($this->orders[$index])) {
            return;
        }

        $this->switchToOrder($index);
        $this->payNow = ! $this->payNow && $this->cashRecordCount() > 0;
        $this->stashActive();
    }

    /**
     * "Confirm, pay & print" (client, 1 Nov 2026): the customer is at the counter with the goods, the store manager
     * has the prices — one click saves the order with every Cash record paid now (method Cash, today, unless the
     * Payment block says otherwise), so its Cash Bill is issued and its CSN created on save, then the order page
     * opens both documents to print. "Save order & prepare pricing" stays for orders priced later.
     */
    public function saveAndPrint(): ?string
    {
        // the new tab the click opened always gets an answer (user, 11 Nov 2026: it stayed on "Preparing the CSN…" when
        // the order was refused, e.g. no Cash record): the CSN PDF's address when one was created, else null and it
        // closes — returned to the click and sent as an event as well
        try {
            $this->confirmPayAndPrint();
        } finally {
            if ($this->printTabUrl !== null) {
                $this->dispatch('og-print-tab', url: $this->printTabUrl);
            } else {
                $this->dispatch('og-print-tab-cancel');
            }
        }

        return $this->printTabUrl;
    }

    protected function confirmPayAndPrint(): void
    {
        if ($this->isEditing() || $this->isQuote()) {
            $this->save();

            return;
        }

        $this->stashActive();

        // every payment term (client, 17 Nov 2026): the Cash records are paid now; Credit / Term and COD records pay
        // nothing at the counter and are confirmed, so their CSN (and the COD's Proforma) print at once
        foreach ($this->orders as $index => $order) {
            $this->orders[$index]['pay_now'] = collect($order['pairs'] ?? [])->where('order_type', OrderType::Cash->value)->isNotEmpty();
        }

        $this->useOrder($this->activeOrder);

        $this->payment['method'] = filled($this->payment['method'] ?? null) ? $this->payment['method'] : PaymentMethod::Cash->value;
        $this->payment['payment_date'] = filled($this->payment['payment_date'] ?? null) ? $this->payment['payment_date'] : now()->toDateString();
        $this->printAfterSave = true;
        $this->save();
    }

    /** The PDF the click's new tab opens after "Confirm, pay & print" (the first CSN created), null = none. */
    protected ?string $printTabUrl = null;

    /** Some order of the page is paid now. */
    public function paysAny(): bool
    {
        return collect($this->orders)->contains(fn (array $order) => $order['pay_now'] ?? false);
    }

    /**
     * The working order in figures (the Amount summary).
     *
     * @return array{customer: ?string, records: int, items: float, minimum: float, total: float, cash_total: float, cash_records: int, priced: bool, pay_now: bool, terms: list<string>}
     */
    public function orderSummary(): array
    {
        $totals = $this->pairTotals();
        $cash = 0.0;
        // each consignor & consignee record with its own amount (user, 9 Dec 2026: two records were one summed line)
        $rows = [];

        foreach ($this->pairs as $i => $pair) {
            $products = round(array_sum($totals['lines'][$i] ?? []), 2);
            $minimum = round((float) ($totals['minimums'][$i]['top_up'] ?? 0) + (float) ($totals['minimums'][$i]['extra_total'] ?? 0) + (float) ($totals['extras'][$i] ?? 0), 2);
            $tax = round((float) ($totals['taxes'][$i] ?? 0), 2);
            $rows[] = [
                'parties' => trim((string) ($pair['consignor_name'] ?? '')).' → '.trim((string) ($pair['consignee_name'] ?? '')),
                'term' => OrderType::tryFrom((string) ($pair['order_type'] ?? ''))?->getLabel(),
                'items' => $products,
                'minimum' => $minimum,
                'sst' => $tax,
                'total' => round($products + $minimum + $tax, 2),
            ];

            if (($pair['order_type'] ?? '') === OrderType::Cash->value) {
                $cash += array_sum($totals['lines'][$i] ?? []) + (float) ($totals['minimums'][$i]['top_up'] ?? 0) + (float) ($totals['minimums'][$i]['extra_total'] ?? 0) + (float) ($totals['extras'][$i] ?? 0) + (float) ($totals['taxes'][$i] ?? 0);
            }
        }

        return [
            'customer' => $this->customerName(),
            'records' => count($this->pairs),
            'rows' => $rows,
            'items' => $totals['items'],
            'minimum' => $totals['minimum'],
            'sst' => $totals['sst'],
            'total' => $totals['total'],
            'cash_total' => round($cash, 2),
            'cash_records' => $this->cashRecordCount(),
            'priced' => $this->showPrices(),
            'pay_now' => $this->payNow,
            'terms' => collect($this->pairs)->map(fn (array $pair) => OrderType::tryFrom((string) ($pair['order_type'] ?? ''))?->getLabel())->filter()->unique()->values()->all(),
        ];
    }

    /**
     * Every order of the page for the view: position, colour and figures. The working copies end on the order
     * they were on.
     *
     * @return list<array{index: int, number: int, color: string, tint: string, summary: array<string, mixed>}>
     */
    public function pageOrders(): array
    {
        $this->stashActive();
        $working = $this->activeOrder;
        $orders = [];

        foreach (array_keys($this->orders) as $index) {
            $this->useOrder($index);
            [$color, $tint] = self::ORDER_COLORS[$index % count(self::ORDER_COLORS)];
            $orders[] = [
                'index' => $index,
                'number' => $index + 1,
                'color' => $color,
                'tint' => $tint,
                'summary' => $this->orderSummary(),
            ];
        }

        $this->useOrder($working);

        return $orders;
    }

    /**
     * The orders paid now and their Cash amounts ("o0" → RM), as the Payment card lists them.
     *
     * @return array<string, float>
     */
    public function payDues(): array
    {
        $credit = $this->creditParts();

        // less the customer's extra money used on the order (user, 12 Dec 2026)
        return collect($this->fullPayDues())
            ->map(fn (float $due, string $key) => round($due - ($credit[$key] ?? 0), 2))
            ->all();
    }

    /** @return array<string, float> the orders paid now and their Cash amounts, before any extra money */
    protected function fullPayDues(): array
    {
        return collect($this->pageOrders())
            ->filter(fn (array $order) => ($order['summary']['pay_now'] ?? false) && ($order['summary']['priced'] ?? false))
            ->mapWithKeys(fn (array $order) => ['o'.$order['index'] => round((float) ($order['summary']['cash_total'] ?? 0), 2)])
            ->all();
    }

    /**
     * The extra money of voided orders the customers of the orders paid now have (CustomerCredit; user, 12 Dec 2026):
     * customer id => RM.
     *
     * @return array<int, float>
     */
    public function extraMoney(): array
    {
        $money = [];

        foreach (array_keys($this->fullPayDues()) as $key) {
            $customerId = (int) ($this->orders[(int) substr($key, 1)]['form']['customer_id'] ?? 0);

            if ($customerId && ! isset($money[$customerId])) {
                $money[$customerId] = \App\Domains\Billing\Models\CustomerCredit::availableFor($customerId);
            }
        }

        return array_filter($money, fn (float $amount) => $amount > 0);
    }

    /** With "Use the extra money" ticked: how much of it pays each order paid now ("o0" => RM), in order. */
    public function creditParts(): array
    {
        if (! ($this->payment['use_credit'] ?? false)) {
            return [];
        }

        $left = $this->extraMoney();
        $parts = [];

        foreach ($this->fullPayDues() as $key => $due) {
            $customerId = (int) ($this->orders[(int) substr($key, 1)]['form']['customer_id'] ?? 0);
            $part = round(min($due, $left[$customerId] ?? 0), 2);

            if ($part > 0) {
                $parts[$key] = $part;
                $left[$customerId] = round($left[$customerId] - $part, 2);
            }
        }

        return $parts;
    }

    /**
     * The amount received over the orders paid now (user, 21 Oct 2026, as Cash Bill Payment): blank = in full; less
     * = split as entered (an order paid less stays Pending payment, partly paid); more = change to give back.
     */
    public function paymentPlan(?array $dues = null): array
    {
        $dues ??= $this->payDues();
        $entered = $this->payment['amount_received'] ?? '';
        $received = is_numeric($entered) ? (float) $entered : array_sum($dues);

        return PaymentAllocation::plan($dues, $received, (array) ($this->payment['allocations'] ?? []));
    }

    /** Another amount received: its split over the orders starts again (in order). */
    public function updatedPayment(mixed $value, ?string $key = null): void
    {
        if ($key === 'amount_received') {
            $this->payment['allocations'] = [];
        }
    }

    /** Cash records of the open order (the payment recorded now pays them). */
    public function cashRecordCount(): int
    {
        return collect($this->pairs)->where('order_type', OrderType::Cash->value)->count();
    }

    /** @return array<string, string> */
    public function paymentMethodOptions(): array
    {
        // Cash, eWallet, Online Transfer, Cheque (client, 6 Dec 2026)
        return PaymentMethod::recordable();
    }

    public function removePaymentProof(int $index): void
    {
        unset($this->paymentProofs[$index]);
        $this->paymentProofs = array_values($this->paymentProofs);
    }

    public function getTitle(): string
    {
        return 'Create order for customer';
    }

    public function getHeading(): string
    {
        return '';
    }

    public static function getRelativeRouteName(): string
    {
        return 'orders.create';
    }

    /*
    |--------------------------------------------------------------------------
    | Page mode (the Edit order page reuses this page and its view)
    |--------------------------------------------------------------------------
    */

    public function isEditing(): bool
    {
        return false;
    }

    /**
     * Texts and links of the page chrome.
     *
     * @return array{back_url: string, back_label: string, crumb: string, title: string, sub: string, cancel_url: string, submit: string}
     */
    public function pageCopy(): array
    {
        return [
            'back_url' => Orders::getUrl(),
            'back_label' => '', // the path above leads to Orders (user, 4 Nov 2026)
            'crumb' => 'Orders / Admin assisted entry',
            'title' => 'Create order for customer',
            'sub' => 'Record the customer\'s instructions and prepare a quotation in the same record.',
            'cancel_url' => Orders::getUrl(),
            'submit' => 'Save order & prepare pricing →',
        ];
    }

    /** Customer, billing address, received through and payment term can be changed. */
    public function headerEditable(): bool
    {
        return true;
    }

    public function salespersonEditable(): bool
    {
        return true;
    }

    /** Offer the "No salesperson yet" choice. */
    public function allowNoSalesperson(): bool
    {
        return true;
    }

    public function showReceivedThrough(): bool
    {
        return true;
    }

    /** Offer the "— Not specified —" choice for Received through (it is optional). */
    public function receivedThroughClearable(): bool
    {
        return true;
    }

    public function canAddPair(): bool
    {
        return true;
    }

    public function canRemovePair(int $index): bool
    {
        return count($this->pairs) > 1;
    }

    public function isPairLocked(int $index): bool
    {
        return false;
    }

    /** The page only shows what was saved (an accepted quotation, CreateQuotation); the order forms never are. */
    public function isViewOnly(): bool
    {
        return false;
    }

    public function needsHeartbeat(): bool
    {
        return false;
    }

    /**
     * Files saved earlier for the whole order (before photos were kept per consignor & consignee block): shown
     * read-only on Edit order. A new order has none.
     *
     * @return list<array{name: string, url: ?string, is_image: bool}>
     */
    public function existingAttachments(): array
    {
        return [];
    }

    /** Records of this order, left out of a product's previous records (none while creating). @return list<int> */
    public function historyExcludedQuotationIds(): array
    {
        return [];
    }

    /*
    |--------------------------------------------------------------------------
    | Options
    |--------------------------------------------------------------------------
    */

    /** @return array<int|string, string> */
    public function customerOptions(): array
    {
        $selected = $this->form['customer_id'] ?? null;
        // inactive customers are not offered (user, 25 Oct 2026); the one already on the order stays
        $query = Customer::query()
            ->where(fn ($q) => $q->where('status', 'active')->when(filled($selected), fn ($q) => $q->orWhere('id', $selected)))
            ->orderBy('company_name');

        if ($companyId = CurrentCompany::id()) {
            $query->where('company_id', $companyId);
        }

        return $query->get()->mapWithKeys(fn (Customer $c) => [$c->id => trim(($c->code ? $c->code.' — ' : '').$c->company_name)])->all();
    }

    /**
     * The customer type tag shown beside each customer in the picker (as in the Orders list).
     *
     * @return array<int|string, array{label: string, tone: string}>
     */
    public function customerTypeTags(): array
    {
        return Customer::query()
            ->when(CurrentCompany::id(), fn ($query, $id) => $query->where('company_id', $id))
            ->get(['id', 'default_order_type', 'is_credit'])
            ->mapWithKeys(function (Customer $c) {
                $type = $c->customerType();

                return [$c->id => ['label' => $type->shortLabel(), 'tone' => $type === OrderType::Term ? 'credit' : $type->value]];
            })
            ->all();
    }

    /** @return array<int|string, string> */
    /**
     * The staff a quotation can name as its contact person (client, 6 Nov 2026): the active users of the current
     * branch (user, 6 Nov 2026: in KL only KL's people), customers excluded.
     */
    public function contactPersonOptions(): array
    {
        $branchId = CurrentCompany::branchId();

        return User::query()->where('is_active', true)
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'customer'))
            ->when($branchId, fn ($q) => $q->whereHas('branches', fn ($b) => $b->whereKey($branchId)))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /** HQ / super admin has no branch of their own: the order's branch (its prefix) is chosen on the page. */
    public function needsBranchChoice(): bool
    {
        $user = auth()->user();

        return $user && ! $user->sa_location_id && $user->isSuperadmin() && ! $this->isEditing();
    }

    /** @return array<int, string> every active branch, prefix first */
    public function branchChoiceOptions(): array
    {
        return SaLocation::query()->where('is_active', true)
            ->when($this->ownCompanyOnly(), fn ($q, $companyId) => $q->where('company_id', $companyId))
            ->orderBy('csn_prefix')->get()
            ->mapWithKeys(fn (SaLocation $l) => [$l->id => $l->csn_prefix.' — '.$l->name])->all();
    }

    /**
     * A company has several branches and a branch several stores (user, 9 Dec 2026): a super admin is offered every
     * company's salespersons and branches; any other user only those of the company opened. The id of that company
     * for such a user, null for a super admin. (The stores are the opened company's already: OrderFormOptions.)
     */
    protected function ownCompanyOnly(): ?int
    {
        return auth()->user()?->isSuperadmin() ? null : CurrentCompany::id();
    }

    public function salespersonOptions(): array
    {
        // every staff user with "Show in salesperson list" on, whatever the role (user, 28 Dec 2026); the role
        // stands behind the name of a salesperson or storekeeper (client, 8 Dec 2026)
        return User::query()->salespersonChoices()->with(['roles', 'saLocation'])->where('is_active', true)
            // not a super admin: the salespersons of the opened company only - by their branch, or by their company
            // access when they have no branch (user, 9 Dec 2026)
            ->when($this->ownCompanyOnly(), fn ($q, $companyId) => $q->where(fn ($w) => $w
                ->whereHas('saLocation', fn ($l) => $l->where('company_id', $companyId))
                ->orWhere(fn ($o) => $o->whereNull('sa_location_id')->whereHas('companies', fn ($c) => $c->whereKey($companyId)))))
            ->orderBy('name')->get()
            // the Staff ID is in the label so the list is searched by name or by staff ID (client, 16 Nov 2026); a
            // super admin is offered every branch's salespersons
            ->mapWithKeys(fn (User $u) => [$u->id => $u->name.(filled($u->login_id) ? ' ('.$u->login_id.')' : '').($u->saLocation ? ' · '.$u->saLocation->code : '').$u->orderHandlerRoleLabel()])
            ->all();
    }

    /** @return array<string, string> */
    public function receivedThroughOptions(): array
    {
        return CreateAdminOrder::RECEIVED_THROUGH;
    }

    /**
     * Payment terms by customer type (Customer::allowedOrderTypes()): a Credit / Term customer may order on
     * Credit / Term, COD or Cash; a COD customer on COD or Cash (client, 23 Nov 2026 - it was COD only); a Cash
     * customer on Cash only. All three until a customer is picked.
     *
     * @return array<string, string>
     */
    public function orderTypeOptions(): array
    {
        $customer = filled($this->form['customer_id'] ?? null) ? Customer::query()->find($this->form['customer_id']) : null;

        if (! $customer) {
            return OrderType::options();
        }

        return collect($this->orderTypesFor($customer))->mapWithKeys(fn (OrderType $type) => [$type->value => $type->getLabel()])->all();
    }

    /** @return list<OrderType> */
    /** Payment terms a block may have (the customer type's terms). */
    public function pairOrderTypeOptions(int $index): array
    {
        return $this->orderTypeOptions();
    }

    protected function orderTypesFor(Customer $customer): array
    {
        return $customer->allowedOrderTypes();
    }

    /** The payment term an order starts with: the selected customer's type when offered, else its first term (Cash without a customer). */
    protected function defaultOrderType(): string
    {
        $customer = filled($this->form['customer_id'] ?? null) ? Customer::query()->find($this->form['customer_id']) : null;

        if (! $customer) {
            return OrderType::Cash->value;
        }

        $allowed = $this->orderTypesFor($customer);
        $type = $customer->customerType();

        return (in_array($type, $allowed, true) ? $type : ($allowed[0] ?? OrderType::Cash))->value;
    }

    /** Consignor toggle: Pick up (collected from the consignor) or Store (brought to an O&G branch). @return array<string, string> */
    public function serviceTypeOptions(): array
    {
        // the consignor brings the goods to a store = "Customer Drop Off" (user, 28 Oct 2026)
        return [ServiceType::Pickup->value => 'Pickup', ServiceType::Store->value => 'Customer Drop Off'];
    }

    /** @return array<string, string> */
    public function dropOffTypeOptions(): array
    {
        return \App\Support\DropOffTypes::options();
    }

    /**
     * Stores (Master Data → Stores) for the consignor's Store mode, each with its address / From / PIC line; a
     * store already chosen on a block stays listed.
     *
     * @return array<int, array{label: string, sub: string}>
     */
    public function storeOptions(): array
    {
        return OrderFormOptions::storeOptions(array_column($this->pairs, 'store_id'));
    }

    /**
     * What the page shows of the chosen store: its branch, address, PIC and contact number, and where to edit it.
     *
     * @return array{name: string, branch: string, address: string, pic: string, phone: string, edit_url: ?string}|null
     */
    public function storeInfo(mixed $storeId): ?array
    {
        $store = filled($storeId) ? Store::query()->with('branch')->find($storeId) : null;

        if (! $store) {
            return null;
        }

        try {
            $editUrl = StoreResource::getUrl('edit', ['record' => $store]);
        } catch (Throwable) {
            $editUrl = null;
        }

        return [
            'name' => (string) $store->name,
            'branch' => (string) ($store->branch?->name ?? ''),
            // a store without an address of its own uses its branch's (user, 28 Oct 2026)
            'address' => trim((string) $store->address) ?: trim((string) ($store->branch?->address ?? '')),
            'address_from_branch' => trim((string) $store->address) === '' && trim((string) ($store->branch?->address ?? '')) !== '',
            'pic' => trim((string) $store->pic_name),
            'phone' => trim((string) $store->pic_phone),
            'edit_url' => $editUrl,
        ];
    }

    /** @return array<int, string> */
    public function locationOptions(): array
    {
        return OrderFormOptions::locationOptions();
    }

    /** The "From" list: for the KL branch Klang Valley instead of the areas inside it (user, 10 Nov 2026). @return array<int, string> */
    public function fromLocationOptions(): array
    {
        return OrderFormOptions::fromLocationOptions(\App\Support\CurrentCompany::branch()?->code);
    }

    /** @return array<int|string, string> */
    public function addressOptions(): array
    {
        return OrderFormOptions::customerAddressOptions(filled($this->form['customer_id'] ?? null) ? (string) $this->form['customer_id'] : null);
    }

    /** @return array<string, string> */
    public function catalogOptions(string $type): array
    {
        // the selected customer's own special-price products are offered too
        return app(QuotationPricingLookup::class)->catalogOptionsForType($type ?: 'uom', $this->pricingCustomerId());
    }

    /** Create quotation reuses this page (CreateQuotation). */
    public function isQuote(): bool
    {
        return false;
    }

    /** The quotation's number (Create quotation, when editing one). */
    public function quoteNumber(): ?string
    {
        return null;
    }

    /** The customer whose special prices fill the price boxes (Create quotation: none, the default price). */
    protected function pricingCustomerId(): ?int
    {
        return $this->selectedCustomerId();
    }

    protected function selectedCustomerId(): ?int
    {
        return filled($this->form['customer_id'] ?? null) ? (int) $this->form['customer_id'] : null;
    }

    /** @return list<string> */
    public function consignorSuggestions(): array
    {
        return array_values($this->customerOptions());
    }

    /** The Consignor dropdown: the company's active customers by name (searchable, as the Customer field). @return list<string> */
    public function consignorNames(): array
    {
        return Customer::query()
            ->where('status', 'active')
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->orderBy('company_name')
            ->distinct()
            ->pluck('company_name')
            ->filter()
            ->values()
            ->all();
    }

    public function customerName(): ?string
    {
        return filled($this->form['customer_id'] ?? null) ? Customer::query()->whereKey($this->form['customer_id'])->value('company_name') : null;
    }

    public function showPrices(): bool
    {
        return filled($this->form['salesperson_id'] ?? null);
    }

    /*
    |--------------------------------------------------------------------------
    | Form behaviour
    |--------------------------------------------------------------------------
    */

    /** @return array<string, mixed> */
    /** The store a Customer Drop Off starts on: the admin's own branch's (client, 17 Nov 2026), else the only store of the order's branch. */
    protected function defaultStoreId(): ?int
    {
        $own = auth()->user()?->sa_location_id
            ? Store::query()->active()->where('sa_location_id', auth()->user()->sa_location_id)->orderBy('id')->value('id')
            : null;
        $branchStores = Store::query()->active()->where('branch_id', CurrentCompany::branchId())->pluck('id');

        return $own ?: ($branchStores->count() === 1 ? (int) $branchStores->first() : null);
    }

    protected function pairTemplate(): array
    {
        $consignor = filled($this->form['customer_id'] ?? null) ? OrderFormOptions::consignorStateForCustomer((string) $this->form['customer_id']) : [];

        $pair = [
            // a saved consignor / consignee picked for the block (Master Data → Consignor / Consignee)
            'consignor_party_id' => '',
            'consignee_party_id' => '',
            // consignor: starts as the customer (optional: cleared, it is saved blank)
            'consignor_name' => $this->customerName() ?? '',
            // the block's own payment term (selector beside Remove), starting as the customer's type
            'order_type' => $this->defaultOrderType(),
            // Pickup (collected from the consignor) or Store (the consignor brings the goods to a store, Master Data → Stores);
            // a new order starts on Customer Drop Off (client, 26 Nov 2026), its store and From set below
            'service_type' => ServiceType::Pickup->value,
            'store_id' => '',
            'from_location_id' => $consignor['from_location_id'] ?? '',
            // the consignor starts as the customer: its PIC and contact number are section 1's
            'consignor_pic_name' => trim((string) ($this->form['customer_pic_name'] ?? '')),
            'consignor_pic_phone' => trim((string) ($this->form['customer_pic_phone'] ?? '')),
            // saved customer address id, OrderFormOptions::NEW_ADDRESS (typed in pickup_location) or blank
            'pickup_preset' => $consignor['pickup_location_preset'] ?? '',
            'pickup_location' => $consignor['pickup_location'] ?? '',
            // the Postcode and State boxes under an address show what Master Data keeps for it (client, 21 Dec 2026)
            'pickup_postcode' => $consignor['pickup_postcode'] ?? '',
            'pickup_city' => $consignor['pickup_city'] ?? '',
            'pickup_state' => $consignor['pickup_state'] ?? '',
            'consignee_name' => '',
            'to_location_id' => '',
            'consignee_pic_name' => '',
            'consignee_pic_phone' => '',
            // more PICs on each side (user, 10 Nov 2026): [{name, phone}], saved with the first as "A / B"
            'consignor_pics_extra' => [],
            'consignee_pics_extra' => [],
            // saved customer address id, OrderFormOptions::NEW_ADDRESS (typed in drop_off_location) or blank
            'drop_off_preset' => '',
            'drop_off_location' => '',
            'drop_off_type' => DropOffType::Default->value,
            // below the minimum charge, approved by a director (user, 19 Dec 2026): no "Minimum charge" line
            'no_minimum' => false,
            // forklift, manpower ... a name and an amount each (client, 21 Dec 2026)
            'extra_charges' => [],
            // Deliver (to the consignee's address) or Store (to one of the company's stores, the customer collects), user 27 Oct 2026
            'consignee_mode' => 'deliver',
            'consignee_store_id' => '',
            'customer_do_number' => '',
            // several pick-up / drop-off locations, each with its own DO number (user, 27 Oct 2026)
            'multi_pickup' => false,
            'pickup_stops' => [],
            'multi_dropoff' => false,
            'dropoff_stops' => [],
            'expected_delivery_date' => '',
            // the day the goods are picked up (client, 18 Nov 2026): today to start (client, 27 Nov 2026; was tomorrow),
            // not before today
            'pickup_date' => today()->toDateString(),
            // Create quotation: the extra charges of the product, on top of its pick-up minimum (user, 25 Nov 2026)
            'extra_charge' => '',
            // the lorry, when it is known already (client, 23 Nov 2026); blank = assigned later in CSN management
            'lorry_id' => '',
            // the transfer code (its letter) picked in the window on create (user, 10 Dec 2026); blank = none
            'transfer_code' => '',
            // a lorry and a transfer code per CSN of the record (client, 16 Dec 2026): rows as csnRows() lists them
            'csn_assign' => [],
            // Driver notes (printed on the CSN) and Admin notes (internal), user 27 Oct 2026
            'instructions' => '',
            'admin_notes' => '',
            'items' => [$this->itemTemplate()],
        ];

        // a new order starts as a Customer Drop Off on the default store, the consignee as Deliver (client, 26 Nov
        // 2026); a quotation has no consignor side. The consignor's own pickup is kept for a switch back to Pickup.
        // Always Customer Drop Off (client, 27 Nov 2026: it still opened on Pick Up where the branch has several
        // stores and the user none of their own): then the store is left to choose.
        if (! $this->isQuote()) {
            $pair['pickup_from_location_id'] = (string) ($pair['from_location_id'] ?? '');
            $pair['pickup_restore'] = ['preset' => (string) ($pair['pickup_preset'] ?? ''), 'location' => (string) ($pair['pickup_location'] ?? '')];
            $pair['service_type'] = ServiceType::Store->value;

            if ($storeId = $this->defaultStoreId()) {
                $pair['store_id'] = (string) $storeId;
                $store = OrderFormOptions::storeDefaults($pair['store_id']);

                if (($store['from_location_id'] ?? '') !== '') {
                    $pair['from_location_id'] = $store['from_location_id'];
                }
            }
        }

        return $pair;
    }

    /** @return array<string, mixed> */
    protected function itemTemplate(): array
    {
        return [
            'line_type' => 'uom', 'catalog_key' => '', 'item_name' => '', 'uom' => '', 'quantity' => 1,
            // the product type first (Measurement / Item / Lorry, user 21 Oct 2026); a Measurement product is its
            // sub-category with the goods' size and weight: the size band they fit is the product priced
            'kind' => '', 'sub_category' => '', 'size_band' => '', 'base_item' => '', 'length' => '', 'length_max' => '', 'width' => '', 'width_max' => '', 'height' => '', 'height_max' => '', 'weight' => '',
            // a Measurement row whose size no band fits: named by its size, the price keyed in
            'no_band' => false,
            'unit_price' => null, 'tier' => null, 'source' => null, 'available' => null,
            // the unit price box: the special / default price filled in, editable (price_edited once changed)
            'manual_price' => '', 'price_edited' => false,
            // the line total keyed in, kept as keyed (client, 6 Dec 2026); '' = the unit price x the quantity
            'fixed_total' => '',
            // photos of this product: picked on the page (not saved yet) / already saved on the record
            'photos' => [], 'existing_photos' => [],
        ];
    }

    /** Runs before the new value is set: remembers which customer the billing address on the page belongs to. */
    public function updatingForm(mixed $value, ?string $key = null): void
    {
        // the PIC / contact number before this change: consignor fields still holding it follow the new value
        if (in_array($key, ['customer_pic_name', 'customer_pic_phone'], true)) {
            $this->previousCustomerPic[$key] = trim((string) ($this->form[$key] ?? ''));
        }

        if ($key === 'customer_id' && $this->outgoingCustomerId === null) {
            $this->outgoingCustomerId = (string) ($this->form['customer_id'] ?? '');
        }
    }

    public function updatedForm($value, string $key): void
    {
        if ($key === 'customer_address') {
            // remembered per customer when the customer changes (below), not here: a typed address can arrive in
            // the same request as the new customer, and is the outgoing customer's
            return;
        }

        // "+ Type a new PIC" picked (user, 10 Nov 2026): the PIC becomes a text box, blank
        if ($key === 'customer_pic_name' && $value === '__type__') {
            $this->form['customer_pic_name'] = '';
            $this->form['customer_pic_typed'] = true;

            return;
        }

        if (preg_match('/^customer_pics_extra\.(\d+)\.name$/', $key, $m) && $value === '__type__') {
            $this->form['customer_pics_extra'][(int) $m[1]]['name'] = '';
            $this->form['customer_pics_extra'][(int) $m[1]]['typed'] = true;

            return;
        }

        if (in_array($key, ['customer_pic_name', 'customer_pic_phone'], true)) {
            $previous = [$key => $this->previousCustomerPic[$key] ?? ''];

            // a saved PIC of the customer picked by name (user, 10 Nov 2026): its contact number comes with it
            if ($key === 'customer_pic_name' && ($phone = $this->savedPicPhone((string) $value)) !== null) {
                $previous['customer_pic_phone'] = trim((string) ($this->form['customer_pic_phone'] ?? ''));
                $this->form['customer_pic_phone'] = $phone;
            }

            $this->syncConsignorPic($previous);

            return;
        }

        if (preg_match('/^customer_pics_extra\.(\d+)\.name$/', $key, $m) && ($phone = $this->savedPicPhone((string) $value)) !== null) {
            $this->form['customer_pics_extra'][(int) $m[1]]['phone'] = $phone;

            return;
        }

        if ($key === 'customer_id') {
            $previousPic = [
                'customer_pic_name' => trim((string) ($this->form['customer_pic_name'] ?? '')),
                'customer_pic_phone' => trim((string) ($this->form['customer_pic_phone'] ?? '')),
            ];
            $consignor = filled($value) ? OrderFormOptions::consignorStateForCustomer((string) $value) : [];
            $name = $this->customerName() ?? '';
            $knownNames = Customer::query()->pluck('company_name')->all();

            // the address on the page (every value of this request is already set) is the outgoing customer's
            $outgoing = (string) $this->outgoingCustomerId;
            $this->outgoingCustomerId = null;

            if ($outgoing !== '' && $outgoing !== (string) $value) {
                $this->billingAddresses[$outgoing] = (string) ($this->form['customer_address'] ?? '');
            }

            // billing address: the one already entered for this customer, else the customer's saved address
            $this->form['customer_address'] = filled($value)
                ? (string) ($this->billingAddresses[(string) $value] ?? ($consignor['customer_address'] ?? ''))
                : '';
            // the customer's person in charge and contact number (and the consignors' that still had the old ones)
            // its Postcode and State boxes: the customer's own in Master Data (client, 21 Dec 2026)
            $this->form['customer_postcode'] = (string) ($consignor['customer_postcode'] ?? '');
            $this->form['customer_city'] = (string) ($consignor['customer_city'] ?? '');
            $this->form['customer_state'] = (string) ($consignor['customer_state'] ?? '');
            $this->form['customer_pic_name'] = (string) ($consignor['attention'] ?? '');
            $this->form['customer_pic_phone'] = (string) ($consignor['customer_pic_phone'] ?? '');
            // another customer: its own PICs (the extra rows of the previous one go), picked from its list
            $this->form['customer_pic_typed'] = false;
            $this->form['customer_pics_extra'] = [];
            $this->syncConsignorPic($previousPic);

            foreach ($this->pairs as &$pair) {
                // keep a consignor the user typed; replace the default (a customer name) when the customer changes.
                // A consignor cleared on purpose stays blank; only the first customer picked fills an empty one.
                if (in_array($pair['consignor_name'] ?? null, $knownNames, true) || (blank($pair['consignor_name'] ?? null) && $outgoing === '')) {
                    $pair['consignor_name'] = $name;
                }

                // a drop-off picked from the outgoing customer's saved addresses stays as typed text (new address)
                if (! in_array((string) ($pair['drop_off_preset'] ?? ''), ['', OrderFormOptions::NEW_ADDRESS], true)) {
                    $pair['drop_off_preset'] = filled($pair['drop_off_location'] ?? null) ? OrderFormOptions::NEW_ADDRESS : '';
                }
                // a Store block keeps its store and the From that came with it (a switch back to Pickup takes the new customer's)
                // (and its pickup location: the store's address; a switch back to Pickup takes the new customer's)
                if (($pair['service_type'] ?? ServiceType::Pickup->value) !== ServiceType::Store->value) {
                    $pair['from_location_id'] = $consignor['from_location_id'] ?? '';
                    $pair['pickup_preset'] = $consignor['pickup_location_preset'] ?? '';
                    $pair['pickup_location'] = $consignor['pickup_location'] ?? '';
                    $pair['pickup_postcode'] = $consignor['pickup_postcode'] ?? '';
                    $pair['pickup_city'] = $consignor['pickup_city'] ?? '';
                    $pair['pickup_state'] = $consignor['pickup_state'] ?? '';
                } else {
                    $pair['pickup_from_location_id'] = $consignor['from_location_id'] ?? '';
                    $pair['pickup_restore'] = ['preset' => $consignor['pickup_location_preset'] ?? '', 'location' => $consignor['pickup_location'] ?? ''];
                    // a Customer Drop Off has the consignor's own address too (user, 3 Nov 2026): the page opens on
                    // Customer Drop Off, so the address of the customer picked was left empty (user, 2 Dec 2026). The
                    // From stays the store's
                    $pair['pickup_preset'] = $consignor['pickup_location_preset'] ?? '';
                    $pair['pickup_location'] = $consignor['pickup_location'] ?? '';
                    $pair['pickup_postcode'] = $consignor['pickup_postcode'] ?? '';
                    $pair['pickup_city'] = $consignor['pickup_city'] ?? '';
                    $pair['pickup_state'] = $consignor['pickup_state'] ?? '';
                }
            }
            unset($pair);

            // the payment term starts as the customer's type (Cash, COD or Credit / Term): each block that still had
            // the previous customer's default, or a term this customer does not offer, takes the new default
            $previousType = (string) ($this->form['order_type'] ?? '');
            $this->form['order_type'] = $this->defaultOrderType();

            foreach (array_keys($this->pairs) as $index) {
                if ($this->isPairLocked($index)) {
                    continue;
                }

                $term = (string) ($this->pairs[$index]['order_type'] ?? '');

                if ($term === '' || $term === $previousType || ! array_key_exists($term, $this->pairOrderTypeOptions($index))) {
                    $this->pairs[$index]['order_type'] = $this->form['order_type'];
                }
            }

            $this->refreshAllPrices();
        }

        if ($key === 'salesperson_id') {
            // the Branch beside it follows the salesperson's own branch (user, 9 Dec 2026); it can still be
            // changed afterwards
            $branch = filled($value) && $this->needsBranchChoice() ? User::query()->whereKey((int) $value)->value('sa_location_id') : null;

            if ($branch && array_key_exists((int) $branch, $this->branchChoiceOptions())) {
                $this->form['sa_location_id'] = (string) $branch;
            }

            $this->refreshAllPrices();
        }
    }

    public function updatedPairs($value, string $key): void
    {
        // consignee Store (user, 27 Oct 2026): the store's address is the drop-off location and its area the To location
        // "Multiple pick-up / drop-off" switched on: the stops start as this record's pick-up and drop-off (with its DO number)
        if (preg_match('/^(\d+)\.multi_(pickup|dropoff)$/', $key, $m)) {
            $index = (int) $m[1];
            $side = $m[2];
            $pair = &$this->pairs[$index];

            // one side at a time (user, 3 Nov 2026): several pick-up addresses or several consignees, not both. The other
            // side's rows are kept (user, 10 Nov 2026): ticking it back shows what was typed; a side's rows are only
            // saved while its box is ticked (OrderStops::merge)
            if (! empty($pair['multi_'.$side])) {
                $other = $side === 'pickup' ? 'dropoff' : 'pickup';
                $pair['multi_'.$other] = false;
            }

            // ticked: the side's first extra address starts empty (user, 11 Nov 2026: no address copied in from the record)
            if (! empty($pair['multi_'.$side]) && empty($pair[$side.'_stops'])) {
                $pair[$side.'_stops'] = [\App\Support\OrderStops::blank($side === 'pickup' ? \App\Support\OrderStops::PICKUP : \App\Support\OrderStops::DROPOFF)];
            } elseif (empty($pair['multi_pickup']) && empty($pair['multi_dropoff']) && blank($pair['customer_do_number'] ?? null)) {
                $pair['customer_do_number'] = (string) (\App\Support\OrderStops::doNumbers([...($pair['pickup_stops'] ?? []), ...($pair['dropoff_stops'] ?? [])])[0] ?? '');
            }

            unset($pair);

            return;
        }

        if (preg_match('/^(\d+)\.(consignee_mode|consignee_store_id)$/', $key, $m)) {
            $index = (int) $m[1];
            $pair = &$this->pairs[$index];
            $before = OrderFormOptions::storeDefaults($pair['consignee_store_id'] ?? null);

            if (($pair['consignee_mode'] ?? '') !== 'store') {
                // back to Deliver: what the store filled in is cleared
                if ($before && trim((string) ($pair['drop_off_location'] ?? '')) === $before['pickup_location']) {
                    $pair['drop_off_location'] = '';
                }

                $pair['consignee_store_id'] = '';
                unset($pair);
                $this->refreshPairPrices($index);

                return;
            }

            if (blank($pair['consignee_store_id'] ?? null)) {
                $stores = Store::query()->active()->where('branch_id', CurrentCompany::branchId())->pluck('id');
                $pair['consignee_store_id'] = $stores->count() === 1 ? (string) $stores->first() : '';
            }

            if ($store = OrderFormOptions::storeDefaults($pair['consignee_store_id'] ?? null)) {
                $pair['drop_off_location'] = $store['pickup_location'];

                if ($store['from_location_id'] !== '') {
                    $pair['to_location_id'] = $store['from_location_id'];
                }
            }

            unset($pair);
            $this->refreshPairPrices($index);

            return;
        }

        if (preg_match('/^(\d+)\.(service_type|store_id)$/', $key, $m)) {
            $index = (int) $m[1];
            $pair = &$this->pairs[$index];
            $store = OrderFormOptions::storeDefaults($pair['store_id'] ?? null);

            if (($pair['service_type'] ?? '') !== ServiceType::Store->value) {
                $pair['service_type'] = ServiceType::Pickup->value;

                // back to Pickup: what still came from the store returns to the Pickup values (the From and pickup
                // location before Store was chosen, else the customer's defaults); anything changed by hand stays
                if ($m[2] === 'service_type' && $store) {
                    $customer = OrderFormOptions::consignorStateForCustomer(filled($this->form['customer_id'] ?? null) ? (string) $this->form['customer_id'] : null);

                    if ((string) ($pair['from_location_id'] ?? '') === $store['from_location_id']) {
                        $pair['from_location_id'] = array_key_exists('pickup_from_location_id', $pair)
                            ? (string) $pair['pickup_from_location_id']
                            : (string) ($customer['from_location_id'] ?? '');
                    }

                    if (trim((string) ($pair['pickup_location'] ?? '')) === $store['pickup_location']) {
                        $restore = $pair['pickup_restore'] ?? ['preset' => $customer['pickup_location_preset'] ?? '', 'location' => $customer['pickup_location'] ?? ''];
                        $pair['pickup_preset'] = (string) ($restore['preset'] ?? '');
                        $pair['pickup_location'] = (string) ($restore['location'] ?? '');
                    }

                    foreach (['consignor_pic_name', 'consignor_pic_phone'] as $field) {
                        if ($store[$field] !== '' && trim((string) ($pair[$field] ?? '')) === $store[$field]) {
                            $pair[$field] = '';
                        }
                    }
                }

                unset($pair['pickup_from_location_id'], $pair['pickup_restore']);

                return;
            }

            if ($m[2] === 'service_type') {
                // remember the Pickup From and pickup location (before the store's replace them) for a switch back
                if (! array_key_exists('pickup_from_location_id', $pair)) {
                    $pair['pickup_from_location_id'] = (string) ($pair['from_location_id'] ?? '');
                }

                if (! array_key_exists('pickup_restore', $pair)) {
                    $pair['pickup_restore'] = ['preset' => (string) ($pair['pickup_preset'] ?? ''), 'location' => (string) ($pair['pickup_location'] ?? '')];
                }

                // no store picked yet: the store of the admin's own branch (client, 17 Nov 2026: a KL warehouse admin
                // starts on the KL warehouse), else the only store of the order's branch; it can be changed
                if (! $store) {
                    $default = $this->defaultStoreId();

                    if ($default) {
                        $pair['store_id'] = (string) $default;
                        $store = OrderFormOptions::storeDefaults($pair['store_id']);
                    }
                }
            }

            // a Customer Drop Off: the store is picked on the form (user, 10 Nov 2026); the consignor's own address,
            // PIC and contact are used (user, 3 Nov 2026). The From is the store's area (client, 17 Nov 2026: the KL
            // warehouse gives Kuala Lumpur) and can be changed
            if ($store) {
                $pair['legacy_store_branch_id'] = '';

                if ($store['from_location_id'] !== '') {
                    $pair['from_location_id'] = $store['from_location_id'];
                    unset($pair);
                    $this->refreshPairPrices($index);
                }
            }

            return;
        }

        // the Consignor Address typed or changed: the From follows it (client, 18 Nov 2026)
        if (preg_match('/^(\d+)\.pickup_location$/', $key, $m)) {
            $this->fromFollowsAddress((int) $m[1]);

            return;
        }

        // a saved consignee picked on Consignee 2, 3... (user, 9 Dec 2026): its name, PIC, telephone and address fill
        // that consignee's box; they can still be changed
        if (preg_match('/^(\d+)\.dropoff_stops\.(\d+)\.party_id$/', $key, $m)) {
            $party = filled($value)
                ? ConsignorConsignee::query()->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))->find($value)
                : null;

            if ($party && isset($this->pairs[(int) $m[1]]['dropoff_stops'][(int) $m[2]])) {
                $this->pairs[(int) $m[1]]['dropoff_stops'][(int) $m[2]] = array_merge($this->pairs[(int) $m[1]]['dropoff_stops'][(int) $m[2]], [
                    'name' => (string) $party->name,
                    'pic_name' => (string) $party->pic_name,
                    'pic_phone' => (string) $party->phone,
                    'location' => $party->fullAddress(),
                    // its Postcode and State boxes: the consignee's own in Master Data (client, 21 Dec 2026)
                    'postcode' => trim((string) $party->postcode),
                    'city' => trim((string) $party->city),
                    'state' => (string) (\App\Support\MalaysiaStates::name($party->state) ?? ''),
                    // its To, found as Consignee 1's: the area named in the address, else the consignee's saved area
                    'location_id' => (string) (OrderFormOptions::areaIdFromAddress($party->address, CurrentCompany::branch()?->code, destination: true)
                        ?? ($party->location_id ?: '')),
                ]);
            } elseif (blank($value) && isset($this->pairs[(int) $m[1]]['dropoff_stops'][(int) $m[2]])) {
                // none picked: that consignee has no name any more, as on Consignee 1
                $this->pairs[(int) $m[1]]['dropoff_stops'][(int) $m[2]]['name'] = '';
            }

            return;
        }

        // a saved consignor / consignee (user, 21 Oct 2026): its name, address, PIC, telephone and area fill the block
        if (preg_match('/^(\d+)\.(consignor_party_id|consignee_party_id)$/', $key, $m)) {
            $index = (int) $m[1];
            $party = filled($value)
                ? ConsignorConsignee::query()->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))->find($value)
                : null;

            if (! $party || ! isset($this->pairs[$index])) {
                // none picked: the block has no consignor / consignee name any more
                if (blank($value) && isset($this->pairs[$index])) {
                    $this->pairs[$index][$m[2] === 'consignor_party_id' ? 'consignor_name' : 'consignee_name'] = '';
                }

                return;
            }

            $pair = &$this->pairs[$index];

            if ($m[2] === 'consignor_party_id') {
                $pair['consignor_name'] = $party->name;
                $pair['consignor_pic_name'] = (string) ($party->pic_name ?? $pair['consignor_pic_name'] ?? '');
                $pair['consignor_pic_phone'] = (string) ($party->phone ?? $pair['consignor_pic_phone'] ?? '');

                // the consignor's address on a Pickup and on a Customer Drop Off alike (user, 3 Nov 2026); the area
                // only on a Pickup (a Customer Drop Off keeps the store's From)
                if (filled($party->address)) {
                    $pair['pickup_preset'] = OrderFormOptions::NEW_ADDRESS;
                    $pair['pickup_location'] = $party->fullAddress();
                    // its Postcode and State boxes: the consignor's own in Master Data (client, 21 Dec 2026)
                    $pair['pickup_postcode'] = trim((string) $party->postcode);
                    $pair['pickup_city'] = trim((string) $party->city);
                    $pair['pickup_state'] = (string) (\App\Support\MalaysiaStates::name($party->state) ?? '');
                }

                if (($pair['service_type'] ?? '') !== ServiceType::Store->value && $party->location_id) {
                    $pair['from_location_id'] = (string) $party->location_id;
                }

                // a consignor saved without an area: the area named in its address (client, 18 Nov 2026)
                unset($pair);

                if (! $party->location_id) {
                    $this->fromFollowsAddress($index);
                }

                return;
            }

            $pair['consignee_name'] = $party->name;
            $pair['consignee_pic_name'] = (string) ($party->pic_name ?? $pair['consignee_pic_name'] ?? '');
            $pair['consignee_pic_phone'] = (string) ($party->phone ?? $pair['consignee_pic_phone'] ?? '');

            // the address and area only on a Deliver (a Self Collection keeps the store's, user 28 Oct 2026)
            $deliver = ($pair['consignee_mode'] ?? 'deliver') !== 'store';

            if ($deliver && filled($party->address)) {
                $pair['drop_off_preset'] = OrderFormOptions::NEW_ADDRESS;
                $pair['drop_off_location'] = $party->fullAddress();
                $pair['drop_off_postcode'] = trim((string) $party->postcode);
                $pair['drop_off_city'] = trim((string) $party->city);
                $pair['drop_off_state'] = (string) (\App\Support\MalaysiaStates::name($party->state) ?? '');
            }

            // the To: the area named in the consignee's address (user, 10 Dec 2026: an address in Sungai Buloh
            // showed the saved area Kuala Lumpur); an address that names none: the consignee's saved area. It can
            // still be changed.
            $area = OrderFormOptions::areaIdFromAddress($party->address, CurrentCompany::branch()?->code, destination: true)
                ?? ($party->location_id ? (string) $party->location_id : null);

            if ($deliver && filled($area) && (string) $area !== (string) ($pair['to_location_id'] ?? '')) {
                $pair['to_location_id'] = (string) $area;
                unset($pair);
                $this->refreshPairPrices($index);
            }

            return;
        }

        if (preg_match('/^(\d+)\.(pickup_preset|drop_off_preset|to_location_id|drop_off_type)$/', $key, $m)) {
            $index = (int) $m[1];
            $pair = &$this->pairs[$index];

            if ($m[2] === 'pickup_preset') {
                $before = $pair['pickup_location'] ?? '';

                if ($value === OrderFormOptions::NEW_ADDRESS) {
                    // "New address…": start from an empty line unless the text was already typed by hand
                    $customerId = filled($this->form['customer_id'] ?? null) ? (string) $this->form['customer_id'] : null;

                    if (OrderFormOptions::pickupPresetFor($customerId, $pair['pickup_location_full'] ?? $pair['pickup_location'] ?? '') !== OrderFormOptions::NEW_ADDRESS) {
                        $pair['pickup_location'] = '';
                    }
                } else {
                    $address = filled($value) ? CustomerAddress::query()->find($value) : null;
                    $pair['pickup_location'] = $address ? $this->formatAddress($address) : '';
                }

                // another address: its own postcode, city and state in the boxes, not the previous one's
                if (($pair['pickup_location'] ?? '') !== $before) {
                    unset($pair['pickup_postcode'], $pair['pickup_city'], $pair['pickup_state'], $pair['pickup_location_full']);
                }

                unset($pair);
                $this->fromFollowsAddress($index);
            } elseif ($m[2] === 'drop_off_preset') {
                $before = $pair['drop_off_location'] ?? '';

                // same picker as the pickup location: a saved address, or "New address…" typed below it
                if ($value === OrderFormOptions::NEW_ADDRESS) {
                    $customerId = filled($this->form['customer_id'] ?? null) ? (string) $this->form['customer_id'] : null;

                    if (OrderFormOptions::pickupPresetFor($customerId, $pair['drop_off_location_full'] ?? $pair['drop_off_location'] ?? '') !== OrderFormOptions::NEW_ADDRESS) {
                        $pair['drop_off_location'] = '';
                    }
                } else {
                    $address = filled($value) ? CustomerAddress::query()->find($value) : null;

                    if ($address) {
                        $pair['consignee_name'] = $address->label ?: $pair['consignee_name'];
                    }

                    $pair['drop_off_location'] = $address ? $this->formatAddress($address) : '';
                }

                if (($pair['drop_off_location'] ?? '') !== $before) {
                    unset($pair['drop_off_postcode'], $pair['drop_off_city'], $pair['drop_off_state'], $pair['drop_off_location_full']);
                }
            } else {
                $this->refreshPairPrices($index);
            }

            return;
        }

        // the line total keyed in (client, 2 Nov 2026: the store keeper gives the total, e.g. 2 cartons = RM 24): the
        // unit price becomes total ÷ quantity, and from there it is a price changed by hand like any other
        if (preg_match('/^(\d+)\.items\.(\d+)\.line_total$/', $key, $m)) {
            $item = &$this->pairs[(int) $m[1]]['items'][(int) $m[2]];
            $qty = max(1, (int) round((float) ($item['quantity'] ?: 1)));

            if (is_numeric($value)) {
                $item['manual_price'] = $this->priceText(round((float) $value / $qty, 2));
                $listed = $item['unit_price'] ?? null;
                $item['price_edited'] = $listed === null || abs((float) $item['manual_price'] - (float) $listed) >= 0.005;
                // the total is kept as keyed (client, 6 Dec 2026: RM 100 for 9 cartons became RM 99.99 = 9 x 11.11)
                $item['fixed_total'] = $this->priceText(round((float) $value, 2));
            } else {
                // cleared: the list price again
                $item['price_edited'] = false;
                $item['fixed_total'] = '';
                $this->fillPriceBox($item);
            }

            $this->fillLineTotal($item);

            return;
        }

        // the unit price box changed by hand: kept when the quantity or destination changes; cleared = the price again
        if (preg_match('/^(\d+)\.items\.(\d+)\.manual_price$/', $key, $m)) {
            $item = &$this->pairs[(int) $m[1]]['items'][(int) $m[2]];
            $entered = is_numeric($value) ? round((float) $value, 2) : null;
            $listed = $item['unit_price'] ?? null;

            if ($entered === null && $listed !== null) {
                $item['manual_price'] = $this->priceText((float) $listed);
                $item['price_edited'] = false;
            } else {
                $item['price_edited'] = $entered !== null && ($listed === null || abs($entered - (float) $listed) >= 0.005);
            }

            $this->fillLineTotal($item);

            return;
        }

        if (preg_match('/^(\d+)\.items\.(\d+)\.(kind|sub_category|base_item|length|length_max|width|width_max|height|height_max|weight|size_band)$/', $key, $m)) {
            $index = (int) $m[1];
            $itemIndex = (int) $m[2];
            $item = &$this->pairs[$index]['items'][$itemIndex];

            // a size chosen from the product's sizes (user, 25 Nov 2026): its L, W, H and weight fill the row - the
            // largest the size allows, one value a side - then the row goes on as if they were typed; the choice is
            // not kept (the note names the band that fits)
            if ($m[3] === 'size_band') {
                $band = filled($value) ? Uom::query()->whereIn('id', $this->offeredProductIds())->where('category', Uom::MEASUREMENT)->find((int) $value) : null;
                $item['size_band'] = '';

                if (! $band || ! $this->isQuote() || $this->itemKind($item) !== Uom::MEASUREMENT) {
                    return;
                }

                $size = \App\Support\MeasurementBand::sampleSize($band);

                // an order has one value a side; a quotation keeps the size's range, min - max (client, 1 Dec 2026)
                foreach ($this->isQuote() ? [] : ['length', 'width', 'height'] as $dim) {
                    $size[$dim] = $size[$dim.'_max'];
                    $size[$dim.'_max'] = '';
                }

                // the size chosen is the product of the row (client, 16 Dec 2026): a size without a limit on a side
                // (a pallet from 1001 kg, per ton, has no height) leaves that side empty, and was never found by its size
                $item = array_merge($item, $size, ['picked_band' => (int) $band->id]);
            }

            // another product, or a size typed in full: the size chosen from the list no longer stands
            if (in_array($m[3], ['kind', 'sub_category'], true)) {
                unset($item['picked_band']);
            }

            // sub-category "Others" (user, 25 Oct 2026): a product not in the system, named and priced on this order
            // only (no product is created)
            if ($m[3] === 'sub_category' && $value === self::OTHER_PRODUCT) {
                $item = array_merge($item, [
                    'line_type' => 'uom', 'catalog_key' => '', 'item_name' => '', 'uom' => '', 'manual_price' => '', 'price_edited' => false,
                    'unit_price' => null, 'tier' => null, 'no_band' => false, 'length' => '', 'length_max' => '', 'width' => '', 'width_max' => '', 'height' => '', 'height_max' => '', 'weight' => '',
                ]);

                return;
            }

            if (in_array($m[3], ['length', 'length_max', 'width', 'width_max', 'height', 'height_max', 'weight'], true) && ($item['sub_category'] ?? '') === self::OTHER_PRODUCT) {
                return;
            }

            if ($m[3] !== 'kind' && $this->itemKind($item) !== Uom::MEASUREMENT) {
                // an Item / Chartered Lorry row: another sub-category, the product is picked again
                if ($m[3] === 'sub_category') {
                    $item = array_merge($item, ['catalog_key' => '', 'item_name' => '', 'uom' => '', 'base_item' => '', 'manual_price' => '', 'price_edited' => false, 'unit_price' => null, 'tier' => null, 'no_band' => false]);
                    $item['manual_price'] = '';
                }

                // an Item row (user, 2 Nov 2026): the base item, then the sizes its bands use, find the band
                if ($this->itemKind($item) === Uom::ITEM && in_array($m[3], ['base_item', 'length', 'width', 'height', 'weight'], true)) {
                    if ($m[3] === 'base_item') {
                        $item = array_merge($item, ['length' => '', 'width' => '', 'height' => '', 'weight' => '']);
                    }

                    $product = $this->itemProduct($item);
                    $catalogKey = $product ? 'uom:'.$product->id : '';

                    if ($catalogKey !== (string) ($item['catalog_key'] ?? '')) {
                        $item['price_edited'] = false;
                        $item['manual_price'] = '';
                    }

                    $base = trim((string) ($item['base_item'] ?? ''));
                    $limits = $base !== '' ? $this->itemLimits((string) $item['sub_category'], $base) : [];
                    $complete = $limits !== [] && array_filter($limits, fn (string $d) => ! is_numeric($item[$d] ?? null)) === [];
                    $item['no_band'] = ! $product && $complete;
                    $item['catalog_key'] = $catalogKey;
                    $item['item_name'] = $product?->name ?? $base;
                    $item['uom'] = $product?->code ?? '';
                    $item['line_type'] = 'uom';
                    $this->refreshItemPrice($index, $itemIndex);
                }

                return;
            }

            if ($m[3] === 'kind') {
                // another type: the row starts again
                $item = array_merge($item, [
                    'line_type' => 'uom', 'catalog_key' => '', 'item_name' => '', 'uom' => '', 'sub_category' => '', 'base_item' => '',
                    'length' => '', 'length_max' => '', 'width' => '', 'width_max' => '', 'height' => '', 'height_max' => '', 'weight' => '', 'manual_price' => '', 'price_edited' => false,
                    'no_band' => false,
                ]);
            } else {
                // a Measurement row: the size band its size and weight fit is the product
                $product = $this->measurementProduct($item);

                // the size chosen from the list, while the sizes typed are not complete enough to find a band
                if (! $product && $this->measurementSize($item) === null && filled($item['picked_band'] ?? null)) {
                    $product = Uom::query()->whereIn('id', $this->offeredProductIds())->where('category', Uom::MEASUREMENT)
                        ->where('sub_category', trim((string) ($item['sub_category'] ?? '')))->find((int) $item['picked_band']);
                }

                $catalogKey = $product ? 'uom:'.$product->id : '';

                if ($catalogKey !== (string) ($item['catalog_key'] ?? '')) {
                    $item['price_edited'] = false;
                    $item['manual_price'] = '';
                }

                // no band fits the full size: the line is named by the product and its size, its price keyed in
                $sized = $this->measurementSize($item);
                $item['no_band'] = ! $product && $sized !== null;
                $item['catalog_key'] = $catalogKey;
                $item['item_name'] = $product?->name ?? ($sized ?? trim((string) ($item['sub_category'] ?? '')));
                $item['uom'] = $product?->code ?? '';
                $item['line_type'] = 'uom';
            }

            $this->refreshItemPrice($index, $itemIndex);

            return;
        }

        if (preg_match('/^(\d+)\.items\.(\d+)\.(line_type|catalog_key|quantity)$/', $key, $m)) {
            $index = (int) $m[1];
            $itemIndex = (int) $m[2];
            $item = &$this->pairs[$index]['items'][$itemIndex];
            $lookup = app(QuotationPricingLookup::class);

            if ($m[3] === 'line_type') {
                $item['catalog_key'] = '';
                $item['item_name'] = '';
                $item['uom'] = '';
                $item['quantity'] = 1;
                $item['unit_price'] = null;
                $item['tier'] = null;

                return;
            }

            if ($m[3] === 'quantity') {
                $item['quantity'] = max(1, (int) round((float) $value)); // whole units only
            }

            if ($m[3] === 'catalog_key') {
                // another product: its own price fills the box again
                $item['price_edited'] = false;
                // the product list offers UOM products and chartered lorries (one trip each)
                $item['line_type'] = str_starts_with((string) $value, 'chartered:') ? 'lorry' : 'uom';

                if ($item['line_type'] === 'lorry') {
                    $item['quantity'] = 1;
                }

                $name = filled($value) ? $lookup->resolveCatalogName($value) : null;
                $item['item_name'] = $name ?? '';
                $item['uom'] = $item['line_type'] === 'uom' ? ($lookup->resolveUomCode($value, $name) ?? '') : '';
            }

            $this->refreshItemPrice($index, $itemIndex);
        }
    }

    protected function refreshAllPrices(): void
    {
        foreach (array_keys($this->pairs) as $index) {
            $this->refreshPairPrices($index);
        }
    }

    protected function refreshPairPrices(int $index): void
    {
        foreach (array_keys($this->pairs[$index]['items'] ?? []) as $itemIndex) {
            $this->refreshItemPrice($index, $itemIndex);
        }
    }

    /**
     * Unit price of a product row: the customer's special price when it has one, otherwise the default price
     * (tier by destination, drop-off type and quantity); only shown once a salesperson owns the order.
     */
    protected function refreshItemPrice(int $index, int $itemIndex): void
    {
        $pair = &$this->pairs[$index];
        PriceListRates::pricingFrom($pair['service_type'] ?? null, $pair['from_location_id'] ?? null);
        $item = &$pair['items'][$itemIndex];
        $item['unit_price'] = null;
        $item['tier'] = null;
        $item['source'] = null;
        $item['available'] = null;

        if (! $this->showPrices() || blank($item['item_name'] ?? null)) {
            $this->fillPriceBox($item);

            return;
        }

        $quantity = max(0.01, (float) ($item['quantity'] ?: 1));
        $dropOffType = ($pair['drop_off_type'] ?? '') ?: null;
        $item['available'] = ($item['line_type'] ?? 'uom') === 'uom' ? $this->ratedLocations($item['item_name'], $quantity, $dropOffType) : null;
        $locationName = filled($pair['to_location_id']) ? Location::query()->whereKey($pair['to_location_id'])->value('name') : null;

        if (! $locationName) {
            $this->fillPriceBox($item);

            return;
        }

        $lookup = app(QuotationPricingLookup::class);
        // the piece's weight in kg: a product priced per kg ("Weight * 0.14") is priced from it
        $weight = is_numeric($item['weight'] ?? null) ? (float) $item['weight'] : null;
        $resolved = $lookup->lookupForCustomer($this->pricingCustomerId(), $item['item_name'], $locationName, $quantity, $dropOffType, $weight);
        $tier = ($item['line_type'] ?? 'uom') === 'uom' ? $lookup->matchedUomTier($item['item_name'], $locationName, $quantity, $this->pricingCustomerId(), $dropOffType) : null;

        $item['unit_price'] = $resolved['price'] !== null ? (float) $resolved['price'] : null;
        $item['source'] = $resolved['source'];
        $item['tier'] = match (true) {
            ! $tier => null,
            $tier->pricedPerKg() => $tier->weightWorking($weight),
            default => 'Qty '.$tier->rangeLabel(),
        };
        $this->fillPriceBox($item);
    }

    /** The unit price box shows the special / default price until it is changed by hand. */
    protected function fillPriceBox(array &$item): void
    {
        // a price changed by hand that is the list price again (e.g. after a quantity change) is no longer a change
        if (($item['price_edited'] ?? false) && ($item['unit_price'] ?? null) !== null && is_numeric($item['manual_price'] ?? null)
            && abs((float) $item['manual_price'] - (float) $item['unit_price']) < 0.005) {
            $item['price_edited'] = false;
        }

        if (! ($item['price_edited'] ?? false)) {
            $item['manual_price'] = ($item['unit_price'] ?? null) !== null ? $this->priceText((float) $item['unit_price']) : '';
        }

        $this->fillLineTotal($item);
    }

    /** The line total box follows the unit price × quantity (blank without a price). */
    protected function fillLineTotal(array &$item): void
    {
        $amount = $this->lineAmount($item);
        $item['line_total'] = $amount !== null ? $this->priceText($amount) : '';
    }

    protected function priceText(float $price): string
    {
        return number_format($price, 2, '.', '');
    }

    /** "Johor RM 30.00 · Melaka RM 11.00" — where this product has a price (special or default) for the quantity. */
    protected function ratedLocations(string $itemName, float $quantity, ?string $dropOffType = null): ?string
    {
        $uom = Uom::query()->where('name', $itemName)->first();

        if (! $uom) {
            return null;
        }

        $tiers = app(PriceListRates::class)->uomTiersByLocation($uom, $quantity, $this->pricingCustomerId(), $dropOffType);

        if ($tiers->isEmpty()) {
            return null;
        }

        $names = Location::query()->whereIn('id', $tiers->keys())->where('is_active', true)->orderBy('name')->pluck('name', 'id');
        $rated = $names->map(fn (string $name, int $id) => $name.' RM '.number_format((float) $tiers[$id]->price, 2))->values();

        return $rated->count() > 6
            ? $rated->take(6)->implode(' · ').' · +'.($rated->count() - 6).' more'
            : $rated->implode(' · ');
    }

    /**
     * More than one PIC (user, 10 Nov 2026): section 1 and each consignor / consignee have a first PIC (the fields
     * as before) and extra rows; the record keeps them joined, "A / B" for the names and "1 / 2" for the numbers.
     */
    public const PIC_SEPARATOR = ' / ';

    /** "+ Add PIC": a blank row under section 1 ('customer') or a block's 'consignor' / 'consignee'. */
    public function addPic(string $target, int $index = 0): void
    {
        if ($target === 'customer') {
            $this->form['customer_pics_extra'][] = ['name' => '', 'phone' => ''];

            return;
        }

        $side = $target === 'consignee' ? 'consignee' : 'consignor';

        if (isset($this->pairs[$index]) && ! $this->isPairLocked($index)) {
            $this->pairs[$index][$side.'_pics_extra'][] = ['name' => '', 'phone' => ''];
        }
    }

    /** The ↺ button: section 1's PIC ($row -1) or an extra row back to the customer's saved PICs. */
    public function usePicList(int $row = -1): void
    {
        if ($row < 0) {
            $this->form['customer_pic_typed'] = false;
        } elseif (isset($this->form['customer_pics_extra'][$row])) {
            $this->form['customer_pics_extra'][$row]['typed'] = false;
        }
    }

    public function removePic(string $target, int $index, int $row): void
    {
        if ($target === 'customer') {
            unset($this->form['customer_pics_extra'][$row]);
            $this->form['customer_pics_extra'] = array_values($this->form['customer_pics_extra'] ?? []);

            return;
        }

        $side = $target === 'consignee' ? 'consignee' : 'consignor';

        if (isset($this->pairs[$index]) && ! $this->isPairLocked($index)) {
            unset($this->pairs[$index][$side.'_pics_extra'][$row]);
            $this->pairs[$index][$side.'_pics_extra'] = array_values($this->pairs[$index][$side.'_pics_extra'] ?? []);
        }
    }

    /**
     * The first PIC and the extra rows joined: names "A / B", numbers "1 / 2". A blank part among several becomes
     * "-" so the names and numbers stay paired.
     *
     * @param  list<array{name?: string, phone?: string}>  $extra
     * @return array{name: string, phone: string}
     */
    public static function joinPics(?string $name, ?string $phone, array $extra): array
    {
        $rows = collect([['name' => $name, 'phone' => $phone], ...array_values($extra)])
            ->map(fn ($row) => ['name' => trim((string) ($row['name'] ?? '')), 'phone' => trim((string) ($row['phone'] ?? ''))])
            ->filter(fn (array $row) => $row['name'] !== '' || $row['phone'] !== '')
            ->values();

        if ($rows->count() <= 1) {
            return ['name' => (string) ($rows->first()['name'] ?? ''), 'phone' => (string) ($rows->first()['phone'] ?? '')];
        }

        $part = fn (string $key) => $rows->map(fn (array $row) => $row[$key] !== '' ? $row[$key] : '-')->implode(self::PIC_SEPARATOR);
        $phones = $rows->every(fn (array $row) => $row['phone'] === '') ? '' : $part('phone');

        return ['name' => $part('name'), 'phone' => $phones];
    }

    /**
     * A saved "A / B" back into rows (the first is the PIC fields, the rest the extra rows).
     *
     * @return list<array{name: string, phone: string}>
     */
    public static function splitPics(?string $names, ?string $phones): array
    {
        $split = fn (?string $value) => trim((string) $value) === '' ? [] : array_map(fn ($part) => ($part = trim($part)) === '-' ? '' : $part, explode(self::PIC_SEPARATOR, (string) $value));
        [$names, $phones] = [$split($names), $split($phones)];
        $rows = [];

        for ($i = 0, $n = max(count($names), count($phones), 1); $i < $n; $i++) {
            $rows[] = ['name' => $names[$i] ?? '', 'phone' => $phones[$i] ?? ''];
        }

        return $rows;
    }

    /** @return array{name: string, phone: string} section 1's PICs joined */
    public static function customerPics(array $form): array
    {
        return static::joinPics($form['customer_pic_name'] ?? '', $form['customer_pic_phone'] ?? '', (array) ($form['customer_pics_extra'] ?? []));
    }

    /** @return array{name: string, phone: string} a block's consignor / consignee PICs joined */
    public static function pairPics(array $pair, string $side): array
    {
        return static::joinPics($pair[$side.'_pic_name'] ?? '', $pair[$side.'_pic_phone'] ?? '', (array) ($pair[$side.'_pics_extra'] ?? []));
    }

    /** Section 1 loaded from a saved order: "A / B" into the first PIC and the extra rows. */
    protected function expandFormPics(array $form): array
    {
        $rows = static::splitPics($form['customer_pic_name'] ?? '', $form['customer_pic_phone'] ?? '');
        $form['customer_pic_name'] = $rows[0]['name'];
        $form['customer_pic_phone'] = $rows[0]['phone'];
        $form['customer_pics_extra'] = array_slice($rows, 1);

        return $form;
    }

    /** A block loaded from a saved order: each side's "A / B" into the first PIC and the extra rows. */
    protected function expandPairPics(array $pair): array
    {
        foreach (['consignor', 'consignee'] as $side) {
            $rows = static::splitPics($pair[$side.'_pic_name'] ?? '', $pair[$side.'_pic_phone'] ?? '');
            $pair[$side.'_pic_name'] = $rows[0]['name'];
            $pair[$side.'_pic_phone'] = $rows[0]['phone'];
            $pair[$side.'_pics_extra'] = array_slice($rows, 1);
        }

        // each extra pick-up address has its own PICs (client, 18 Nov 2026)
        foreach ((array) ($pair['pickup_stops'] ?? []) as $si => $stop) {
            if (is_array($stop) && empty($stop['pics_extra'])) {
                $rows = static::splitPics($stop['pic_name'] ?? '', $stop['pic_phone'] ?? '');
                $pair['pickup_stops'][$si]['pic_name'] = $rows[0]['name'];
                $pair['pickup_stops'][$si]['pic_phone'] = $rows[0]['phone'];
                $pair['pickup_stops'][$si]['pics_extra'] = array_slice($rows, 1);
            }
        }

        return $pair;
    }

    /**
     * The customer's saved PICs (Master Data → Customers → Contact), the default first, for the PIC name list of
     * section 1; a customer without any: its attention and phone.
     *
     * @return list<array{name: string, phone: string}>
     */
    public function customerPicOptions(?string $customerId = null): array
    {
        $customerId ??= (string) ($this->form['customer_id'] ?? '');

        if ($customerId === '') {
            return [];
        }

        return $this->customerPicCache[$customerId] ??= (function () use ($customerId): array {
            $customer = Customer::query()->with(['pics' => fn ($q) => $q->orderByDesc('is_default')->orderBy('id')])->find($customerId);
            $rows = $customer?->pics
                ->map(fn ($pic) => ['name' => trim((string) $pic->name), 'phone' => trim((string) $pic->phone)])
                ->filter(fn (array $row) => $row['name'] !== '')
                ->values()
                ->all() ?? [];

            if ($rows === [] && $customer && filled($customer->attention)) {
                $rows = [['name' => trim((string) $customer->attention), 'phone' => trim((string) $customer->phone)]];
            }

            return $rows;
        })();
    }

    /** @var array<string, list<array{name: string, phone: string}>> */
    protected array $customerPicCache = [];

    /** The contact number of the customer's saved PIC with this name, null when none matches. */
    protected function savedPicPhone(string $name): ?string
    {
        $name = trim($name);

        if ($name === '') {
            return null;
        }

        foreach ($this->customerPicOptions() as $pic) {
            if (strcasecmp($pic['name'], $name) === 0) {
                return $pic['phone'];
            }
        }

        return null;
    }

    /**
     * Section 1's PIC / contact number into each consignor that is blank or still holds the previous value,
     * so it is not typed twice.
     *
     * @param  array<string, string>  $previous  customer_pic_name / customer_pic_phone before the change
     */
    protected function syncConsignorPic(array $previous): void
    {
        $fields = ['customer_pic_name' => 'consignor_pic_name', 'customer_pic_phone' => 'consignor_pic_phone'];

        foreach ($this->pairs as $index => $pair) {
            // a Customer Drop Off block too: it has the consignor's own PIC and contact, not the store's (user, 3 Nov 2026)
            if ($this->isPairLocked($index)) {
                continue;
            }

            foreach ($previous as $customerField => $old) {
                $field = $fields[$customerField];
                $current = trim((string) ($pair[$field] ?? ''));

                if ($current === '' || $current === $old) {
                    $this->pairs[$index][$field] = trim((string) ($this->form[$customerField] ?? ''));
                }
            }
        }
    }

    /**
     * The minimum charge of a block's drop-off (price list: pick-up / construction site / drop-off minimum).
     *
     * @param  array<int, float>  $lineTotals
     * @return array{minimum: float, label: ?string, subtotal: float, top_up: float, pending: bool, note: ?string}|null
     */
    public function pairMinimum(int $index, array $lineTotals): ?array
    {
        $pair = $this->pairs[$index] ?? null;

        if (! $pair || ! $this->showPrices() || blank($pair['to_location_id'] ?? null)) {
            return null;
        }

        $location = Location::query()->whereKey($pair['to_location_id'])->value('name');
        $lines = collect($pair['items'] ?? [])
            ->filter(fn (array $item) => filled($item['item_name'] ?? null))
            ->map(fn (array $item, int $j) => [
                'item_name' => (string) $item['item_name'],
                'quantity' => max(0.01, (float) ($item['quantity'] ?: 1)),
                'line_total' => (float) ($lineTotals[$j] ?? 0),
                'priced' => $this->effectivePrice($item) !== null,
            ])
            ->values()
            ->all();

        if (! $location || $lines === []) {
            return null;
        }

        PriceListRates::pricingFrom($pair['service_type'] ?? null, $pair['from_location_id'] ?? null);

        $minimum = app(OrderMinimumCharge::class)->forDestination($this->pricingCustomerId(), $location, ($pair['drop_off_type'] ?? '') ?: null, $pair['service_type'] ?? null, $lines, $this->extraConsignees($pair));

        // "No minimum charge" on this block: the top-up is not charged (shown as taken off)
        if ($this->noMinimumOf($pair)) {
            $minimum['waived'] = $minimum['top_up'];
            $minimum['top_up'] = 0.0;
        }

        return $minimum;
    }

    /** Who may take the minimum charge off a block (a director approved a charge below the minimum; user, 19 Dec 2026). */
    public function canWaiveMinimum(): bool
    {
        return \App\Support\Permissions::allows('orders.below_minimum', auth()->user());
    }

    /**
     * "No minimum charge" of a block: the tick of who holds "orders.below_minimum"; for everyone else what the
     * saved order had.
     *
     * @param  array<string, mixed>  $pair
     */
    protected function noMinimumOf(array $pair): bool
    {
        return $this->canWaiveMinimum() ? ! empty($pair['no_minimum']) : ! empty($pair['no_minimum_saved']);
    }

    /** The consignees after the first of a block with Multiple consignees (each pays the route's extra drop-off charge). */
    public function extraConsignees(array $pair): int
    {
        if (empty($pair['multi_dropoff'])) {
            return 0;
        }

        // the rows are Consignee 2, 3 … (Consignee 1 is the record's own consignee; client, 17 Nov 2026)
        return count(\App\Support\OrderStops::clean((array) ($pair['dropoff_stops'] ?? [])));
    }

    public function addPair(): void
    {
        $this->pairs[] = $this->pairTemplate();
    }

    /** Quick action: empty the consignor (optional: left blank it is saved blank, not as the customer). */
    public function clearConsignor(int $index): void
    {
        if (isset($this->pairs[$index])) {
            $this->pairs[$index]['consignor_name'] = '';
        }
    }

    /** Quick action: the customer is the consignor again. */
    public function useCustomerAsConsignor(int $index): void
    {
        if (isset($this->pairs[$index])) {
            $this->pairs[$index]['consignor_name'] = $this->customerName() ?? '';
        }
    }

    public function removePair(int $index): void
    {
        if (count($this->pairs) <= 1) {
            return;
        }

        unset($this->pairs[$index]);
        $this->pairs = array_values($this->pairs);
        // a picker still uploading belonged to a block that may have moved
        $this->photoUploads = [];
    }

    public function addExtraCharge(int $index): void
    {
        $this->pairs[$index]['extra_charges'][] = ['name' => '', 'amount' => null];
    }

    public function removeExtraCharge(int $index, int $chargeIndex): void
    {
        unset($this->pairs[$index]['extra_charges'][$chargeIndex]);
        $this->pairs[$index]['extra_charges'] = array_values($this->pairs[$index]['extra_charges'] ?? []);
    }

    public function addItem(int $index): void
    {
        $this->pairs[$index]['items'][] = $this->itemTemplate();
    }

    /**
     * The From of a Pickup block follows its Consignor Address (client, 18 Nov 2026): the area named in the address;
     * an address that names none leaves the From as it is. A Customer Drop Off keeps the store's area.
     */
    protected function fromFollowsAddress(int $index): void
    {
        $pair = $this->pairs[$index] ?? null;

        if (! $pair || ($pair['service_type'] ?? '') === ServiceType::Store->value || $this->isPairLocked($index)) {
            return;
        }

        $area = OrderFormOptions::areaIdFromAddress($pair['pickup_location'] ?? null, CurrentCompany::branch()?->code);

        if ($area !== null && $area !== (string) ($pair['from_location_id'] ?? '')) {
            $this->pairs[$index]['from_location_id'] = $area;
            $this->refreshPairPrices($index);
        }
    }

    /** "+ Add PIC" on an extra pick-up address (client, 18 Nov 2026): each address has its own PICs. */
    public function addStopPic(int $index, int $stop): void
    {
        if (isset($this->pairs[$index]['pickup_stops'][$stop]) && ! $this->isPairLocked($index)) {
            $this->pairs[$index]['pickup_stops'][$stop]['pics_extra'][] = ['name' => '', 'phone' => ''];
        }
    }

    public function removeStopPic(int $index, int $stop, int $row): void
    {
        if (isset($this->pairs[$index]['pickup_stops'][$stop]['pics_extra'][$row]) && ! $this->isPairLocked($index)) {
            unset($this->pairs[$index]['pickup_stops'][$stop]['pics_extra'][$row]);
            $this->pairs[$index]['pickup_stops'][$stop]['pics_extra'] = array_values($this->pairs[$index]['pickup_stops'][$stop]['pics_extra']);
        }
    }

    /**
     * The CSNs a record will make when each can have its own lorry and transfer code (client, 16 Dec 2026): the
     * record has a chartered lorry (one CSN per lorry), or several consignees of loose goods (one CSN per consignee).
     * Any other record makes one CSN: one row. The fields show under Expected delivery date. Empty (a Customer Drop
     * Off) = no such fields: the window of "Save order" asks instead.
     *
     * @param  array<string, mixed>  $pair
     * @return list<string> a label per CSN, in the order the CSNs are made
     */
    public function csnRows(array $pair): array
    {
        if ($this->isQuote() || $this->isEditing() || ($pair['consignee_mode'] ?? '') === 'store') {
            return [];
        }

        $consignees = [trim((string) ($pair['consignee_name'] ?? '')), ...array_map(
            fn (array $stop) => trim((string) ($stop['name'] ?? '')),
            ! empty($pair['multi_dropoff']) ? \App\Support\OrderStops::clean((array) ($pair['dropoff_stops'] ?? [])) : [],
        )];
        $lorries = [];

        foreach ((array) ($pair['items'] ?? []) as $item) {
            if ($this->itemKind($item) !== Uom::LORRY || blank($item['item_name'] ?? null)) {
                continue;
            }

            $count = (float) ($item['quantity'] ?? 1);

            // a part of a lorry: one CSN for the record, as when the CSNs are made
            if ($count < 1 || abs($count - round($count)) > 0.0001) {
                return ['CSN 1 · '.$item['item_name']];
            }

            array_push($lorries, ...array_fill(0, (int) round($count), (string) $item['item_name']));
        }

        if ($lorries !== []) {
            // one lorry carries every consignee on one CSN
            return count($lorries) < 2
                ? ['CSN 1 · '.$lorries[0]]
                : array_map(fn (string $name, int $n) => 'CSN '.($n + 1).' · Lorry '.($n + 1).' · '.$name, $lorries, array_keys($lorries));
        }

        // an ordinary record (one consignee, loose goods) has the fields too, one row (client, 16 Dec 2026: the fields
        // were only in the window of "Save order", which "Confirm, pay & print" skips - they were not seen)
        return count($consignees) < 2
            ? ['CSN 1'.($consignees[0] !== '' ? ' · '.$consignees[0] : '')]
            : array_map(fn (string $name, int $n) => 'CSN '.($n + 1).' · Consignee '.($n + 1).($name !== '' ? ' · '.$name : ''), $consignees, array_keys($consignees));
    }

    /** "+ Add PIC" on Consignee 2, 3 ... as on Consignee 1 (client, 18 Dec 2026). */
    public function addDropPic(int $index, int $stop): void
    {
        if (isset($this->pairs[$index]['dropoff_stops'][$stop]) && ! $this->isPairLocked($index)) {
            $this->pairs[$index]['dropoff_stops'][$stop]['pics_extra'][] = ['name' => '', 'phone' => ''];
        }
    }

    public function removeDropPic(int $index, int $stop, int $row): void
    {
        if (isset($this->pairs[$index]['dropoff_stops'][$stop]['pics_extra'][$row]) && ! $this->isPairLocked($index)) {
            unset($this->pairs[$index]['dropoff_stops'][$stop]['pics_extra'][$row]);
            $this->pairs[$index]['dropoff_stops'][$stop]['pics_extra'] = array_values($this->pairs[$index]['dropoff_stops'][$stop]['pics_extra']);
        }
    }

    /** Another address of a side (consignor = pickup, consignee = dropoff), with its own DO number (user, 28 Oct 2026). */
    public function addStop(int $index, string $side = 'pickup'): void
    {
        $side = $side === 'dropoff' ? 'dropoff' : 'pickup';
        $this->pairs[$index][$side.'_stops'][] = \App\Support\OrderStops::blank($side === 'pickup' ? \App\Support\OrderStops::PICKUP : \App\Support\OrderStops::DROPOFF);
    }

    public function removeStop(int $index, string $side, int $stopIndex): void
    {
        $side = $side === 'dropoff' ? 'dropoff' : 'pickup';
        unset($this->pairs[$index][$side.'_stops'][$stopIndex]);
        $this->pairs[$index][$side.'_stops'] = array_values($this->pairs[$index][$side.'_stops']);
    }

    public function removeItem(int $index, int $itemIndex): void
    {
        if (count($this->pairs[$index]['items']) <= 1) {
            return;
        }

        unset($this->pairs[$index]['items'][$itemIndex]);
        $this->pairs[$index]['items'] = array_values($this->pairs[$index]['items']);
        // a picker still uploading belonged to a row that may have moved
        $this->photoUploads = [];
    }

    /*
    |--------------------------------------------------------------------------
    | Photos per product row
    |--------------------------------------------------------------------------
    */

    /**
     * Files just uploaded with a product row's photo picker: checked (images / PDF, 8 MB) and added to the row's
     * photos; a file that fails is left out with its message under the row.
     */
    public function updatedPhotoUploads(mixed $value, ?string $key = null): void
    {
        $parts = explode('.', (string) $key);
        $order = (int) ($parts[0] ?? -1);
        $index = (int) ($parts[1] ?? -1);
        $itemIndex = (int) ($parts[2] ?? -1);
        $files = array_values(array_filter(Arr::wrap($this->photoUploads[$order][$index][$itemIndex] ?? []), fn ($file) => $file instanceof TemporaryUploadedFile));
        $this->photoUploads[$order][$index][$itemIndex] = [];

        if (! isset($this->orders[$order])) {
            return;
        }

        $this->switchToOrder($order);

        if (! isset($this->pairs[$index]['items'][$itemIndex]) || $this->isPairLocked($index) || $files === []) {
            return;
        }

        $errorKey = 'pairs.'.$index.'.items.'.$itemIndex.'.photos';
        $this->resetErrorBag([$errorKey, 'photoUploads.'.$order.'.'.$index.'.'.$itemIndex]);
        $this->errorOrder = $order;
        $accepted = [];

        foreach ($files as $file) {
            $check = Validator::make(['photo' => $file], ['photo' => self::PHOTO_RULE], [], ['photo' => $file->getClientOriginalName()]);

            if ($check->fails()) {
                $this->addError($errorKey, $check->errors()->first('photo'));

                continue;
            }

            $accepted[] = $file;
        }

        $item = &$this->pairs[$index]['items'][$itemIndex];
        $item['photos'] = array_values(array_merge(
            array_filter($item['photos'] ?? [], fn ($file) => $file instanceof TemporaryUploadedFile),
            $accepted,
        ));
        unset($item);
        $this->stashActive();
    }

    /** Takes a photo picked on the page off its product row before the order is saved. */
    public function removePhoto(int $index, int $itemIndex, int $photoIndex): void
    {
        if (! isset($this->pairs[$index]['items'][$itemIndex]['photos'][$photoIndex]) || $this->isPairLocked($index)) {
            return;
        }

        unset($this->pairs[$index]['items'][$itemIndex]['photos'][$photoIndex]);
        $this->pairs[$index]['items'][$itemIndex]['photos'] = array_values($this->pairs[$index]['items'][$itemIndex]['photos']);
    }

    /**
     * Photos picked for a product row as the page shows them (not saved yet).
     *
     * @return list<array{name: string, url: ?string, is_image: bool}>
     */
    public function newPhotos(int $index, int $itemIndex): array
    {
        return collect($this->pairs[$index]['items'][$itemIndex]['photos'] ?? [])
            ->filter(fn ($file) => $file instanceof TemporaryUploadedFile)
            ->map(function (TemporaryUploadedFile $file): array {
                $image = str_starts_with((string) $file->getMimeType(), 'image/');

                try {
                    $url = $image && $file->isPreviewable() ? $file->temporaryUrl() : null;
                } catch (Throwable) {
                    $url = null;
                }

                return ['name' => $file->getClientOriginalName(), 'url' => $url, 'is_image' => $image];
            })
            ->values()
            ->all();
    }

    /**
     * A block as the order actions take it (pairData) with the photos picked for each product row stored now
     * (none for a locked block). Photos are kept per product; the block itself takes none.
     *
     * @param  array<string, mixed>  $pair
     * @return array<string, mixed>
     */
    protected function pairDataWithPhotos(array $pair, int $index): array
    {
        $data = $this->pairData($pair, $index);
        $data['attachments'] = [];

        foreach ($data['items'] as $j => $item) {
            $data['items'][$j]['attachments'] = $this->isPairLocked($index) ? [] : $this->storePhotos($pair['items'][$j]['photos'] ?? []);
        }

        return $data;
    }

    /**
     * Stores picked photos on the public disk, each under its own folder with its original (cleaned) name, so a
     * record's file list reads well.
     *
     * @param  array<int, mixed>  $photos
     * @return list<array{path: string, name: string, mime: ?string, size: int|false, uploaded_by: ?string, uploaded_at: string}>
     */
    protected function storePhotos(array $photos): array
    {
        $files = [];

        foreach ($photos as $file) {
            if (! $file instanceof TemporaryUploadedFile) {
                continue;
            }

            $original = $file->getClientOriginalName();
            $extension = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?: 'bin'));
            $base = Str::slug(pathinfo($original, PATHINFO_FILENAME)) ?: 'photo';
            $path = $file->storeAs('portal-enquiries/admin/'.now()->format('Ym').'/'.Str::lower(Str::random(12)), Str::limit($base, 80, '').'.'.$extension, 'public');

            $files[] = ['path' => $path, 'name' => $original, 'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => auth()->user()?->name, 'uploaded_at' => now()->toDateTimeString()];
        }

        return $files;
    }

    /*
    |--------------------------------------------------------------------------
    | Previous records of a product for the customer
    |--------------------------------------------------------------------------
    */

    /** History icon of a product row: the customer's special price, the price list and previous order lines of that product (information only). */
    /** "+ New customer" (user, 21 Oct 2026): added to Master Data → Customers and picked for the order. */
    public function createCustomerAction(): Action
    {
        return Action::make('createCustomer')
            ->label('New customer')
            ->modalHeading('New customer')
            ->modalDescription('Added to Master Data → Customers and selected for this order. Credit limit, e-invoice details and portal login can be added on the customer page later.')
            ->modalWidth(MaxWidth::ThreeExtraLarge)
            ->form([
                \Filament\Forms\Components\Grid::make(3)->schema([
                    \Filament\Forms\Components\TextInput::make('company_name')->label('Company name')->required()->maxLength(255)->columnSpan(2),
                    \Filament\Forms\Components\TextInput::make('code')->label('Debtor account')->maxLength(50)->unique('customers', 'code'),
                    \Filament\Forms\Components\TextInput::make('brn')->label('Business Registration No (BRN)')->maxLength(50),
                    \Filament\Forms\Components\Select::make('customer_type')
                        ->label('Customer type')
                        ->options([OrderType::Cash->value => 'Cash', OrderType::Cod->value => 'COD', OrderType::Term->value => 'Credit / Term'])
                        ->default(OrderType::Cash->value)
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live(),
                    \Filament\Forms\Components\Select::make('credit_term_days')
                        ->label('Credit term')
                        ->options(fn () => array_filter(\App\Filament\Resources\CustomerResource\Schemas\CustomerForm::creditTermOptions(), fn ($days) => (int) $days > 0, ARRAY_FILTER_USE_KEY))
                        ->default(30)
                        ->required()
                        ->visible(fn (\Filament\Forms\Get $get) => $get('customer_type') === OrderType::Term->value),
                    \Filament\Forms\Components\TextInput::make('attention')->label('PIC name')->maxLength(255),
                    \Filament\Forms\Components\TextInput::make('phone')->label('Contact number')->tel()->maxLength(50),
                    \Filament\Forms\Components\TextInput::make('email')->label('Email')->email()->maxLength(255),
                    \Filament\Forms\Components\Textarea::make('address')->label('Billing address')->rows(2)->columnSpanFull(),
                    // the same three boxes as Master Data → Customers (client, 24 Dec 2026)
                    \Filament\Forms\Components\TextInput::make('postcode')->label('Postcode')->maxLength(20),
                    \Filament\Forms\Components\TextInput::make('city')->label('City')->maxLength(100),
                    \Filament\Forms\Components\Select::make('state')->label('State')
                        ->options(array_combine(\App\Support\MalaysiaStates::ALL, \App\Support\MalaysiaStates::ALL))->native(false)->searchable(),
                ]),
            ])
            ->modalSubmitActionLabel('Create customer')
            ->action(function (array $data, array $arguments): void {
                $this->switchToOrder((int) ($arguments['order'] ?? $this->activeOrder));
                $type = OrderType::tryFrom((string) ($data['customer_type'] ?? '')) ?? OrderType::Cash;
                $name = trim((string) $data['company_name']);
                $text = fn (string $key) => filled($data[$key] ?? null) ? trim((string) $data[$key]) : null;

                $customer = Customer::query()->create([
                    'company_id' => CurrentCompany::id(),
                    'branch_id' => CurrentCompany::branchId(),
                    'code' => $text('code') ?? \App\Filament\Resources\CustomerResource\Schemas\CustomerForm::generateDebtorCode($name),
                    'company_name' => $name,
                    'brn' => $text('brn'),
                    'attention' => $text('attention'),
                    'phone' => $text('phone'),
                    'email' => $text('email'),
                    'address' => $text('address'),
                    'postcode' => $text('postcode'),
                    'city' => $text('city'),
                    'state' => $text('state'),
                    'einvoice_buyer_name' => $name,
                    'default_order_type' => $type->value,
                    'is_credit' => $type === OrderType::Term,
                    'credit_term_days' => $type === OrderType::Term ? (int) ($data['credit_term_days'] ?? 30) : 0,
                    'status' => 'active',
                ]);

                // picked as if chosen in the Customer field (billing address, PIC, payment terms follow)
                $this->updatingForm((string) $customer->id, 'customer_id');
                $this->form['customer_id'] = (string) $customer->id;
                $this->updatedForm((string) $customer->id, 'customer_id');
                $this->stashActive();

                Notification::make()->title('Customer '.$customer->company_name.' ('.$customer->code.') created and selected')->success()->send();
            });
    }

    /** Every earlier order line of the selected customer, any product (the history button beside Line total, user 25 Oct 2026). */
    public function customerHistoryAction(): Action
    {
        return Action::make('customerHistory')
            ->label('Customer history')
            ->modalHeading(fn () => 'Previous records · '.($this->customerName() ?? 'customer'))
            ->modalDescription('Special prices and earlier orders of this customer, every product.')
            ->modalContent(function (array $arguments) {
                $this->switchToOrder((int) ($arguments['order'] ?? $this->activeOrder));
                $customerId = filled($this->form['customer_id'] ?? null)
                    ? Customer::query()->whereKey($this->form['customer_id'])->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))->value('id')
                    : null;

                return view('filament.pages.partials.order-customer-history', [
                    'customer' => $this->customerName(),
                    // the customer's special prices, as on Customer → Special price (user, 25 Oct 2026)
                    'special' => $customerId ? \App\Filament\Resources\CustomerResource::specialPrices(Customer::query()->find($customerId)) : [],
                    // the default price list (user, 28 Oct 2026): the same for every customer, filtered by category / sub-category
                    'defaults' => \App\Filament\Resources\CustomerResource::defaultPrices(),
                    'rows' => $customerId
                        ? app(CustomerQuotationPriceHistory::class)->productHistory((int) $customerId, null, null, $this->historyExcludedQuotationIds(), 100, CurrentCompany::id())
                        : [],
                ]);
            })
            ->modalWidth(MaxWidth::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * "+ New consignor" / "+ New consignee" (user, 26 Oct 2026, as "+ New customer"): adds it to Master Data →
     * Consignor / Consignee, tagged to the selected customer, and picks it for the block.
     */
    public function createPartyAction(): Action
    {
        return Action::make('createParty')
            ->modalHeading(fn (array $arguments) => 'New '.(($arguments['role'] ?? 'consignor') === 'consignee' ? 'consignee' : 'consignor'))
            ->modalSubmitActionLabel('Create and select')
            ->modalWidth(MaxWidth::ThreeExtraLarge)
            ->form([
                // a saved record that looks the same is named, in a banner on top, before another is made (client, 23 Dec 2026)
                \App\Filament\Resources\ConsignorConsigneeResource::similarWarning(),
                \Filament\Forms\Components\TextInput::make('name')->label('Name')->required()->maxLength(255)->live(onBlur: true),
                \Filament\Forms\Components\Grid::make(2)->schema([
                    // every box is needed but the PIC, the postcode and the city (client via user, 3 Jan 2027: a
                    // customer's DO often has no postcode or city)
                    \Filament\Forms\Components\TextInput::make('pic_name')->label('PIC name')->maxLength(150),
                    \Filament\Forms\Components\TextInput::make('phone')->label('Telephone number')->tel()->required()->maxLength(50),
                ]),
                \Filament\Forms\Components\Textarea::make('address')->label('Address')->required()->rows(2)->live(onBlur: true),
                \Filament\Forms\Components\Grid::make(3)->schema([
                    \Filament\Forms\Components\TextInput::make('postcode')->label('Postcode')->maxLength(20),
                    \Filament\Forms\Components\TextInput::make('city')->label('City')->maxLength(100),
                    \Filament\Forms\Components\Select::make('state')->label('State')->required()->options(array_combine(\App\Support\MalaysiaStates::ALL, \App\Support\MalaysiaStates::ALL))->formatStateUsing(fn ($state) => \App\Support\MalaysiaStates::name($state))->native(false),
                ]),
                \Filament\Forms\Components\Select::make('location_id')
                    ->label('Area (price list location)')
                    ->options(fn () => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                $this->switchToOrder((int) ($arguments['order'] ?? $this->activeOrder));
                $index = (int) ($arguments['pair'] ?? 0);
                $role = ($arguments['role'] ?? 'consignor') === 'consignee' ? 'consignee' : 'consignor';

                if (! isset($this->pairs[$index])) {
                    return;
                }

                $party = ConsignorConsignee::query()->create([
                    'company_id' => CurrentCompany::id(),
                    'name' => trim((string) $data['name']),
                    'type' => 'both',
                    'pic_name' => $data['pic_name'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'address' => $data['address'] ?? null,
                    'postcode' => $data['postcode'] ?? null,
                    'city' => $data['city'] ?? null,
                    'state' => $data['state'] ?? null,
                    'location_id' => $data['location_id'] ?? null,
                    'is_active' => true,
                ]);

                if (filled($this->form['customer_id'] ?? null)) {
                    $party->customers()->syncWithoutDetaching([(int) $this->form['customer_id']]);
                }

                $this->savedPartyRows = null;

                // "+ New consignee" of Consignee 2, 3 ... (client, 18 Dec 2026): picked on that consignee
                if ($role === 'consignee' && is_numeric($arguments['stop'] ?? null) && isset($this->pairs[$index]['dropoff_stops'][(int) $arguments['stop']])) {
                    $stop = (int) $arguments['stop'];
                    $this->pairs[$index]['dropoff_stops'][$stop]['party_id'] = (string) $party->id;
                    $this->updatedPairs((string) $party->id, $index.'.dropoff_stops.'.$stop.'.party_id');
                    $this->stashActive();

                    Notification::make()->title('Consignee '.$party->name.' created and selected')->success()->send();

                    return;
                }

                $this->pairs[$index][$role.'_party_id'] = (string) $party->id;
                $this->updatedPairs((string) $party->id, $index.'.'.$role.'_party_id');

                Notification::make()->title(ucfirst($role).' '.$party->name.' created and selected')->success()->send();
            });
    }

    public function productHistoryAction(): Action
    {
        return Action::make('productHistory')
            ->label('Previous records')
            ->modalHeading(fn (array $arguments) => 'Prices & previous records · '.($this->historyItem($arguments)['item_name'] ?? 'product'))
            ->modalDescription(fn () => $this->customerName() ? 'Special price, price list and earlier orders of '.$this->customerName().' for this product.' : null)
            ->modalContent(fn (array $arguments) => view('filament.pages.partials.order-product-history', $this->productHistoryData($arguments)))
            ->modalWidth(MaxWidth::FourExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * What the previous-records modal shows for one product row.
     *
     * @param  array<string, mixed>  $arguments  pair (block index) and item (row index)
     * @return array{item_name: string, location: ?string, customer: ?string, rows: list<array<string, mixed>>}
     */
    public function productHistoryData(array $arguments): array
    {
        $this->switchToOrder((int) ($arguments['order'] ?? $this->activeOrder));
        $item = $this->historyItem($arguments);
        // only a customer of the current company (form.customer_id is client-side state)
        $customerId = filled($this->form['customer_id'] ?? null)
            ? Customer::query()->whereKey($this->form['customer_id'])->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))->value('id')
            : null;
        $toLocationId = $this->pairs[(int) ($arguments['pair'] ?? -1)]['to_location_id'] ?? null;
        $location = filled($toLocationId) ? Location::query()->whereKey($toLocationId)->value('name') : null;

        $name = (string) ($item['item_name'] ?? '');
        $quantity = max(0.01, (float) (($item['quantity'] ?? 1) ?: 1));

        return [
            'item_name' => $name,
            'location' => $location,
            'customer' => $this->customerName(),
            'special' => $customerId && $name !== '' ? $this->specialPricesFor((int) $customerId, $name, $location) : [],
            'default' => $name !== '' ? $this->defaultPricesFor($name, $location, $quantity) : [],
            'rows' => $customerId && filled($item['item_name'] ?? null)
                ? app(CustomerQuotationPriceHistory::class)->productHistory((int) $customerId, (string) $item['item_name'], $location, $this->historyExcludedQuotationIds(), companyId: CurrentCompany::id())
                : [],
        ];
    }

    /**
     * The customer's special prices for the product (Customer → Special pricing), this row's destination first.
     *
     * @return list<array{destination: string, uom: ?string, price: ?float, min_charge: ?float, same: bool}>
     */
    protected function specialPricesFor(int $customerId, string $itemName, ?string $location): array
    {
        $code = app(PriceListRates::class)->customerCode($customerId);
        $uom = $code ? Uom::query()->where('name', $itemName)->first() : null;
        // the customer's special price list (imported by debtor code): one row per destination and quantity range
        $listed = $uom
            ? $uom->rateTiers()->where('customer_code', $code)->with('location:id,name')->orderBy('location_id')->orderBy('min_qty')->get()
                ->map(fn (UomRateTier $tier) => [
                    'destination' => ($tier->location?->name ?? '—').(($tier->drop_off_type ?? 'default') !== DropOffType::Default->value ? ' · '.(\App\Support\DropOffTypes::label((string) $tier->drop_off_type)) : ''),
                    'uom' => 'Qty '.$tier->rangeLabel().($tier->fixed_charge !== null && (float) $tier->fixed_charge > 0 ? ' · RM '.number_format((float) $tier->fixed_charge, 2).' fixed +' : ''),
                    'price' => (float) $tier->price,
                    'min_charge' => $tier->drop_off_min_charge !== null ? (float) $tier->drop_off_min_charge : null,
                    'same' => $location !== null && $tier->location?->name === $location,
                ])
            : collect();

        return $listed->concat($this->customerPricingRows($customerId, $itemName, $location))
            ->sortBy(fn (array $row) => [$row['same'] ? 0 : 1, $row['destination']])
            ->values()
            ->all();
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> Customer → Special pricing rows */
    protected function customerPricingRows(int $customerId, string $itemName, ?string $location): \Illuminate\Support\Collection
    {
        return CustomerPricing::query()
            ->where('customer_id', $customerId)
            ->where('is_active', true)
            ->where('item_name', $itemName)
            ->get()
            ->map(fn (CustomerPricing $row) => [
                'destination' => filled($row->destination) ? (string) $row->destination : 'All areas',
                'uom' => filled($row->uom) ? (string) $row->uom : null,
                'price' => ($row->unit_rate ?? $row->base_price) !== null ? (float) ($row->unit_rate ?? $row->base_price) : null,
                'min_charge' => $row->min_charge !== null ? (float) $row->min_charge : null,
                'same' => $location !== null && (string) $row->destination === $location,
            ]);
    }

    /**
     * The product's price-list (default) rates per location: the quantity tiers of a UOM product, else the one
     * rate of a transport item / lorry; this row's destination first, with the tier its quantity falls in.
     *
     * @return list<array{location: string, same: bool, tiers: list<array{range: string, price: float, active: bool}>, price: ?float}>
     */
    protected function defaultPricesFor(string $itemName, ?string $location, float $quantity): array
    {
        $lookup = app(QuotationPricingLookup::class);

        $uom = Uom::query()->where('name', $itemName)->first();
        // only the destinations the product has a default price to (a UOM product); others: every location
        $rated = $uom ? $uom->rateTiers()->whereNull('customer_code')->distinct()->pluck('location_id')->all() : null;

        return Location::query()->where('is_active', true)->when($rated !== null, fn ($q) => $q->whereIn('id', $rated))->orderBy('name')->pluck('name')
            ->map(function (string $name) use ($lookup, $itemName, $location, $quantity): ?array {
                $active = $lookup->matchedUomTier($itemName, $name, $quantity);
                $tiers = collect($lookup->uomTierBreakdown($itemName, $name))
                    ->map(fn (array $tier) => $tier + ['active' => $active !== null && abs((float) $active->price - $tier['price']) < 0.001 && $tier['range'] === ($active->max_qty ? number_format((float) $active->min_qty, 0).'–'.number_format((float) $active->max_qty, 0) : number_format((float) $active->min_qty, 0).'+')])
                    ->all();
                $price = $tiers === [] ? $lookup->lookup($itemName, $name, $quantity) : null;

                if ($tiers === [] && $price === null) {
                    return null;
                }

                return ['location' => $name, 'same' => $name === $location, 'tiers' => $tiers, 'price' => $price];
            })
            ->filter()
            ->sortBy(fn (array $row) => [$row['same'] ? 0 : 1, $row['location']])
            ->values()
            ->all();
    }

    /** @return array<string, mixed>|null */
    protected function historyItem(array $arguments): ?array
    {
        $this->switchToOrder((int) ($arguments['order'] ?? $this->activeOrder));
        $item = $this->pairs[(int) ($arguments['pair'] ?? -1)]['items'][(int) ($arguments['item'] ?? -1)] ?? null;

        return is_array($item) ? $item : null;
    }

    /** @return array{items: float, minimum: float, total: float, lines: array<int, array<int, float>>, minimums: array<int, ?array>} */
    public function pairTotals(): array
    {
        $lines = [];
        $minimums = [];
        $extras = [];
        $total = 0.0;
        $topUps = 0.0;

        foreach ($this->pairs as $i => $pair) {
            foreach ($pair['items'] as $j => $item) {
                // non-UOM rows only exist when editing an order: they keep the record's quantity
                // (the total keyed in for the row, when there is one: lineAmount)
                $lines[$i][$j] = $this->lineAmount($item) ?? 0.0;
                $total += $lines[$i][$j];
            }

            $minimums[$i] = $this->pairMinimum($i, $lines[$i] ?? []);
            // the minimum charge top-up and the extra drop-off charge (user, 10 Nov 2026)
            $topUps += (float) ($minimums[$i]['top_up'] ?? 0) + (float) ($minimums[$i]['extra_total'] ?? 0);
            // forklift, manpower ... on top, outside the minimum (client, 21 Dec 2026)
            $extras[$i] = round(array_sum(array_column(OrderMinimumCharge::cleanCharges($pair['extra_charges'] ?? []), 'amount')), 2);
            $topUps += $extras[$i];
        }

        // SST (user, 3 Nov 2026): on each record's products and top-up, for a customer ticked "Charge SST"
        $customer = filled($this->form['customer_id'] ?? null) ? \App\Domains\MasterData\Models\Customer::query()->find($this->form['customer_id']) : null;
        $taxes = [];
        $tax = 0.0;

        foreach ($this->pairs as $i => $pair) {
            $taxes[$i] = \App\Support\QuotationMatrix::sstFor($customer, array_sum($lines[$i] ?? []) + (float) ($minimums[$i]['top_up'] ?? 0) + (float) ($minimums[$i]['extra_total'] ?? 0) + (float) ($extras[$i] ?? 0));
            $tax += $taxes[$i];
        }

        return ['items' => round($total, 2), 'minimum' => round($topUps, 2), 'sst' => round($tax, 2), 'total' => round($total + $topUps + $tax, 2), 'lines' => $lines, 'minimums' => $minimums, 'taxes' => $taxes, 'extras' => $extras];
    }

    /**
     * A row's total: the unit price x the quantity, as always - or the total the staff keyed in, kept as keyed while it
     * still is that unit price (client, 6 Dec 2026). A quantity or unit price changed afterwards sums up again.
     */
    public function lineAmount(array &$item): ?float
    {
        $price = $this->effectivePrice($item);

        if ($price === null) {
            $item['fixed_total'] = '';

            return null;
        }

        $qty = max(0.01, (float) (($item['quantity'] ?? 1) ?: 1));
        $fixed = is_numeric($item['fixed_total'] ?? null) ? round((float) $item['fixed_total'], 2) : null;

        if (\App\Support\QuotationMatrix::fixedTotalFits($fixed, $qty, $price)) {
            return $fixed;
        }

        $item['fixed_total'] = '';

        return round($price * $qty, 2);
    }

    /** A row's unit price: its rate, else the price keyed in for a product without one. */
    public function effectivePrice(array $item): ?float
    {
        if (is_numeric($item['manual_price'] ?? null)) {
            return round((float) $item['manual_price'], 2);
        }

        return $item['unit_price'] !== null ? (float) $item['unit_price'] : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Save
    |--------------------------------------------------------------------------
    */

    /** @return array<string, string> */
    protected function orderValidationRules(): array
    {
        // each block's payment term: one its customer type (or, editing, its record) allows
        $terms = [];

        foreach (array_keys($this->pairs) as $index) {
            $terms['pairs.'.$index.'.order_type'] = 'required|in:'.implode(',', array_keys($this->pairOrderTypeOptions($index)));
        }

        return $terms + [
            'form.customer_id' => 'required|exists:customers,id',
            'form.customer_address' => 'nullable|string|max:2000',
            'form.customer_pic_name' => 'nullable|string|max:255',
            'form.customer_pic_phone' => 'nullable|string|max:50',
            'form.customer_pics_extra' => 'array',
            'form.customer_pics_extra.*.name' => 'nullable|string|max:255',
            'form.customer_pics_extra.*.phone' => 'nullable|string|max:50',
            'pairs.*.consignor_pics_extra' => 'array',
            'pairs.*.consignor_pics_extra.*.name' => 'nullable|string|max:255',
            'pairs.*.consignor_pics_extra.*.phone' => 'nullable|string|max:50',
            'pairs.*.consignee_pics_extra' => 'array',
            'pairs.*.consignee_pics_extra.*.name' => 'nullable|string|max:255',
            'pairs.*.consignee_pics_extra.*.phone' => 'nullable|string|max:50',
            // optional; when picked it must be one of the listed channels
            'form.received_through' => 'nullable|in:'.implode(',', array_keys($this->receivedThroughOptions())),
            'form.salesperson_id' => 'nullable|exists:users,id',
            // required only where there is a branch to choose (a company without branches keeps its own prefix)
            'form.sa_location_id' => ($this->needsBranchChoice() && ! $this->isQuote() && $this->branchChoiceOptions() !== [] ? 'required' : 'nullable').'|exists:sa_locations,id',
            'pairs' => 'required|array|min:1',
            // optional: a blank consignor / consignee is saved blank (see pairData)
            'pairs.*.consignor_name' => 'nullable|string|max:255',
            'pairs.*.consignee_name' => 'nullable|string|max:255',
            'pairs.*.service_type' => 'required|in:'.implode(',', array_keys($this->serviceTypeOptions())),
            // a Customer Drop Off names its store (user, 10 Nov 2026)
            'pairs.*.store_id' => $this->isQuote() ? 'nullable|exists:stores,id' : 'nullable|required_if:pairs.*.service_type,'.ServiceType::Store->value.'|exists:stores,id',
            'pairs.*.consignee_store_id' => 'nullable|required_if:pairs.*.consignee_mode,store|exists:stores,id',
            'pairs.*.consignor_pic_name' => 'nullable|string|max:255',
            'pairs.*.consignor_pic_phone' => 'nullable|string|max:50',
            'pairs.*.consignee_pic_name' => 'nullable|string|max:255',
            'pairs.*.consignee_pic_phone' => 'nullable|string|max:50',
            'pairs.*.pickup_location' => 'nullable|string|max:2000',
            'pairs.*.drop_off_location' => 'nullable|string|max:2000',
            'pairs.*.to_location_id' => 'nullable|exists:locations,id',
            'pairs.*.from_location_id' => 'nullable|exists:locations,id',
            // with several stops the DO numbers are on the stops
            // the DO number sits on the extra addresses when a side has several (user, 28 Oct 2026)
            // several DO numbers in one box, separated by a comma, or "-" when the customer has none (client, 17 Nov 2026)
            'pairs.*.customer_do_number' => ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                $index = (int) explode('.', $attribute)[1];
                $pair = $this->pairs[$index] ?? [];

                // required on every record (user, 3 Nov 2026: it stays with several addresses too)
                if (blank($value)) {
                    $fail('The DO number is required.');
                }
            }],
            'pairs.*.pickup_stops' => 'array',
            'pairs.*.pickup_stops.*.location' => 'nullable|string|max:500',
            // no DO number on the consignor side (client, 17 Nov 2026): it is keyed in per consignee
            'pairs.*.pickup_stops.*.do_number' => 'nullable|string|max:255',
            'pairs.*.pickup_stops.*.pics_extra' => 'nullable|array',
            'pairs.*.pickup_stops.*.pics_extra.*.name' => 'nullable|string|max:255',
            'pairs.*.pickup_stops.*.pics_extra.*.phone' => 'nullable|string|max:50',
            'pairs.*.dropoff_stops' => 'array',
            'pairs.*.dropoff_stops.*.name' => 'nullable|string|max:150',
            'pairs.*.dropoff_stops.*.pic_name' => 'nullable|string|max:100',
            'pairs.*.dropoff_stops.*.pic_phone' => 'nullable|string|max:50',
            'pairs.*.dropoff_stops.*.location' => 'nullable|string|max:500',
            'pairs.*.dropoff_stops.*.location_id' => 'nullable|exists:locations,id',
            'pairs.*.dropoff_stops.*.do_number' => 'required_if:pairs.*.multi_dropoff,true|nullable|string|max:255',
            // becomes the CSN date when the record's CSN is created
            // optional free text (a remark, e.g. "Mon 13/10 before noon"); not the CSN date
            'pairs.*.expected_delivery_date' => 'nullable|string|max:255',
            'pairs.*.pickup_date' => 'nullable|date|after_or_equal:today',
            'pairs.*.lorry_id' => 'nullable|exists:lorries,id',
            'pairs.*.transfer_code' => 'nullable|string|max:20',
            'pairs.*.csn_assign' => 'nullable|array',
            'pairs.*.csn_assign.*.transfer_code' => 'nullable|string|max:20',
            'pairs.*.csn_assign.*.lorry_id' => 'nullable|exists:lorries,id',
            'pairs.*.drop_off_type' => 'required|in:'.implode(',', array_keys(\App\Support\DropOffTypes::options())),
            'pairs.*.items' => 'required|array|min:1',
            'pairs.*.items.*.item_name' => 'required|string|max:255',
            'pairs.*.items.*.quantity' => 'required|integer|min:1',
            // price keyed in for a product without a rate
            'pairs.*.items.*.manual_price' => 'nullable|numeric|min:0|max:9999999',
            'pairs.*.items.*.line_total' => 'nullable|numeric|min:0|max:99999999',
            // photos of each product row (same file rule as before: images or PDF, 8 MB)
            'pairs.*.items.*.photos' => 'nullable|array',
            'pairs.*.items.*.photos.*' => self::PHOTO_RULE,
            ...$this->measurementSizeRules(),
        ];
    }

    /**
     * Create order (user, 10 Nov 2026): a Measurement row needs its L, W and H (0 allowed, e.g. a flat item); the
     * weight stays optional. Not an "Other" product (no sizes asked) and not the quotation (its own min – max ranges).
     *
     * @return array<string, string>
     */
    protected function measurementSizeRules(): array
    {
        if ($this->isQuote()) {
            return [];
        }

        $rules = [];

        foreach ($this->pairs as $i => $pair) {
            foreach ((array) ($pair['items'] ?? []) as $j => $item) {
                if ($this->itemKind($item) !== Uom::MEASUREMENT || ($item['sub_category'] ?? '') === self::OTHER_PRODUCT || blank($item['sub_category'] ?? null)) {
                    continue;
                }

                // optional on the admin form (user, 26 Nov 2026: the price can be keyed in without the size); a number
                // when entered. The customer portal still asks for them.
                foreach (['length', 'width', 'height'] as $dim) {
                    $rules["pairs.{$i}.items.{$j}.{$dim}"] = 'nullable|numeric|min:0|max:99999';
                }
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    protected function orderValidationMessages(): array
    {
        return [
            'pairs.*.order_type.required' => 'Choose the payment term.',
            'pairs.*.order_type.in' => 'This payment term is not available for the customer\'s type.',
            'pairs.*.store_id.required_if' => 'Select the store the consignor brings the goods to.',
            'pairs.*.consignee_store_id.required_if' => 'Select the store the customer collects the goods from.',
            'pairs.*.customer_do_number.required' => 'Enter the DO number for every consignor & consignee block.',
            'pairs.*.items.*.item_name.required' => 'Select a product for every item row.',
            'pairs.*.store_id.required_if' => 'Select the store the customer drops the goods at.',
            'pairs.*.items.*.length.required' => 'Enter L (0 if none).',
            'pairs.*.items.*.width.required' => 'Enter W (0 if none).',
            'pairs.*.items.*.height.required' => 'Enter H (0 if none).',
            'pairs.*.items.*.length.numeric' => 'L must be a number.',
            'pairs.*.items.*.width.numeric' => 'W must be a number.',
            'pairs.*.items.*.height.numeric' => 'H must be a number.',
        ];
    }

    /**
     * One consignor & consignee block as the order actions take it (Create and Edit order):
     * - a blank consignor or consignee is saved blank (the record's price column keeps the To location's name);
     * - Pickup: the pickup location typed or picked; Store: the store (and its branch), the pickup location shown
     *   (the store's address unless edited);
     * - the drop-off location: the saved address picked or the new one typed.
     *
     * @param  array<string, mixed>  $pair
     * @return array<string, mixed>
     */
    protected function pairData(array $pair, int $index): array
    {
        $text = fn (mixed $value): ?string => ($value = trim((string) $value)) !== '' ? $value : null;
        $store = ($pair['service_type'] ?? '') === ServiceType::Store->value;
        $storeRow = $store && filled($pair['store_id'] ?? null) ? Store::query()->find($pair['store_id']) : null;
        $toLocationId = filled($pair['to_location_id'] ?? null) ? (int) $pair['to_location_id'] : null;
        $pickup = $text($pair['pickup_location'] ?? null);
        $csnRows = $this->csnRows($pair);
        $codeId = fn (mixed $code) => filled($code)
            ? \App\Domains\MasterData\Models\TransferCode::query()->where('is_active', true)->where('code', (string) $code)->value('id')
            : null;

        return [
            'consignor_name' => $text($pair['consignor_name'] ?? null),
            'service_type' => $store ? ServiceType::Store->value : ServiceType::Pickup->value,
            'store_id' => $storeRow?->id,
            'store_branch_id' => $storeRow?->branch_id ?? ($store && filled($pair['legacy_store_branch_id'] ?? null) ? (int) $pair['legacy_store_branch_id'] : null),
            'from_location_id' => filled($pair['from_location_id'] ?? null) ? (int) $pair['from_location_id'] : null,
            // the PICs of each side joined, "A / B" (user, 10 Nov 2026)
            'consignor_pic_name' => $text(static::pairPics($pair, 'consignor')['name']),
            'consignor_pic_phone' => $text(static::pairPics($pair, 'consignor')['phone']),
            'pickup_location' => $pickup,
            'consignee_name' => $text($pair['consignee_name'] ?? null),
            'to_location_id' => $toLocationId,
            'consignee_pic_name' => $text(static::pairPics($pair, 'consignee')['name']),
            'consignee_pic_phone' => $text(static::pairPics($pair, 'consignee')['phone']),
            'drop_off_location' => $text($pair['drop_off_location'] ?? null),
            'drop_off_type' => ($pair['drop_off_type'] ?? '') ?: DropOffType::Default->value,
            'no_minimum' => $this->noMinimumOf($pair),
            'extra_charges' => OrderMinimumCharge::cleanCharges($pair['extra_charges'] ?? []),
            // the block's own payment term (Cash / COD / Credit / Term)
            'order_type' => ($pair['order_type'] ?? '') ?: ($this->form['order_type'] ?? null),
            'customer_do_number' => $text($pair['customer_do_number'] ?? null),
            'expected_delivery_date' => $text($pair['expected_delivery_date'] ?? null),
            // a Customer Drop Off has no pickup (user, 19 Nov 2026): no field on the form, its date is the order's day
            'pickup_date' => $store ? today()->toDateString() : $text($pair['pickup_date'] ?? null),
            // a record with the per-CSN fields (csnRows) keeps a row per CSN instead of the one lorry / code
            'lorry_id' => $csnRows === [] && filled($pair['lorry_id'] ?? null) ? (int) $pair['lorry_id'] : null,
            'transfer_code_id' => $csnRows === [] ? $codeId($pair['transfer_code'] ?? null) : null,
            'csn_assignments' => $csnRows === [] ? null : array_map(fn (int $n) => [
                'lorry_id' => filled($pair['csn_assign'][$n]['lorry_id'] ?? null) ? (int) $pair['csn_assign'][$n]['lorry_id'] : null,
                'transfer_code_id' => $codeId($pair['csn_assign'][$n]['transfer_code'] ?? null),
            ], array_keys($csnRows)),
            'instructions' => $text($pair['instructions'] ?? null),
            'admin_notes' => $text($pair['admin_notes'] ?? null),
            // Consignee 1 (the record's own consignee, PICs joined) is saved as the first drop-off stop
            'stops' => \App\Support\OrderStops::merge(['consignee_pic_name' => $text(static::pairPics($pair, 'consignee')['name']), 'consignee_pic_phone' => $text(static::pairPics($pair, 'consignee')['phone'])] + $pair) ?: null,
            'consignee_mode' => ($pair['consignee_mode'] ?? '') === 'store' ? 'store' : 'deliver',
            'consignee_store_id' => ($pair['consignee_mode'] ?? '') === 'store' ? (($pair['consignee_store_id'] ?? null) ?: null) : null,
            'items' => array_map(fn (array $item) => [
                'line_type' => ($item['line_type'] ?? null) ?: null,
                'catalog_key' => ($item['catalog_key'] ?? null) ?: null,
                'item_name' => (string) ($item['item_name'] ?? ''),
                'uom' => ($item['uom'] ?? null) ?: null,
                'quantity' => $item['quantity'] ?? 1,
                // the piece's weight in kg (a product priced per kg is priced from it)
                'weight' => is_numeric($item['weight'] ?? null) ? (float) $item['weight'] : null,
                // the L, W, H entered (client, 29 Nov 2026): what the order and its documents show, not the size band
                'dimensions' => \App\Support\ItemLabel::size($item),
                // the unit price box: the special / default price, or the price changed / keyed in by hand
                'unit_price' => $this->showPrices() ? $this->effectivePrice($item) : null,
                // the line total keyed in, kept as keyed; null = the unit price x the quantity
                'fixed_total' => $this->showPrices() && is_numeric($item['fixed_total'] ?? null) && $this->lineAmount($item) === round((float) $item['fixed_total'], 2) ? round((float) $item['fixed_total'], 2) : null,
            ], $pair['items'] ?? []),
        ];
    }

    /**
     * Creates every order of the page. Each one is checked first; an order with a mistake opens with its errors.
     * Then all are saved together, and for an order with "Record payment now" its Cash records are confirmed, paid
     * and billed (Cash Bill + CSN; a Cash / Pay at Counter payment waits for a second user's approval).
     */
    public function save(): void
    {
        // the order's emails (order confirmed, payment approved, Cash Bill issued) go out after the page has its
        // answer (user, 11 Nov 2026: three SMTP sends in a row held the page on "loading")
        \App\Domains\Notification\Actions\SendNotification::$afterResponse = true;

        try {
            $this->saveOrders();
        } finally {
            \App\Domains\Notification\Actions\SendNotification::$afterResponse = false;
        }
    }

    /**
     * Postcode and State keyed under an address box (user, 19 Dec 2026) go to the end of that address,
     * "..., 43000 Selangor", as the customer portal's order form does; the boxes are then empty again.
     */
    public static function addressWithPostcodeState(mixed $address, mixed $postcode, mixed $state, mixed $city = null): string
    {
        $address = trim((string) $address);
        // a part the address names already is not written again ("..., 43000 Kajang, Selangor"). Named = standing as
        // a piece of its own (client, 24 Dec 2026): "Taman Johor Jaya" does not name the state Johor - the State box
        // went empty after a save, the state was left out of the address
        $fresh = fn (string $part, string $kind) => $part !== '' && ! \App\Support\AddressNames::has($address, $part, $kind);
        // the City after the Postcode (client, 23 Dec 2026): "43000 Kajang", then ", Selangor"
        $postcode = trim((string) $postcode);
        $town = trim((string) $city, " \t\n\r,");
        $town = implode(' ', array_filter([$fresh($postcode, \App\Support\AddressNames::POSTCODE) ? $postcode : '', $fresh($town, \App\Support\AddressNames::CITY) ? $town : '']));
        $stateName = (string) (\App\Support\MalaysiaStates::name(is_string($state) ? $state : null) ?? '');
        $tail = trim(implode(filled($city) ? ', ' : ' ', array_filter([$town, $fresh($stateName, \App\Support\AddressNames::STATE) ? $stateName : ''])));
        // behind an address written in capitals the city and state are in capitals too (client, 24 Dec 2026:
        // "..., 47000 SUNGAI BULOH, Selangor"); the State box reads it back in the list's spelling
        $tail = \App\Support\AddressNames::inCaseOf($address, $tail);

        // the address ends with all of it already - as pieces of its own, not as the end of another name (full scan,
        // 24 Dec 2026: "..., 45000 Kuala Selangor" ends with "Selangor" and the state was left out)
        if ($tail === '' || ($address !== '' && preg_match('/(^|[,\n])\s*'.preg_quote($tail, '/').'$/iu', $address))) {
            return $address;
        }

        return $address === '' ? $tail : rtrim($address, " ,\r\n\t").', '.$tail;
    }

    /**
     * The other way round (client, 23 Dec 2026: Edit opened with the Postcode, City and State boxes empty and the whole
     * address in the address box): an address that ends with ", 43000 Kajang, Selangor" as [street, postcode, city,
     * state]. Null when it does not end so, when nothing would be left of the street, or when joining the parts
     * again would not give the same address.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}|null
     */
    public static function addressApart(mixed $address): ?array
    {
        $address = trim((string) $address);

        if (! preg_match('/^(.*[,\n])\s*(\d{5})(?!\d)(?:(?:[ \t]+|\s*,\s*)([^,\n]+?))?(?:\s*,\s*([^,\n]+?))?$/su', $address, $m)) {
            return null;
        }

        $street = rtrim($m[1], " ,\r\n\t");
        $city = trim((string) ($m[3] ?? ''));
        $state = trim((string) ($m[4] ?? ''));
        $known = fn (string $name) => in_array(\App\Support\MalaysiaStates::name($name), \App\Support\MalaysiaStates::ALL, true);

        // "..., 43000 Selangor": the word after the postcode is the state
        if ($state === '' && $city !== '' && $known($city)) {
            [$city, $state] = ['', $city];
        }

        if ($street === '' || ($state !== '' && ! $known($state))) {
            return null;
        }

        // an old spelling of the state ("Penang") reads as the list's ("Pulau Pinang")
        $typed = $state;
        $state = $state === '' ? '' : (string) \App\Support\MalaysiaStates::name($state);
        $listed = $typed === '' ? $address : mb_substr($address, 0, mb_strlen($address) - mb_strlen($typed)).$state;

        // commas and spaces aside ("JALAN DEMO,, 50450 KL"): the save writes the address back as it was
        $plain = fn (string $text) => mb_strtolower(trim((string) preg_replace('/[\s,]+/u', ' ', $text)));

        return $plain(static::addressWithPostcodeState($street, $m[2], $state, $city)) === $plain($listed)
            ? [$street, $m[2], $city, $state]
            : null;
    }

    /**
     * Before the page is drawn: an address that ends with its postcode, city and state shows them in the boxes under
     * it, and the street alone in the address box - on Create, on Edit and after a save that was refused. A box that
     * says something else than the address is left alone. The address as it was is kept beside it ("…_full"), so a
     * save that changes nothing writes the very same text back.
     */
    protected function splitPostcodeState(): void
    {
        $split = function (array &$row, string $key, string $prefix): void {
            if (blank($row[$key] ?? null) || ! is_string($row[$key]) || ! ($parts = static::addressApart($row[$key]))) {
                return;
            }

            [$street, $postcode, $city, $state] = $parts;
            $boxes = ['postcode' => $postcode, 'city' => $city, 'state' => $state];

            foreach ($boxes as $box => $part) {
                $typed = trim((string) ($row[$prefix.$box] ?? ''));
                $typed = $box === 'state' ? (string) (\App\Support\MalaysiaStates::name($typed) ?? '') : $typed;

                if ($typed !== '' && $part !== '' && mb_strtolower($typed) !== mb_strtolower($part)) {
                    return;
                }
            }

            $row[$key.'_full'] = $row[$key];
            $row[$key] = $street;

            foreach ($boxes as $box => $part) {
                if (blank($row[$prefix.$box] ?? null)) {
                    $row[$prefix.$box] = $part;
                }
            }
        };

        $split($this->form, 'customer_address', 'customer_');

        foreach ($this->pairs as &$pair) {
            if (! is_array($pair)) {
                continue;
            }

            if (($pair['service_type'] ?? '') !== ServiceType::Store->value) {
                $split($pair, 'pickup_location', 'pickup_');
            }

            if (($pair['consignee_mode'] ?? '') !== 'store') {
                $split($pair, 'drop_off_location', 'drop_off_');
            }

            foreach (['pickup_stops', 'dropoff_stops'] as $stops) {
                foreach ((array) ($pair[$stops] ?? []) as $si => $stop) {
                    if (is_array($stop)) {
                        $split($stop, 'location', '');
                        $pair[$stops][$si] = $stop;
                    }
                }
            }
        }
        unset($pair);
    }

    /** Every order on the page, and the working copy: the Postcode / State boxes joined into their address. */
    protected function mergePostcodeState(): void
    {
        $join = function (array &$row, string $key, string $prefix, bool $own = true): void {
            if ($own && (filled($row[$prefix.'postcode'] ?? null) || filled($row[$prefix.'state'] ?? null) || filled($row[$prefix.'city'] ?? null))) {
                $joined = static::addressWithPostcodeState($row[$key] ?? '', $row[$prefix.'postcode'] ?? '', $row[$prefix.'state'] ?? '', $row[$prefix.'city'] ?? '');
                $full = $row[$key.'_full'] ?? null;
                $now = array_map('mb_strtolower', [trim((string) ($row[$key] ?? '')), trim((string) ($row[$prefix.'postcode'] ?? '')), trim((string) ($row[$prefix.'city'] ?? '')), (string) (\App\Support\MalaysiaStates::name(is_string($row[$prefix.'state'] ?? null) ? $row[$prefix.'state'] : null) ?? '')]);
                // nothing changed since the page took the address apart: the very same text again
                $row[$key] = is_string($full) && array_map('mb_strtolower', static::addressApart($full) ?? []) === $now ? $full : $joined;
            }
            unset($row[$prefix.'postcode'], $row[$prefix.'state'], $row[$prefix.'city'], $row[$key.'_full']);
        };

        $merge = function (array &$form, array &$pairs) use ($join): void {
            $join($form, 'customer_address', 'customer_');

            foreach ($pairs as &$pair) {
                if (! is_array($pair)) {
                    continue;
                }

                // not on a Store side: that address is the store's own
                $join($pair, 'pickup_location', 'pickup_', ($pair['service_type'] ?? '') !== ServiceType::Store->value);
                $join($pair, 'drop_off_location', 'drop_off_', ($pair['consignee_mode'] ?? '') !== 'store');

                foreach (['pickup_stops', 'dropoff_stops'] as $stops) {
                    foreach ((array) ($pair[$stops] ?? []) as $si => $stop) {
                        if (is_array($stop)) {
                            $join($stop, 'location', '');
                            $pair[$stops][$si] = $stop;
                        }
                    }
                }
            }
            unset($pair);
        };

        foreach ($this->orders as $index => $order) {
            $form = (array) ($order['form'] ?? []);
            $pairs = (array) ($order['pairs'] ?? []);
            $merge($form, $pairs);
            $this->orders[$index]['form'] = $form;
            $this->orders[$index]['pairs'] = $pairs;
        }

        $merge($this->form, $this->pairs);
    }

    protected function saveOrders(): void
    {
        $this->mergePostcodeState();

        $branch = CurrentCompany::branch();
        $company = Filament::getTenant();

        if (! $branch) {
            Notification::make()->title('Select a company first')->danger()->send();

            return;
        }

        $this->stashActive();
        $this->resetErrorBag();
        $this->errorOrder = null;

        // Settings > Period Lock (client's no. 26, 22 Dec 2026): no order dated in a closed month
        foreach ($this->orders as $one) {
            if ($locked = \App\Support\PeriodLock::blocked('order', ($one['form']['order_date'] ?? '') ?: now()->toDateString(), CurrentCompany::id())) {
                Notification::make()->title($locked)->danger()->send();

                return;
            }
        }

        $open = $this->activeOrder;

        foreach (array_keys($this->orders) as $index) {
            $this->useOrder($index);
            $this->validateWorkingOrder();
            $this->validateOrderPayment();
        }

        $this->useOrder($open);

        // the payment of every order ticked "Pay now"
        $payPlan = null;

        $creditParts = $this->creditParts();
        // the extra money pays everything: nothing more is received
        $creditPaysAll = $creditParts !== [] && array_sum($this->payDues()) <= 0.004;

        if (! $creditPaysAll && collect($this->orders)->contains(fn (array $order) => $order['pay_now'] ?? false)) {
            $this->validatePaymentDetails();
            $payPlan = $this->paymentPlan();

            if (! $payPlan['ok']) {
                $this->flagInvalid();

                throw ValidationException::withMessages(['payment.amount_received' => $payPlan['received'] <= 0
                    ? 'Enter the amount received (blank = the full amount).'
                    : 'Split the RM '.number_format($payPlan['received'], 2).' received over the orders (Paying): together the amount received, each at most its total'.(abs($payPlan['left']) >= 0.005 ? ' · RM '.number_format(abs($payPlan['left']), 2).' '.($payPlan['left'] > 0 ? 'still to give' : 'too much') : '').'.']);
            }
        }

        $receiptPaths = null;
        // the orders paid now are one payment (one line per customer in Payment review; user, 10 Dec 2026)
        $paymentGroup = (string) \Illuminate\Support\Str::uuid();

        $created = [];

        try {
            DB::transaction(function () use (&$created, $branch, $company) {
                foreach (array_keys($this->orders) as $index) {
                    $this->useOrder($index);
                    $created[$index] = $this->createActiveOrder($branch, $company instanceof \App\Domains\MasterData\Models\Company ? $company : null);
                }
            });
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $lines = [];

        foreach ($created as $index => $result) {
            $orders = $result['orders'];
            $enquiry = $result['enquiry'];
            $paid = [];

            // an order given nothing of a short payment is created without a payment
            $payAmount = $payPlan && ! $payPlan['full'] ? round((float) ($payPlan['amounts']['o'.$index] ?? 0), 2) : null;

            $creditPart = round((float) ($creditParts['o'.$index] ?? 0), 2);

            if (($this->orders[$index]['pay_now'] ?? false) && ($payAmount !== 0.0 || $creditPart > 0)) {
                // the proof files are stored once and kept with every order paid now
                $receiptPaths ??= collect($this->paymentProofs)
                    ->filter(fn ($file) => $file instanceof TemporaryUploadedFile)
                    ->map(fn (TemporaryUploadedFile $file) => $file->store('payment-receipts/order-entry/'.now()->format('Y-m'), 'public'))
                    ->values()
                    ->all();

                $paid = app(RecordOrderCreationPayment::class)->execute($orders, [
                    'credit' => $creditPart,
                    'method' => $this->payment['method'] ?? null,
                    'payment_date' => $this->payment['payment_date'] ?? now()->toDateString(),
                    'reference' => $this->payment['reference'] ?? null,
                    'receipt_paths' => $receiptPaths,
                    // null = in full; else this order's part of a short payment
                    'amount' => $payAmount,
                    'payment_group' => $paymentGroup,
                ], auth()->user());
            }

            // "Confirm, pay & print": Term / COD records are confirmed and a Customer Drop Off's goods are at the
            // counter, so every record has its CSN now
            if ($this->printAfterSave) {
                $paid = [...$paid, ...app(\App\Domains\Quotation\Actions\ExpressCounterOrder::class)->execute($orders, auth()->user())];
            }

            // products kept without a price yet (no price-list rate): priced under Items & pricing
            $unpriced = $orders->flatMap(fn ($order) => $order->lines->whereNull('unit_price')->pluck('item_name'))->unique()->values();
            $lines[] = 'Order '.$result['enquiries']->map->orderNumber()->implode(', ').': '.$orders->pluck('number')->implode(', ')
                .($paid !== [] ? ' · '.collect($paid)->map(fn (array $p) => $p['number'].' '.$p['message'])->implode('; ') : '')
                .(! $enquiry->salesperson_id ? ' · assign a salesperson to continue' : '')
                .($enquiry->salesperson_id && $unpriced->isNotEmpty() ? ' · no price yet for '.$unpriced->implode(', ') : '');
        }

        if ($payPlan && $payPlan['change'] > 0.004) {
            $lines[] = 'Change to give back to the customer: RM '.number_format($payPlan['change'], 2);
        }

        $first = $created[0]['orders']->first();

        Notification::make()
            ->title(collect($created)->sum(fn (array $one) => $one['enquiries']->count()) === 1 ? 'Order '.$created[0]['enquiry']->orderNumber().' created' : collect($created)->sum(fn (array $one) => $one['enquiries']->count()).' orders created')
            ->body(implode("\n", $lines))
            ->success()
            ->persistent()
            ->send();

        // "Confirm, pay & print" (client, 23 Nov 2026): the new tab opened by the click shows ONE PDF with every document
        // to print - Cash Bill + CSN, Proforma + CSN (COD) or the CSN twice (Credit / Term) - of every order saved
        if ($this->printAfterSave) {
            $this->printTabUrl = \App\Support\OrderPrintSet::url(collect($created)->flatMap(fn (array $one) => $one['orders'])->map->fresh()->filter());
        }

        // the merger is not installed: the CSN alone, as before
        if ($this->printAfterSave && $this->printTabUrl === null && count($created) === 1) {
            $csn = \App\Domains\Consignment\Models\ConsignmentNote::query()
                ->whereIn('quotation_id', $created[0]['orders']->pluck('id'))
                ->orderBy('id')
                ->first();
            $this->printTabUrl = $csn ? \App\Filament\Resources\ConsignmentNoteResource::pdfUrl($csn) : null;

            // say so (user, 30 Nov 2026: on the server only the CSN opened, with no OFFICE USE / CUSTOMER COPY above
            // its barcode, and nobody could tell why): the set and its copy labels need the merger library
            if (! \App\Support\OrderPrintSet::available()) {
                Notification::make()
                    ->title('Only the CSN could be opened')
                    ->body("The server is missing the PDF library that puts the documents into one file (Cash Bill / Proforma + CSN, with CUSTOMER COPY / OFFICE USE above the barcode).\nAsk the administrator to run \"composer install\" on the server.")
                    ->warning()
                    ->persistent()
                    ->send();
            }
        }

        // "Confirm, pay & print": the order page opens the Cash Bill and CSN to print
        // several orders (also the consignor & consignee blocks of one form, each its own order): the Orders list
        $single = collect($created)->sum(fn (array $one) => $one['enquiries']->count()) === 1;

        $this->redirect(match (true) {
            $single && $this->printAfterSave => OrderDetail::urlFor('order', $first->id).'?tab=documents&print=1',
            $single => OrderDetail::urlFor('order', $first->id).'?tab=pricing',
            default => Orders::getUrl(),
        }, navigate: false);
    }

    /**
     * Checks the working order's section 1 and blocks (orderValidationRules); an error stays on the page under its
     * field (form.x / pairs.i.x of that order).
     */
    protected function validateWorkingOrder(): void
    {
        $this->resetErrorBag();
        $data = ['form' => $this->form, 'pairs' => $this->pairs];

        $validator = Validator::make($data, $this->orderValidationRules(), $this->orderValidationMessages());

        if ($validator->fails()) {
            // the page shows the errors on this order
            $this->errorOrder = $this->activeOrder;
            $this->dispatch('og-order-opened', order: $this->activeOrder);
            $this->flagInvalid(count($validator->errors()->keys()));

            throw new ValidationException($validator);
        }
    }

    /**
     * A field failed the check (user, 19 Nov 2026): a notice says how many, and the page scrolls to the first one -
     * each is outlined in red with its message under it, so nobody reads the form top to bottom to find it.
     */
    protected function flagInvalid(int $count = 1): void
    {
        Notification::make()
            ->title($count > 1 ? $count.' fields need your attention' : 'A field needs your attention')
            ->body('Marked in red on the form.')
            ->danger()
            ->send();
        $this->dispatch('og-order-invalid');
    }

    /** The payment of the orders ticked "Pay now": a method and date (one payment for all of them). */
    protected function validatePaymentDetails(): void
    {
        try {
            $this->validatePaymentFields();
        } catch (ValidationException $e) {
            $this->flagInvalid(count($e->errors()));

            throw $e;
        }
    }

    protected function validatePaymentFields(): void
    {
        $this->validate([
            'payment.method' => 'required|in:'.implode(',', array_keys($this->paymentMethodOptions())),
            'payment.payment_date' => 'required|date|before_or_equal:today',
            'payment.reference' => 'nullable|string|max:100',
            'paymentProofs' => 'array|max:10',
            'paymentProofs.*' => self::PHOTO_RULE,
        ], [], ['payment.method' => 'payment method', 'payment.payment_date' => 'payment date', 'paymentProofs.*' => 'payment proof']);
    }

    /** An order ticked "Pay now": a Cash record and every product of it priced. */
    protected function validateOrderPayment(): void
    {
        if (! $this->payNow) {
            return;
        }

        $problem = match (true) {
            $this->cashRecordCount() === 0 => 'Recording the payment now needs a consignor & consignee with the Cash payment term.',
            ! $this->showPrices() => 'Assign a salesperson so the order is priced before recording its payment.',
            collect($this->pairs)->where('order_type', OrderType::Cash->value)->contains(fn (array $pair) => collect($pair['items'] ?? [])->contains(fn (array $item) => $this->effectivePrice($item) === null)) => 'Enter a price for every product of the Cash consignor & consignee before recording the payment.',
            default => null,
        };

        if ($problem) {
            $this->flagInvalid();

            throw ValidationException::withMessages(['payment.record' => $problem]);
        }
    }

    /** @return array{enquiry: \App\Domains\Quotation\Models\PortalEnquiry, orders: \Illuminate\Support\Collection} */
    protected function createActiveOrder(Branch $branch, ?\App\Domains\MasterData\Models\Company $company): array
    {
            // each block with the photos of its products (stored now, kept with that block's record)
            $blocks = array_values($this->pairs);
            $pairs = array_map(fn (array $pair, int $index) => $this->pairDataWithPhotos($pair, $index), $blocks, array_keys($blocks));

            // each consignor & consignee is an order of its own (user, 9 Dec 2026): its own order number, with its
            // own branch's prefix (a Shah Alam store record and a KL pick-up were both OFSA...), and its own Cash
            // Bill / invoice. Until then the blocks of one form were records of one order number.
            $enquiries = collect();
            $orders = collect();

            foreach ($pairs as $pair) {
                $one = $this->createOrderOf([$pair], $branch, $company);
                $enquiries->push($one['enquiry']);
                $orders = $orders->merge($one['orders']);
            }

            return ['enquiry' => $enquiries->first(), 'enquiries' => $enquiries, 'orders' => $orders];
    }

    /**
     * @param  list<array<string, mixed>>  $pairs
     * @return array{enquiry: \App\Domains\Quotation\Models\PortalEnquiry, orders: \Illuminate\Support\Collection}
     */
    protected function createOrderOf(array $pairs, Branch $branch, ?\App\Domains\MasterData\Models\Company $company): array
    {
            return app(CreateAdminOrder::class)->execute([
                'customer_id' => $this->form['customer_id'],
                'order_date' => ($this->form['order_date'] ?? '') ?: null,
                // one billing address for the whole order (each record's customer_address)
                'customer_address' => trim((string) ($this->form['customer_address'] ?? '')) ?: null,
                // the customer's PICs joined, "A / B" (user, 10 Nov 2026)
                'customer_pic_name' => static::customerPics($this->form)['name'],
                'customer_pic_phone' => static::customerPics($this->form)['phone'],
                'received_through' => ($this->form['received_through'] ?? '') ?: null,
                'salesperson_id' => $this->form['salesperson_id'] ?: null,
                'sa_location_id' => $this->needsBranchChoice() ? (($this->form['sa_location_id'] ?? '') ?: null) : null,
                // each record has its own payment term; the order form keeps the first block's
                'order_type' => $pairs[0]['order_type'] ?? $this->form['order_type'],
                // pickup / store is per record; the order form keeps the first block's
                'service_type' => $pairs[0]['service_type'] ?? ServiceType::Pickup->value,
                // captured when the payment is recorded
                'payment_method' => null,
                // photos are kept per block (pairs.*.attachments); nothing for the whole order
                'attachments' => [],
                'pairs' => $pairs,
            ], auth()->user(), $branch, $company);
    }

    protected function formatAddress(CustomerAddress $address): string
    {
        return OrderFormOptions::formatAddress($address);
    }
}
