<?php

namespace App\Filament\Pages;

use App\Domains\Quotation\Actions\CreateOrderFromEnquiry;
use App\Domains\Quotation\Actions\UpdateOrderRecords;
use App\Domains\Quotation\Models\PortalEnquiry;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\DropOffType;
use App\Enums\OrderType;
use App\Enums\PortalEnquiryStatus;
use App\Enums\ServiceType;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\OrderFormOptions;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Throwable;

/**
 * Edit order: the "Create order for customer" layout in edit mode for an existing order
 * (route orders/{type}/{id}/edit, type = order | enquiry, like the order detail page).
 *
 * One block per consignor & consignee record of the order. Records in draft / negotiation can be
 * changed, removed (cancelled) or added to; confirmed records are shown read-only and change through
 * Revise on the order page. An enquiry that is not priced yet edits its submitted order form.
 */
class EditOrder extends CreateOrder
{
    /** Open to the roles ticked for "orders.create" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canAccess(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'orders/{type}/{id}/edit';

    #[Locked]
    public string $recordType = 'order';

    #[Locked]
    public int $recordId = 0;

    #[Locked]
    public ?int $enquiryId = null;

    /** Order record without an enquiry (edited alone). */
    #[Locked]
    public ?int $singleRecordId = null;

    #[Locked]
    public string $orderNumber = '';

    /** The enquiry has no order record yet: its submitted order form is edited. */
    #[Locked]
    public bool $enquiryOnly = false;

    /** Customer, billing address, received through and payment term are read-only (a record is no longer editable). */
    #[Locked]
    public bool $headerLocked = false;

    #[Locked]
    public bool $salespersonLocked = false;

    /** @var list<int> */
    #[Locked]
    public array $lockedRecordIds = [];

    /** @var list<int> */
    #[Locked]
    public array $removableRecordIds = [];

    /**
     * Records the page was opened with (none while the enquiry is not priced): a record created since then
     * makes the save stop instead of cancelling it as removed.
     *
     * @var list<int>
     */
    #[Locked]
    public array $knownRecordIds = [];

    /** A billed order whose total goes down (client, via user 14 Dec 2026): the ticks beside Save. */
    public bool $amendCreditNote = false;

    public bool $amendRefundNote = false;

    /**
     * An order whose Cash Bill is paid, edited by a user who cannot approve it (client, 15 Dec 2026): Save keeps the
     * edit as a request with its reason; the order changes when it is approved (OrderEditRequest).
     */
    #[Locked]
    public bool $forApproval = false;

    public string $editReason = '';

    /** The blocks and the total when the page opened: what the edit changes is worked out against them. */
    #[Locked]
    public array $originalPairs = [];

    #[Locked]
    public float $originalTotal = 0;

    /** Every request of such a page: its records are open to the editor (the approval decides). */
    public function hydrateForApproval(mixed $value): void
    {
        if ($value) {
            \App\Domains\Quotation\Models\OrderEditRequest::$drafting = true;
        }
    }

    /**
     * The order has a bill: locked = one is older than 3 days (a Credit Note can be asked for), paid = money was
     * received (a Refund Note can be asked for). Null = no bill, no ticks.
     *
     * @return array{locked: bool, paid: bool}|null
     */
    public function amendBillChoice(): ?array
    {
        $records = Quotation::query()->whereIn('id', array_filter(array_map('intval', $this->knownRecordIds)))->get();
        $bills = $records->flatMap(fn (Quotation $record) => \App\Support\BillWindow::billsOf($record));

        if ($bills->isEmpty()) {
            return null;
        }

        return [
            'locked' => $bills->contains(fn ($bill) => \App\Support\BillWindow::locked($bill)),
            'paid' => $records->contains(fn (Quotation $record) => (float) $record->payments()->where('status', '!=', 'cancelled')->sum('amount') > 0),
        ];
    }

    /** Header values when the page opened (read-only fields are restored from it). */
    #[Locked]
    public array $originalForm = [];

    /**
     * Payment terms each record of the order may have (Quotation::allowedOrderTypes, as the save enforces) when
     * the page opened: while the order keeps its customer, a new term must be allowed on every record.
     *
     * @var list<list<string>>
     */
    #[Locked]
    public array $recordOrderTypes = [];

    public static function getRelativeRouteName(): string
    {
        return 'orders.edit';
    }

    public static function urlFor(string $type, int $id): string
    {
        return static::getUrl(['type' => $type, 'id' => $id]);
    }

    public function mount(string $type = 'order', int $id = 0): void
    {
        abort_unless(in_array($type, ['order', 'enquiry'], true), 404);

        $this->recordType = $type;
        $this->recordId = $id;

        [$enquiry, $single] = $this->resolveTarget($type, $id);
        abort_unless($enquiry || $single, 404);

        $user = auth()->user();
        $detailUrl = OrderDetail::urlFor($type, $id);

        if ($enquiry && in_array($enquiry->status, [PortalEnquiryStatus::Rejected, PortalEnquiryStatus::Cancelled], true)) {
            Notification::make()->title('This order is '.strtolower((string) $enquiry->status->getLabel()).' and can no longer be edited')->warning()->send();
            $this->redirect($detailUrl, navigate: false);

            return;
        }

        if ($enquiry && $user && $enquiry->isLockedByOther($user)) {
            Notification::make()->title('Currently being attended')->body(($enquiry->locker?->name ?? 'Another user').' is attending this order. Try again when they finish.')->warning()->send();
            $this->redirect($detailUrl, navigate: false);

            return;
        }

        $records = $enquiry ? UpdateOrderRecords::recordsFor($enquiry) : collect([$single->loadMissing(['destinations', 'lines', 'customer'])]);

        // Settings > Period Lock (client's no. 26, 22 Dec 2026): an order of a closed month, or whose bill is of one
        if ($locked = $records->map(fn (Quotation $q) => \App\Support\PeriodLock::blockedForOrder($q))->filter()->first()) {
            Notification::make()->title('This order cannot be edited')->body($locked)->warning()->send();
            $this->redirect($detailUrl, navigate: false);

            return;
        }

        // an order whose Cash Bill is paid, and this user cannot approve its edit: the edit is made here and submitted
        $this->forApproval = $user !== null && $records->contains(fn (Quotation $q) => \App\Domains\Quotation\Models\OrderEditRequest::maySubmit($q, $user));
        \App\Domains\Quotation\Models\OrderEditRequest::$drafting = $this->forApproval;

        if ($records->isNotEmpty() && ! $records->contains(fn (Quotation $q) => UpdateOrderRecords::isEditable($q))) {
            Notification::make()->title('Nothing to edit')->body('Every record of this order is confirmed or locked. Change it with Revise (new version) on the order page.')->warning()->send();
            $this->redirect($detailUrl, navigate: false);

            return;
        }

        if ($enquiry && $user) {
            $enquiry->acquireLock($user);
        }

        $this->enquiryId = $enquiry?->id;
        $this->singleRecordId = $enquiry ? null : $single->id;
        $this->enquiryOnly = $enquiry !== null && $records->isEmpty();
        $this->orderNumber = $enquiry ? $enquiry->orderNumber() : $single->orderNumber();
        $this->headerLocked = ! $records->every(fn (Quotation $q) => UpdateOrderRecords::isEditable($q));
        $this->lockedRecordIds = $records->reject(fn (Quotation $q) => UpdateOrderRecords::isEditable($q))->map(fn (Quotation $q) => (int) $q->id)->values()->all();
        $this->removableRecordIds = $enquiry ? $records->filter(fn (Quotation $q) => UpdateOrderRecords::isRemovable($q))->map(fn (Quotation $q) => (int) $q->id)->values()->all() : [];
        $this->knownRecordIds = $records->map(fn (Quotation $q) => (int) $q->id)->values()->all();
        // record id → the payment terms that record may change to (each block has its own term)
        $this->recordOrderTypes = $records->mapWithKeys(fn (Quotation $q) => [(int) $q->id => array_map(fn (OrderType $type) => $type->value, $q->allowedOrderTypes())])->all();
        $this->salespersonLocked =$enquiry && $enquiry->salesperson_locked && $enquiry->salesperson_id && ! \App\Support\Permissions::allows('orders.reassign_salesperson', $user);

        // a saved "A / B" PIC into the first PIC and the extra rows (user, 10 Nov 2026)
        $this->form = $this->expandFormPics($this->formFrom($enquiry, $records));
        // the order's date, changeable to an earlier day until the order is completed (user, 19 Dec 2026)
        $this->form['order_date'] = (string) (($records->first()?->created_at ?? $enquiry?->created_at)?->toDateString() ?? '');
        $this->orderCompleted = static::isCompleted($records);
        $this->originalForm = $this->form;
        // switching the customer away and back brings the order's own billing address back
        $this->billingAddresses = filled($this->form['customer_id']) ? [$this->form['customer_id'] => $this->form['customer_address']] : [];
        $this->pairs = array_map(fn (array $pair) => $this->expandPairPics($pair), $this->enquiryOnly ? $this->pairsFromPayload($enquiry) : $this->pairsFromRecords($records, $enquiry));

        if ($this->pairs === []) {
            $this->pairs = [$this->pairTemplate()];
        }

        $this->refreshAllPrices();

        if ($this->forApproval) {
            $this->originalPairs = $this->pairs;
            $this->originalTotal = (float) ($this->orderSummary()['total'] ?? 0);
        }
    }

    public function getTitle(): string
    {
        return trim('Edit order '.$this->orderNumber);
    }

    /*
    |--------------------------------------------------------------------------
    | Loading
    |--------------------------------------------------------------------------
    */

    /**
     * The enquiry of the order (or, for an order record without one, that record), within the current company.
     *
     * @return array{0: ?PortalEnquiry, 1: ?Quotation}
     */
    protected function resolveTarget(string $type, int $id): array
    {
        $companyId = CurrentCompany::id();

        if ($type === 'order') {
            $order = Quotation::query()->with('portalEnquiry')->find($id);

            if (! $order || ($companyId && (int) $order->company_id !== (int) $companyId)) {
                return [null, null];
            }

            return $order->portalEnquiry ? [$order->portalEnquiry, null] : [null, $order];
        }

        $enquiry = PortalEnquiry::query()->find($id);

        if (! $enquiry || ($companyId && $enquiry->company_id && (int) $enquiry->company_id !== (int) $companyId)) {
            return [null, null];
        }

        return [$enquiry, null];
    }

    /**
     * @param  Collection<int, Quotation>  $records
     * @return array<string, string>
     */
    protected function formFrom(?PortalEnquiry $enquiry, Collection $records): array
    {
        $first = $records->first();

        // optional: an admin entry without a channel stays blank
        $receivedThrough = $enquiry?->received_through
            ?: ($enquiry?->payload['received_through'] ?? null)
            ?: match ($enquiry?->source) {
                PortalEnquiry::SOURCE_PORTAL => 'portal',
                PortalEnquiry::SOURCE_SALESPERSON_LINK => 'salesperson_link',
                PortalEnquiry::SOURCE_WALK_IN => 'walk_in',
                default => '',
            };

        // pickup / store is per block and the payment method is captured with the payment: neither is a header field
        return [
            'customer_id' => (string) ($enquiry?->customer_id ?? $first?->customer_id ?? ''),
            'customer_address' => UpdateOrderRecords::billingAddressFor($enquiry, $records),
            ...$this->customerPicFor($enquiry, $records),
            'received_through' => (string) $receivedThrough,
            'salesperson_id' => (string) ($enquiry?->salesperson_id ?? $first?->salesperson_id ?? ''),
            'order_type' => ($first?->orderType() ?? $enquiry?->order_type)?->value ?? OrderType::Cash->value,
        ];
    }

    /**
     * The customer's person in charge and contact number as the page shows them: the first record's (an order not
     * priced yet: the ones saved on its order form), else the customer's default.
     *
     * @param  Collection<int, Quotation>  $records
     * @return array{customer_pic_name: string, customer_pic_phone: string}
     */
    protected function customerPicFor(?PortalEnquiry $enquiry, Collection $records): array
    {
        $first = $records->first();
        $saved = $first
            ? ['attention' => $first->attention, 'customer_pic_phone' => $first->customer_pic_phone]
            : (collect($enquiry?->payload['destinations'] ?? [])->first(fn ($d) => is_array($d)) ?? []);
        $customerId = $enquiry?->customer_id ?? $first?->customer_id;
        $default = $customerId ? OrderFormOptions::consignorStateForCustomer((string) $customerId, withPickupPreset: false) : [];
        // saved on the record / order form (blank stays blank); an older order without them: the customer's default
        $value = fn (string $key) => (string) (array_key_exists($key, $saved) ? ($saved[$key] ?? '') : ($default[$key] ?? ''));

        return [
            'customer_pic_name' => trim($value('attention')),
            'customer_pic_phone' => trim($value('customer_pic_phone')),
        ];
    }

    /**
     * Pickup / store state of a block: a Store block shows its store and its pickup location, and keeps the
     * customer's default pickup address ready for a switch to Pickup (an older Store record chose a branch, not a
     * store: it keeps that branch until a store is picked); a Pickup block shows its pickup location (the saved
     * address it came from, else typed as a new address).
     *
     * @return array{service_type: string, store_id: string, legacy_store_branch_id: string, pickup_preset: string, pickup_location: string, pickup_restore?: array{preset: string, location: string}}
     */
    protected function consignorModeState(?string $customerId, ?string $serviceType, mixed $storeId, mixed $storeBranchId, ?string $pickupLocation): array
    {
        if ($serviceType === ServiceType::Store->value) {
            $default = $customerId ? OrderFormOptions::consignorStateForCustomer($customerId) : [];
            $storeId = filled($storeId) ? (string) $storeId : '';
            $pickup = trim((string) $pickupLocation);

            return [
                'service_type' => ServiceType::Store->value,
                'store_id' => $storeId,
                'legacy_store_branch_id' => $storeId === '' && filled($storeBranchId) ? (string) $storeBranchId : '',
                'pickup_preset' => $pickup !== '' ? OrderFormOptions::NEW_ADDRESS : '',
                'pickup_location' => $pickup,
                'pickup_restore' => ['preset' => (string) ($default['pickup_location_preset'] ?? ''), 'location' => (string) ($default['pickup_location'] ?? '')],
            ];
        }

        return [
            'service_type' => ServiceType::Pickup->value,
            'store_id' => '',
            'legacy_store_branch_id' => '',
            'pickup_preset' => OrderFormOptions::pickupPresetFor($customerId, $pickupLocation),
            'pickup_location' => trim((string) $pickupLocation),
        ];
    }

    /**
     * One block per order record (oldest first). Products come from the record's lines with the
     * price already entered; a record that was never priced shows the products the enquiry asked for.
     *
     * @param  Collection<int, Quotation>  $records
     * @return list<array<string, mixed>>
     */
    protected function pairsFromRecords(Collection $records, ?PortalEnquiry $enquiry): array
    {
        $service = app(UpdateOrderRecords::class);

        return $records->values()->map(function (Quotation $q) use ($records, $enquiry, $service): array {
            $lock = UpdateOrderRecords::lockInfo($q);
            $existing = UpdateOrderRecords::productLines($q)
                ->groupBy('item_name')
                ->map(fn (Collection $lines, $name) => ['name' => (string) $name, 'price' => $lines->first()->unit_price !== null ? (float) $lines->first()->unit_price : null])
                ->filter(fn (array $row) => $row['price'] !== null)
                ->values()
                ->all();
            $type = collect($q->destination_types ?? [])->first()['drop_off_type'] ?? $q->destinations->sortBy('sequence')->first()?->drop_off_type;
            $type = $type instanceof \BackedEnum ? $type->value : $type;
            $items = array_map(fn (array $item) => $this->formItem($item), $service->itemsForRecord($q, $enquiry, $records));
            $mode = $this->consignorModeState($q->customer_id ? (string) $q->customer_id : null, $q->service_type?->value, $q->store_id, $q->store_branch_id, $q->pickup_location);

            return [
                'record_id' => (int) $q->id,
                'record_number' => $q->number,
                // the record's own payment term (kept to restore it when the customer is switched back)
                'order_type' => $q->orderType()?->value ?? ($enquiry?->order_type?->value ?? OrderType::Cash->value),
                'original_order_type' => $q->orderType()?->value,
                'locked' => $lock !== null,
                'lock_label' => $lock['label'] ?? null,
                'lock_note' => $lock['note'] ?? null,
                'existing_prices' => $existing,
                'payload_index' => null,
                // blank on the record stays blank (no customer name filled in)
                'consignor_name' => (string) ($q->consignor_name ?? ''),
                'service_type' => $mode['service_type'],
                'store_id' => $mode['store_id'],
                'legacy_store_branch_id' => $mode['legacy_store_branch_id'],
                ...(isset($mode['pickup_restore']) ? ['pickup_restore' => $mode['pickup_restore']] : []),
                'from_location_id' => (string) ($q->from_location_id ?? ''),
                'consignor_pic_name' => (string) ($q->consignor_pic_name ?? ''),
                'consignor_pic_phone' => (string) ($q->consignor_pic_phone ?? ''),
                'pickup_preset' => $mode['pickup_preset'],
                'pickup_location' => $mode['pickup_location'],
                'consignee_name' => (string) ($q->consignee_name ?? ''),
                'to_location_id' => (string) ($q->to_location_id ?? ''),
                'consignee_pic_name' => (string) ($q->consignee_pic_name ?? ''),
                'consignee_pic_phone' => (string) ($q->consignee_pic_phone ?? ''),
                // the saved address it was taken from, else typed as a new address
                'drop_off_preset' => OrderFormOptions::pickupPresetFor($q->customer_id ? (string) $q->customer_id : null, $q->drop_off_location),
                'drop_off_location' => trim((string) ($q->drop_off_location ?? '')),
                'customer_do_number' => (string) ($q->customer_do_number ?? ''),
                'expected_delivery_date' => (string) ($q->expected_delivery_date ?? ''),
                'drop_off_type' => \App\Support\DropOffTypes::value((string) $type),
                'no_minimum' => ! empty(collect($q->destination_types ?? [])->first()['no_minimum'] ?? null),
                'no_minimum_saved' => ! empty(collect($q->destination_types ?? [])->first()['no_minimum'] ?? null),
                'extra_charges' => \App\Support\OrderMinimumCharge::cleanCharges(collect($q->destination_types ?? [])->first()['extra_charges'] ?? []),
                'existing_photos' => $this->recordPhotos($q, $enquiry),
                'instructions' => UpdateOrderRecords::instructionsFromNotes($q->notes),
                'admin_notes' => (string) ($q->admin_notes ?? ''),
                ...\App\Support\OrderStops::split($q->stops, ['name' => $q->consignee_name, 'location' => $q->drop_off_location]),
                'consignee_mode' => $q->consignee_store_id ? 'store' : 'deliver',
                'consignee_store_id' => (string) ($q->consignee_store_id ?? ''),
                'items' => $items !== [] ? $items : [$this->itemTemplate()],
            ];
        })->all();
    }

    /**
     * Photos saved with a record: its own files (the order's shared files are listed once, see
     * existingAttachments), named as uploaded where the order form knows the name.
     *
     * @return list<array{name: string, url: ?string, is_image: bool}>
     */
    protected function recordPhotos(Quotation $q, ?PortalEnquiry $enquiry): array
    {
        $shared = CreateOrderFromEnquiry::attachmentPaths($enquiry?->attachments ?? []);
        $known = collect($enquiry?->payload['destinations'] ?? [])
            ->filter(fn ($destination) => is_array($destination))
            ->flatMap(fn (array $destination) => array_values(array_filter($destination['attachments'] ?? [], 'is_array')))
            ->keyBy('path');

        return $this->photoList(collect(CreateOrderFromEnquiry::attachmentPaths($q->attachments ?? []))
            ->reject(fn (string $path) => in_array($path, $shared, true))
            ->map(fn (string $path) => $known->get($path, ['path' => $path]))
            ->values()
            ->all());
    }

    /**
     * Saved files as the page shows them (thumbnail for an image, file link otherwise).
     *
     * @param  list<array<string, mixed>|string>  $files  {path, name, mime, …} or bare paths
     * @return list<array{name: string, url: ?string, is_image: bool}>
     */
    protected function photoList(array $files): array
    {
        return collect($files)
            ->map(fn ($file) => is_array($file) ? $file : ['path' => $file])
            ->filter(fn (array $file) => is_string($file['path'] ?? null) && $file['path'] !== '')
            ->map(fn (array $file) => [
                'name' => (string) (($file['name'] ?? null) ?: basename($file['path'])),
                'url' => Storage::disk('public')->url($file['path']),
                'is_image' => str_starts_with((string) ($file['mime'] ?? ''), 'image/')
                    || in_array(strtolower(pathinfo($file['path'], PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif'], true),
            ])
            ->values()
            ->all();
    }

    /**
     * Enquiry not priced yet: one block per submitted destination.
     *
     * @return list<array<string, mixed>>
     */
    protected function pairsFromPayload(PortalEnquiry $enquiry): array
    {
        $payload = $enquiry->payload ?? [];
        $destinations = array_values(array_filter($payload['destinations'] ?? [], 'is_array'));
        $derived = app(CreateOrderFromEnquiry::class)->pairsFromPayload($enquiry);
        $service = app(UpdateOrderRecords::class);
        $consignor = $enquiry->customer_id ? OrderFormOptions::consignorStateForCustomer((string) $enquiry->customer_id, withPickupPreset: false) : [];
        $customerName = $enquiry->customer?->company_name ?? '';

        return collect($destinations)->map(function (array $d, int $i) use ($enquiry, $derived, $service, $consignor, $customerName): array {
            $p = $derived[$i] ?? [];
            $items = collect(UpdateOrderRecords::payloadItemsFor($enquiry, $i))
                ->map(fn (array $item) => $service->itemFromPayload($item))
                ->filter(fn (array $item) => $item['item_name'] !== '')
                ->map(fn (array $item) => $this->formItem($item))
                ->values()
                ->all();
            $mode = $this->consignorModeState(
                $enquiry->customer_id ? (string) $enquiry->customer_id : null,
                (string) (($d['service_type'] ?? null) ?: ($enquiry->service_type?->value ?? ServiceType::Pickup->value)),
                $d['store_id'] ?? null,
                $d['store_branch_id'] ?? null,
                (string) ($d['pickup_location'] ?? $enquiry->pickup_address ?? ''),
            );
            $dropOff = trim((string) ($d['drop_off_location'] ?? $p['drop_off_location'] ?? ''));

            return [
                'record_id' => null,
                'record_number' => null,
                'order_type' => $enquiry->order_type?->value ?? OrderType::Cash->value,
                'locked' => false,
                'lock_label' => null,
                'lock_note' => null,
                'existing_prices' => [],
                'payload_index' => $i,
                // saved on the order form (blank stays blank); a portal destination has none: starts as the customer
                'consignor_name' => (string) (array_key_exists('consignor_name', $d) ? ($d['consignor_name'] ?? '') : $customerName),
                'service_type' => $mode['service_type'],
                'store_id' => $mode['store_id'],
                'legacy_store_branch_id' => $mode['legacy_store_branch_id'],
                ...(isset($mode['pickup_restore']) ? ['pickup_restore' => $mode['pickup_restore']] : []),
                'from_location_id' => (string) ($d['from_location_id'] ?? $consignor['from_location_id'] ?? ''),
                'consignor_pic_name' => (string) ($d['consignor_pic_name'] ?? ''),
                'consignor_pic_phone' => (string) ($d['consignor_pic_phone'] ?? ''),
                'pickup_preset' => $mode['pickup_preset'],
                'pickup_location' => $mode['pickup_location'],
                'consignee_name' => (string) ($d['consignee_name'] ?? ''),
                'to_location_id' => (string) ($d['to_location_id'] ?? $p['to_location_id'] ?? ''),
                'consignee_pic_name' => (string) ($d['consignee_pic_name'] ?? ''),
                // a portal destination has the consignee's phone only (until an edit saves the contact number)
                'consignee_pic_phone' => (string) (array_key_exists('consignee_pic_phone', $d) ? ($d['consignee_pic_phone'] ?? '') : ($d['consignee_phone'] ?? '')),
                // the saved address it was taken from, else typed as a new address
                'drop_off_preset' => OrderFormOptions::pickupPresetFor($enquiry->customer_id ? (string) $enquiry->customer_id : null, $dropOff),
                'drop_off_location' => $dropOff,
                'customer_do_number' => (string) ($d['customer_do_number'] ?? $enquiry->customer_do_number ?? ''),
                'expected_delivery_date' => (string) (array_key_exists('expected_delivery_date', $d) ? ($d['expected_delivery_date'] ?? '') : ($enquiry->preferred_delivery_date?->format('d/m/Y') ?? '')),
                'drop_off_type' => \App\Support\DropOffTypes::value((string) ($d['drop_off_type'] ?? '')),
                'no_minimum' => ! empty($d['no_minimum']),
                'no_minimum_saved' => ! empty($d['no_minimum']),
                'extra_charges' => \App\Support\OrderMinimumCharge::cleanCharges($d['extra_charges'] ?? []),
                // photos saved for this block on the order form before photos were kept per product (shown read-only)
                'existing_photos' => $this->photoList(array_values(array_filter($d['attachments'] ?? [], 'is_array'))),
                'instructions' => (string) (array_key_exists('instructions', $d) ? ($d['instructions'] ?? '') : ($i === 0 ? ($enquiry->special_requirements ?? '') : '')),
                'items' => $items !== [] ? $items : [$this->itemTemplate()],
            ];
        })->values()->all();
    }

    /**
     * @param  array{line_type: string, catalog_key: ?string, item_name: string, uom: ?string, quantity: int, unit_price: ?float}  $item
     * @return array<string, mixed>
     */
    protected function formItem(array $item): array
    {
        $priced = $item['unit_price'] !== null;

        return [
            'line_type' => $item['line_type'] ?: 'uom',
            'catalog_key' => (string) ($item['catalog_key'] ?? ''),
            'item_name' => $item['item_name'],
            'uom' => (string) ($item['uom'] ?? ''),
            'quantity' => $item['quantity'],
            'unit_price' => $item['unit_price'],
            'tier' => $priced ? 'Current price · kept' : null,
            'source' => $priced ? 'existing' : null,
            'available' => null,
            'manual_price' => '', 'price_edited' => false,
            // the line total keyed in for this line, kept as keyed (client, 6 Dec 2026)
            'fixed_total' => is_numeric($item['fixed_total'] ?? null) ? number_format((float) $item['fixed_total'], 2, '.', '') : '',
            // photos of this product: saved ones shown, new ones picked on the page
            'photos' => [],
            'existing_photos' => $this->photoList(array_values(array_filter($item['attachments'] ?? [], fn ($file) => is_array($file) || is_string($file)))),
        ];
    }

    /** @return array<string, mixed> */
    protected function pairTemplate(): array
    {
        return parent::pairTemplate() + [
            'record_id' => null,
            'record_number' => null,
            'locked' => false,
            'lock_label' => null,
            'lock_note' => null,
            'existing_prices' => [],
            'payload_index' => null,
            'existing_photos' => [],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Page mode
    |--------------------------------------------------------------------------
    */

    public function isEditing(): bool
    {
        return true;
    }

    public function pageCopy(): array
    {
        $detailUrl = $this->recordId ? OrderDetail::urlFor($this->recordType, $this->recordId) : Orders::getUrl();
        $count = count($this->pairs);

        return [
            'back_url' => $detailUrl,
            'back_label' => '← Back to order',
            'crumb' => 'Orders / Edit order',
            'title' => 'Edit order',
            'sub' => collect([
                'Order '.$this->orderNumber,
                $this->customerName(),
                $this->enquiryOnly ? 'not priced yet' : $count.' '.Str::plural('record', $count),
            ])->filter()->implode(' · '),
            'cancel_url' => $detailUrl,
            'submit' => $this->forApproval ? 'Submit for approval' : 'Save changes',
        ];
    }

    public function headerEditable(): bool
    {
        return ! $this->headerLocked;
    }

    public function salespersonEditable(): bool
    {
        return ! $this->salespersonLocked;
    }

    /** A salesperson cannot be taken off an order once assigned. */
    public function allowNoSalesperson(): bool
    {
        return blank($this->originalForm['salesperson_id'] ?? null);
    }

    public function showReceivedThrough(): bool
    {
        return $this->enquiryId !== null;
    }

    /**
     * "— Not specified —" only where a save can clear it: a portal / salesperson-link origin shown on the page
     * is not a channel and is never cleared (UpdateOrderRecords::updateEnquiryHeader leaves it alone).
     */
    public function receivedThroughClearable(): bool
    {
        $original = (string) ($this->originalForm['received_through'] ?? '');

        return $original === '' || array_key_exists($original, parent::receivedThroughOptions());
    }

    /** New consignor & consignee blocks need an order number (enquiry) to be created under. */
    public function canAddPair(): bool
    {
        return $this->enquiryId !== null;
    }

    public function canRemovePair(int $index): bool
    {
        if (count($this->pairs) <= 1 || ! isset($this->pairs[$index])) {
            return false;
        }

        $recordId = (int) ($this->pairs[$index]['record_id'] ?? 0);

        return $recordId === 0 || in_array($recordId, $this->removableRecordIds, true);
    }

    public function isPairLocked(int $index): bool
    {
        $recordId = (int) ($this->pairs[$index]['record_id'] ?? 0);

        return $recordId !== 0 && in_array($recordId, $this->lockedRecordIds, true);
    }

    public function needsHeartbeat(): bool
    {
        return $this->enquiryId !== null;
    }

    /** Keeps the enquiry held while it is being edited (the order page shows it as being attended). */
    #[Renderless]
    public function heartbeat(): void
    {
        $user = auth()->user();

        if ($this->enquiryId && $user) {
            PortalEnquiry::query()->find($this->enquiryId)?->heartbeat($user);
        }
    }

    /**
     * Files saved for the whole order (the customer's portal upload, or the order-level upload used before
     * photos were kept per block): every record of the order shows them. A record without an order number
     * has its files on its own block instead.
     *
     * @return list<array{name: string, url: ?string, is_image: bool}>
     */
    public function existingAttachments(): array
    {
        if (! $this->enquiryId) {
            return [];
        }

        return $this->photoList(array_values(array_filter(PortalEnquiry::query()->find($this->enquiryId)?->attachments ?? [], 'is_array')));
    }

    /**
     * Every version of this order's records (cancelled ones too): a product's previous records are other orders.
     *
     * @return list<int>
     */
    public function historyExcludedQuotationIds(): array
    {
        $roots = $this->enquiryId
            ? Quotation::query()->where('portal_enquiry_id', $this->enquiryId)->pluck('id')->all()
            : ($this->singleRecordId ? [(int) (Quotation::query()->whereKey($this->singleRecordId)->value('root_quotation_id') ?? $this->singleRecordId)] : []);

        if ($roots === []) {
            return [];
        }

        return Quotation::query()
            ->whereIn('id', $roots)
            ->orWhereIn('root_quotation_id', $roots)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Options (keep the current values selectable)
    |--------------------------------------------------------------------------
    */

    public function salespersonOptions(): array
    {
        $options = parent::salespersonOptions();
        $current = $this->originalForm['salesperson_id'] ?? null;

        if (filled($current) && ! array_key_exists((int) $current, $options) && ($user = User::query()->find($current))) {
            $options[$user->id] = $user->name;
        }

        return $options;
    }

    public function receivedThroughOptions(): array
    {
        $options = parent::receivedThroughOptions();
        $current = (string) ($this->originalForm['received_through'] ?? '');

        if ($current !== '' && ! array_key_exists($current, $options)) {
            $options = [$current => match ($current) {
                'portal' => 'Customer portal',
                'salesperson_link' => 'Salesperson link',
                default => ucfirst(str_replace('_', ' ', $current)),
            }] + $options;
        }

        return $options;
    }

    /**
     * The payment terms of the customer's type. While the order keeps its customer they are limited to the
     * terms every record may change to (Cash stays Cash, COD only to Cash: UpdateOrderRecords enforces the
     * same), and the order's own term is always listed (read-only when the header is locked), so an order
     * whose term the customer type would not offer now can keep it. An order moved to another customer
     * takes one of that customer's terms.
     */
    /**
     * A block's payment terms: a record of the same customer the terms it may change to (and its own); a new
     * block, or a record moved to another customer, the customer type's terms.
     */
    public function pairOrderTypeOptions(int $index): array
    {
        $pair = $this->pairs[$index] ?? [];
        $options = parent::orderTypeOptions();
        $recordId = (int) ($pair['record_id'] ?? 0);
        $sameCustomer = (string) ($this->form['customer_id'] ?? '') === (string) ($this->originalForm['customer_id'] ?? '');

        if ($recordId && $sameCustomer && isset($this->recordOrderTypes[$recordId])) {
            $options = array_intersect_key(OrderType::options(), array_flip((array) $this->recordOrderTypes[$recordId]));
        }

        $current = (string) ($pair['original_order_type'] ?? '');

        if ($recordId && ($this->isPairLocked($index) || $sameCustomer) && $current !== '' && ! array_key_exists($current, $options) && ($type = OrderType::tryFrom($current))) {
            $options[$type->value] = $type->getLabel().' (current)';
        }

        return $options;
    }

    public function orderTypeOptions(): array
    {
        $options = parent::orderTypeOptions();
        $current = (string) ($this->originalForm['order_type'] ?? ($this->form['order_type'] ?? ''));
        $sameCustomer = (string) ($this->form['customer_id'] ?? '') === (string) ($this->originalForm['customer_id'] ?? '');

        if ($sameCustomer && ! $this->headerLocked && $this->recordOrderTypes !== []) {
            $allowed = null;

            foreach ($this->recordOrderTypes as $values) {
                $values = array_values((array) $values);
                $allowed = $allowed === null ? $values : array_values(array_intersect($allowed, $values));
            }

            $options = array_intersect_key($options, array_flip($allowed ?? []));
        }

        if (($this->headerLocked || $sameCustomer) && $current !== '' && ! array_key_exists($current, $options) && ($type = OrderType::tryFrom($current))) {
            $options[$type->value] = $type->getLabel().' (current)';
        }

        return $options;
    }

    /*
    |--------------------------------------------------------------------------
    | Form behaviour (locked parts stay as they are)
    |--------------------------------------------------------------------------
    */

    public function updatedForm($value, string $key): void
    {
        $readOnly = ($this->headerLocked && in_array($key, ['customer_id', 'customer_address', 'customer_pic_name', 'customer_pic_phone', 'received_through', 'order_type'], true))
            || ($key === 'salesperson_id' && ($this->salespersonLocked || (blank($value) && ! $this->allowNoSalesperson())));

        if ($readOnly) {
            $this->form[$key] = $this->originalForm[$key] ?? '';

            return;
        }

        parent::updatedForm($value, $key);

        // back on the order's own customer: its own payment terms again (not the customer type's default)
        if ($key === 'customer_id' && (string) $value === (string) ($this->originalForm['customer_id'] ?? '') && filled($this->originalForm['order_type'] ?? null)) {
            $this->form['order_type'] = $this->originalForm['order_type'];

            foreach ($this->pairs as $index => $pair) {
                if (filled($pair['original_order_type'] ?? null)) {
                    $this->pairs[$index]['order_type'] = $pair['original_order_type'];
                }
            }
        }
    }

    public function updatedPairs($value, string $key): void
    {
        if (preg_match('/^(\d+)\./', $key, $m) && $this->isPairLocked((int) $m[1])) {
            return;
        }

        parent::updatedPairs($value, $key);
    }

    public function clearConsignor(int $index): void
    {
        if (! $this->isPairLocked($index)) {
            parent::clearConsignor($index);
        }
    }

    public function useCustomerAsConsignor(int $index): void
    {
        if (! $this->isPairLocked($index)) {
            parent::useCustomerAsConsignor($index);
        }
    }

    /** Products already on the record keep their price; others take the price-list rate (shown once a salesperson owns the order). */
    protected function refreshItemPrice(int $index, int $itemIndex): void
    {
        if ($this->isPairLocked($index) || ! isset($this->pairs[$index]['items'][$itemIndex])) {
            return;
        }

        $name = (string) ($this->pairs[$index]['items'][$itemIndex]['item_name'] ?? '');
        $existing = $name !== '' ? collect($this->pairs[$index]['existing_prices'] ?? [])->firstWhere('name', $name) : null;

        if ($existing && $existing['price'] !== null) {
            $this->pairs[$index]['items'][$itemIndex]['unit_price'] = (float) $existing['price'];
            $this->pairs[$index]['items'][$itemIndex]['tier'] = 'Current price · kept';
            $this->pairs[$index]['items'][$itemIndex]['source'] = 'existing';
            $this->pairs[$index]['items'][$itemIndex]['available'] = null;
            $this->fillPriceBox($this->pairs[$index]['items'][$itemIndex]);

            return;
        }

        parent::refreshItemPrice($index, $itemIndex);
    }

    public function addPair(): void
    {
        if ($this->canAddPair()) {
            parent::addPair();
        }
    }

    public function removePair(int $index): void
    {
        if ($this->canRemovePair($index)) {
            parent::removePair($index);
        }
    }

    public function addItem(int $index): void
    {
        if (! $this->isPairLocked($index) && isset($this->pairs[$index])) {
            parent::addItem($index);
        }
    }

    public function removeItem(int $index, int $itemIndex): void
    {
        if (! $this->isPairLocked($index) && isset($this->pairs[$index])) {
            parent::removeItem($index, $itemIndex);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Save
    |--------------------------------------------------------------------------
    */

    /** Same rules as Create order; read-only (locked) blocks are not validated. */
    protected function orderValidationRules(): array
    {
        $rules = [];

        foreach (parent::orderValidationRules() as $key => $rule) {
            if (! str_starts_with($key, 'pairs.*.')) {
                $rules[$key] = $rule;

                continue;
            }

            foreach (array_keys($this->pairs) as $index) {
                if (! $this->isPairLocked($index)) {
                    // a rule naming another field of the block (required_if:pairs.*.service_type,…) names this block's
                    $rules['pairs.'.$index.substr($key, strlen('pairs.*'))] = is_string($rule) ? str_replace('pairs.*.', 'pairs.'.$index.'.', $rule) : $rule;
                }
            }
        }

        // an older Store record chose a branch, not a store: it can be saved as it is until a store is picked
        foreach ($this->pairs as $index => $pair) {
            if (isset($rules['pairs.'.$index.'.store_id']) && filled($pair['legacy_store_branch_id'] ?? null)) {
                $rules['pairs.'.$index.'.store_id'] = 'nullable|exists:stores,id';
            }
        }

        $rules['pairs.*.record_id'] = 'nullable|integer';

        return $rules;
    }

    /** The order is completed: its date can no longer be changed. */
    public bool $orderCompleted = false;

    /**
     * Completed (user, 19 Dec 2026: such an order's date cannot be changed): voided, cancelled or closed, or every
     * CSN of it that is not cancelled is delivered.
     *
     * @param  Collection<int, Quotation>  $records
     */
    public static function isCompleted(Collection $records): bool
    {
        if ($records->isEmpty()) {
            return false;
        }

        return $records->every(function (Quotation $q): bool {
            if ($q->voided_at !== null || in_array($q->status, [\App\Enums\QuotationStatus::Cancelled, \App\Enums\QuotationStatus::Closed, \App\Enums\QuotationStatus::Superseded], true)) {
                return true;
            }

            $csns = $q->consignmentNotes()->where('status', '!=', \App\Enums\CsnStatus::Cancelled->value)->pluck('status');

            return $csns->isNotEmpty() && $csns->every(fn ($status) => ($status instanceof \App\Enums\CsnStatus ? $status->value : (string) $status) === \App\Enums\CsnStatus::Delivered->value);
        });
    }

    /** Order date on Edit order: who holds "orders.backdate", on an order that is not completed, not on a request for approval. */
    public function canSetOrderDate(): bool
    {
        return parent::canSetOrderDate() && ! $this->orderCompleted && ! $this->forApproval;
    }

    /**
     * The changed Order date is kept: each record of the order and its order form carry that day as the day they
     * were created (the time of day stays), as on Create order.
     */
    protected function saveOrderDate(?PortalEnquiry $enquiry, ?Quotation $single): void
    {
        $date = trim((string) ($this->form['order_date'] ?? ''));

        if ($date === '' || $date === (string) ($this->originalForm['order_date'] ?? '') || ! $this->canSetOrderDate()) {
            return;
        }

        $day = \Illuminate\Support\Carbon::parse($date)->startOfDay();
        $records = $enquiry ? UpdateOrderRecords::recordsFor($enquiry) : collect([$single]);

        foreach ([...$records->filter()->all(), $enquiry] as $model) {
            if (! $model) {
                continue;
            }

            $at = $day->copy()->setTimeFrom($model->created_at ?? now());
            $model->timestamps = false;
            $model->forceFill(['created_at' => $at] + ($model instanceof Quotation ? ['quoted_at' => $at->toDateString()] : []))->saveQuietly();
            $model->timestamps = true;
        }

        activity()->performedOn($enquiry ?? $single)->causedBy(auth()->user())
            ->withProperties(['from' => $this->originalForm['order_date'] ?? null, 'to' => $day->toDateString()])
            ->log('Order date changed to '.$day->format('d/m/Y'));
        $this->originalForm['order_date'] = $day->toDateString();
    }

    public function save(): void
    {
        $this->mergePostcodeState();

        // the order date cannot be after today
        if ($this->canSetOrderDate() && filled($this->form['order_date'] ?? null)
            && \Illuminate\Support\Carbon::parse((string) $this->form['order_date'])->startOfDay()->isAfter(now()->startOfDay())) {
            Notification::make()->title('The order date cannot be after today.')->danger()->send();

            return;
        }

        // the new order date cannot be in a closed month (Settings > Period Lock)
        if ($this->canSetOrderDate() && filled($this->form['order_date'] ?? null)
            && ($locked = \App\Support\PeriodLock::blocked('order', (string) $this->form['order_date'], \App\Support\CurrentCompany::id()))) {
            Notification::make()->title($locked)->danger()->send();

            return;
        }

        // read-only header fields always keep their original value
        if ($this->headerLocked) {
            foreach (['customer_id', 'customer_address', 'customer_pic_name', 'customer_pic_phone', 'received_through', 'order_type'] as $key) {
                $this->form[$key] = $this->originalForm[$key] ?? '';
            }
        }

        if ($this->salespersonLocked || (blank($this->form['salesperson_id'] ?? null) && ! $this->allowNoSalesperson())) {
            $this->form['salesperson_id'] = $this->originalForm['salesperson_id'] ?? '';
        }

        // the order's fields are working copies of $orders[0] (not public properties): checked directly
        $this->errorOrder = null;
        $this->validateWorkingOrder();

        [$enquiry, $single] = $this->resolveTarget($this->recordType, $this->recordId);

        if (! $enquiry && ! $single) {
            Notification::make()->title('This order no longer exists')->danger()->send();

            return;
        }

        $user = auth()->user();

        try {
            // same block data as Create order (pickup / store, drop-off), plus the record / order-form position and
            // the photos picked for each product (stored now, added to its record / order-form destination); a
            // locked block cannot take photos
            $blocks = array_values($this->pairs);
            $pairs = array_map(fn (array $pair, int $index) => [
                'record_id' => filled($pair['record_id'] ?? null) ? (int) $pair['record_id'] : null,
                'payload_index' => $pair['payload_index'] ?? null,
            ] + $this->pairDataWithPhotos($pair, $index), $blocks, array_keys($blocks));

            $payload = [
                'customer_id' => $this->form['customer_id'],
                // the order's billing address (every record's customer_address)
                'customer_address' => trim((string) ($this->form['customer_address'] ?? '')),
                // the customer's PICs joined, "A / B" (user, 10 Nov 2026)
                'customer_pic_name' => static::customerPics($this->form)['name'],
                'customer_pic_phone' => static::customerPics($this->form)['phone'],
                'received_through' => (string) ($this->form['received_through'] ?? ''),
                'salesperson_id' => $this->form['salesperson_id'] ?: null,
                // each record has its own payment term (its block's); the order form keeps the first block's
                'order_type' => $pairs[0]['order_type'] ?? $this->form['order_type'],
                // the order form's pickup / store (the first block's); each record takes its own block's
                'service_type' => $pairs[0]['service_type'] ?? null,
                // only a header value the user changed is applied to every record (one set per record is kept)
                'header_changed' => [
                    'customer_address' => trim((string) ($this->form['customer_address'] ?? '')) !== trim((string) ($this->originalForm['customer_address'] ?? '')),
                    // the joined PICs, so an added / removed extra PIC counts as a change
                    'customer_pic_name' => static::customerPics($this->form)['name'] !== static::customerPics($this->originalForm)['name'],
                    'customer_pic_phone' => static::customerPics($this->form)['phone'] !== static::customerPics($this->originalForm)['phone'],
                ],
                'known_record_ids' => $this->knownRecordIds,
                'amend' => ['credit_note' => $this->amendCreditNote, 'refund_note' => $this->amendRefundNote],
                // photos are kept per block (pairs.*.attachments); nothing new for the whole order
                'attachments' => [],
                'pairs' => $pairs,
            ];

            // submitted for approval: nothing is saved to the order now
            if ($this->forApproval) {
                $this->submitForApproval($enquiry, $single, $payload, $user);

                return;
            }

            $result = app(UpdateOrderRecords::class)->execute($enquiry, $single, $payload, $user);
            $this->saveOrderDate($result['enquiry'] ?? $enquiry, $single);

            $result['enquiry']?->releaseLock($user);

            $body = collect([
                $result['updated'] !== [] ? 'Updated '.collect($result['updated'])->pluck('number')->implode(', ') : null,
                $result['created'] !== [] ? 'Added '.collect($result['created'])->pluck('number')->implode(', ') : null,
                $result['cancelled'] !== [] ? 'Removed '.collect($result['cancelled'])->pluck('number')->implode(', ') : null,
            ])->filter()->implode(' · ');

            Notification::make()
                ->title('Order '.$this->orderNumber.' updated')
                ->body($body !== '' ? $body : null)
                ->success()
                ->send();

            if (($result['unpriced'] ?? []) !== []) {
                Notification::make()
                    ->title('Some products have no price yet')
                    ->body(collect($result['unpriced'])->map(fn (array $names, $number) => $number.': '.implode(', ', $names))->implode(' · ').' · no price-list rate for the area. They are kept on the order: enter their price under Items & pricing on the order page.')
                    ->warning()
                    ->persistent()
                    ->send();
            }

            $this->redirect($this->returnUrl($result), navigate: false);
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /** The edit of an order whose Cash Bill is paid, kept with its reason until it is approved (client, 15 Dec 2026). */
    private function submitForApproval(?PortalEnquiry $enquiry, ?Quotation $single, array $payload, \App\Models\User $user): void
    {
        if (trim($this->editReason) === '') {
            Notification::make()->title('Enter the reason for the edit')->danger()->send();

            return;
        }

        $header = fn (array $form) => ['customer_pic_name' => static::customerPics($form)['name'], 'customer_pic_phone' => static::customerPics($form)['phone']] + $form;
        $changes = \App\Support\OrderEditDiff::between($header($this->originalForm), $header($this->form), $this->originalPairs, array_values($this->pairs), $this->originalTotal, (float) ($this->orderSummary()['total'] ?? 0));

        if ($changes === []) {
            Notification::make()->title('Nothing was changed')->warning()->send();

            return;
        }

        if ($this->amendCreditNote) {
            $changes[] = ['label' => 'Create credit note', 'from' => '—', 'to' => 'Yes'];
        }
        if ($this->amendRefundNote) {
            $changes[] = ['label' => 'Create refund note', 'from' => '—', 'to' => 'Yes'];
        }

        // the request is the order's: the paid record of the order (the first that needs the approval)
        $records = $enquiry ? UpdateOrderRecords::recordsFor($enquiry) : collect([$single]);
        $order = $records->first(fn (Quotation $q) => \App\Domains\Quotation\Models\OrderEditRequest::needsApproval($q)) ?? $records->first();

        \App\Domains\Quotation\Models\OrderEditRequest::submit($order, $user, $this->editReason, ['type' => $this->recordType, 'id' => $this->recordId, 'data' => $payload], $changes);
        $enquiry?->releaseLock($user);

        Notification::make()->title('Edit of '.$this->orderNumber.' sent for approval')->body('The order changes when the edit is approved.')->success()->send();
        $this->redirect(OrderDetail::urlFor('order', (int) $order->id), navigate: false);
    }

    /**
     * Back to the page the editor was opened from; the first remaining record when that one was removed,
     * or when it was opened from the enquiry of an order that has records (that page would offer pricing again).
     */
    protected function returnUrl(array $result): string
    {
        $openedRecordRemoved = $this->recordType === 'order'
            && collect($result['cancelled'] ?? [])->contains(fn (Quotation $q) => (int) $q->id === $this->recordId);

        if (($openedRecordRemoved || $this->recordType === 'enquiry') && ($first = collect($result['records'] ?? [])->first())) {
            return OrderDetail::urlFor('order', (int) $first->id);
        }

        // an amended Cash order now costs more: the order page asks for the payment of the difference (client, 17 Dec 2026)
        $due = collect($result['updated'] ?? [])->contains(fn (Quotation $q) => \App\Domains\Quotation\Actions\AmendOrder::balanceToCollect($q->fresh()) !== null);

        return OrderDetail::urlFor($this->recordType, $this->recordId).($due ? '?balance=1' : '');
    }
}
