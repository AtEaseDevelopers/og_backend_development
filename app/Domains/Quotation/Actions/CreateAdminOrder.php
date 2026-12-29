<?php

namespace App\Domains\Quotation\Actions;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Models\PortalEnquiry;
use App\Enums\DocumentType;
use App\Enums\OrderType;
use App\Enums\PortalEnquiryStatus;
use App\Models\User;
use App\Services\DocumentNumberingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Admin-assisted order entry ("Create order for customer"): records the customer's instructions
 * as an enquiry (one order number) and immediately creates one order record per
 * consignor–consignee pair, ready for pricing.
 */
class CreateAdminOrder
{
    public const RECEIVED_THROUGH = [
        'phone_call' => 'Phone call',
        'whatsapp' => 'WhatsApp',
        'email' => 'Email',
        'walk_in' => 'Walk-in / counter',
        'salesperson' => 'Salesperson',
    ];

    public function __construct(
        private DocumentNumberingService $numbering,
        private CreateOrderFromEnquiry $createOrders,
        private AssignEnquirySalesperson $assign,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated form data (see CreateOrder page)
     * @return array{enquiry: PortalEnquiry, orders: Collection<int, \App\Domains\Quotation\Models\Quotation>}
     */
    public function execute(array $data, User $actor, Branch $branch, ?Company $company): array
    {
        $customer = Customer::query()->findOrFail($data['customer_id']);
        $pairs = collect($data['pairs'] ?? [])->values();

        if ($pairs->isEmpty()) {
            throw new InvalidArgumentException('Add at least one consignor & consignee.');
        }

        // each block's payment term: Credit / Term only for a credit customer
        foreach ($pairs as $index => $pair) {
            if (($pair['order_type'] ?? null) === OrderType::Term->value && ! $customer->is_credit) {
                throw new InvalidArgumentException('Consignor & consignee '.($index + 1).': Credit / Term needs a credit customer. Choose Cash or COD.');
            }
        }

        $salesperson = filled($data['salesperson_id'] ?? null) ? User::query()->find($data['salesperson_id']) : null;

        // optional: blank (or unknown) is stored as null and the order shows as a plain admin entry
        $receivedThrough = filled($data['received_through'] ?? null) && array_key_exists((string) $data['received_through'], self::RECEIVED_THROUGH)
            ? (string) $data['received_through']
            : null;
        // one billing address for the whole order (every record's customer_address); blank = the customer's saved address
        $billingAddress = filled($data['customer_address'] ?? null) ? trim((string) $data['customer_address']) : null;
        // the customer's person in charge and contact number (blank stays blank); older callers: the customer's default
        $customerPic = array_key_exists('customer_pic_name', $data) || array_key_exists('customer_pic_phone', $data)
            ? [
                'attention' => filled($data['customer_pic_name'] ?? null) ? trim((string) $data['customer_pic_name']) : null,
                'customer_pic_phone' => filled($data['customer_pic_phone'] ?? null) ? trim((string) $data['customer_pic_phone']) : null,
            ]
            : [];

        // the order's branch = its prefix (client, 17 Nov 2026): the staff who keys it in (their own branch, the one an
        // HQ user chose, else the company's), not the salesperson's; a Customer Drop Off record takes its store's
        $saLocationId = ($data['sa_location_id'] ?? null) ?: $actor->sa_location_id
            ?: SaLocation::query()->where('branch_id', $branch->id)->where('is_active', true)->orderBy('id')->value('id');

        return DB::transaction(function () use ($data, $actor, $branch, $company, $customer, $pairs, $salesperson, $receivedThrough, $billingAddress, $customerPic, $saLocationId): array {
            $first = $pairs->first();
            $firstStore = ($first['service_type'] ?? null) === \App\Enums\ServiceType::Store->value && filled($first['store_id'] ?? null)
                ? \App\Domains\MasterData\Models\Store::query()->whereKey($first['store_id'])->value('sa_location_id')
                : null;

            $enquiry = PortalEnquiry::query()->create([
                'company_id' => $company?->id ?? $customer->company_id,
                'customer_id' => $customer->id,
                'branch_id' => $branch->id,
                'sa_location_id' => $saLocationId,
                'user_id' => null,
                'reference_no' => 'ENQ-'.Str::upper(Str::random(8)),
                'order_number' => $this->numbering->nextAt(SaLocation::query()->find($firstStore ?? $saLocationId), $branch, DocumentType::Order),
                'source' => $receivedThrough === 'walk_in' ? PortalEnquiry::SOURCE_WALK_IN : PortalEnquiry::SOURCE_ADMIN,
                'received_through' => $receivedThrough,
                'order_type' => $data['order_type'] ?? $customer->default_order_type,
                // pickup / store is chosen per consignor block; the order form keeps the first block's
                'service_type' => $data['service_type'] ?? ($first['service_type'] ?? null),
                // the admin page no longer asks: the method is captured when the payment is recorded
                'payment_method' => $data['payment_method'] ?? null,
                'customer_do_number' => $first['customer_do_number'] ?? null,
                'pickup_address' => $first['pickup_location'] ?? null,
                // the expected delivery date is a free-text remark: only a real date fills the enquiry's date
                'preferred_delivery_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($first['expected_delivery_date'] ?? '')) ? $first['expected_delivery_date'] : null,
                'special_requirements' => $pairs->pluck('instructions')->filter()->implode("\n") ?: null,
                'status' => PortalEnquiryStatus::InReview->value,
                'attended_by' => $actor->id,
                'attended_at' => now(),
                // files for the whole order (older callers); photos uploaded per consignor & consignee block stay
                // with that block (payload destination) and its record
                'attachments' => $data['attachments'] ?? [],
                'payload' => [
                    'received_through' => $receivedThrough,
                    'entered_by' => $actor->name,
                    'destinations' => $pairs->map(fn (array $pair) => [
                        'consignee_name' => $pair['consignee_name'] ?? null,
                        'address' => $pair['consignee_address'] ?? $pair['drop_off_location'] ?? null,
                        'city' => filled($pair['to_location_id'] ?? null) ? Location::query()->whereKey($pair['to_location_id'])->value('name') : null,
                        'drop_off_type' => $pair['drop_off_type'] ?? null,
                        'no_minimum' => ! empty($pair['no_minimum']),
                    'extra_charges' => \App\Support\OrderMinimumCharge::cleanCharges($pair['extra_charges'] ?? []),
                        'service_type' => $pair['service_type'] ?? ($data['service_type'] ?? null),
                        'customer_do_number' => $pair['customer_do_number'] ?? null,
                        'expected_delivery_date' => $pair['expected_delivery_date'] ?? null,
                        // consignor (pickup or store) and the person in charge on each side
                        'consignor_name' => $pair['consignor_name'] ?? null,
                        'store_branch_id' => $pair['store_branch_id'] ?? null,
                        'store_id' => $pair['store_id'] ?? null,
                        'consignee_mode' => $pair['consignee_mode'] ?? null,
                        'consignee_store_id' => $pair['consignee_store_id'] ?? null,
                        'consignor_pic_name' => $pair['consignor_pic_name'] ?? null,
                        'consignor_pic_phone' => $pair['consignor_pic_phone'] ?? null,
                        'consignee_pic_name' => $pair['consignee_pic_name'] ?? null,
                        'consignee_pic_phone' => $pair['consignee_pic_phone'] ?? null,
                        'customer_address' => $billingAddress,
                        // photos / DO attachments uploaded for this block ({path, name, mime, size, …})
                        'attachments' => array_values(array_filter($pair['attachments'] ?? [], 'is_array')),
                    ] + $customerPic)->values()->all(),
                    'items' => $pairs->flatMap(fn (array $pair, int $index) => collect($pair['items'] ?? [])->map(fn (array $item) => [
                        'item_name' => $item['item_name'] ?? null,
                        'uom' => $item['uom'] ?? null,
                        'quantity' => $item['quantity'] ?? 1,
                        'weight' => $item['weight'] ?? null,
                        'dimensions' => $item['dimensions'] ?? null,
                        'catalog_key' => $item['catalog_key'] ?? null,
                        'line_type' => $item['line_type'] ?? null,
                        // photos uploaded for this product ({path, name, mime, …})
                        'attachments' => array_values(array_filter($item['attachments'] ?? [], 'is_array')),
                        'destination_index' => $index,
                    ]))->values()->all(),
                ],
            ]);

            if ($salesperson) {
                $this->assign->execute($enquiry, $salesperson, $actor, lock: false, source: $enquiry->source);
                $enquiry->refresh();
            }

            $orders = $this->createOrders->execute($enquiry, $actor, $pairs->map(function (array $pair) use ($data, $billingAddress, $customerPic): array {
                return $customerPic + [
                    // each block's own DO number / instructions (blank stays blank, not block 1's)
                    'explicit' => true,
                    'consignor_name' => $pair['consignor_name'] ?? null,
                    'consignee_name' => $pair['consignee_name'] ?? null,
                    'consignee_address' => $pair['consignee_address'] ?? null,
                    'drop_off_location' => $pair['drop_off_location'] ?? null,
                    'to_location_id' => $pair['to_location_id'] ?? null,
                    'from_location_id' => $pair['from_location_id'] ?? null,
                    'customer_address' => $billingAddress ?? ($pair['customer_address'] ?? null),
                    'pickup_location' => $pair['pickup_location'] ?? null,
                    'drop_off_type' => $pair['drop_off_type'] ?? null,
                    'no_minimum' => ! empty($pair['no_minimum']),
                    'extra_charges' => \App\Support\OrderMinimumCharge::cleanCharges($pair['extra_charges'] ?? []),
                    // the block's own payment term
                    'order_type' => $pair['order_type'] ?? ($data['order_type'] ?? null),
                    // Pickup or Store (with the branch) per block
                    'service_type' => $pair['service_type'] ?? ($data['service_type'] ?? null),
                    'store_branch_id' => $pair['store_branch_id'] ?? null,
                    'store_id' => $pair['store_id'] ?? null,
                    // Self Collection and its store (client, 29 Dec 2026: they were left out here, so the order never
                    // kept its store - no own collection code, no store on the CSN and the bill)
                    'consignee_mode' => $pair['consignee_mode'] ?? null,
                    'consignee_store_id' => $pair['consignee_store_id'] ?? null,
                    'consignor_pic_name' => $pair['consignor_pic_name'] ?? null,
                    'consignor_pic_phone' => $pair['consignor_pic_phone'] ?? null,
                    'consignee_pic_name' => $pair['consignee_pic_name'] ?? null,
                    'consignee_pic_phone' => $pair['consignee_pic_phone'] ?? null,
                    'customer_do_number' => $pair['customer_do_number'] ?? null,
                    'expected_delivery_date' => $pair['expected_delivery_date'] ?? null,
                    'pickup_date' => $pair['pickup_date'] ?? null,
                    'lorry_id' => $pair['lorry_id'] ?? null,
                    'transfer_code_id' => $pair['transfer_code_id'] ?? null,
                    'csn_assignments' => $pair['csn_assignments'] ?? null,
                    'instructions' => $pair['instructions'] ?? null,
                    'admin_notes' => $pair['admin_notes'] ?? null,
                    'stops' => $pair['stops'] ?? null,
                    // the block's photos belong to its own record
                    'attachments' => array_values(array_filter($pair['attachments'] ?? [], 'is_array')),
                    'items' => collect($pair['items'] ?? [])->map(fn (array $item) => [
                        'item_name' => $item['item_name'] ?? null,
                        'uom' => $item['uom'] ?? null,
                        'quantity' => $item['quantity'] ?? 1,
                        // the piece's weight in kg (a product priced per kg is priced from it)
                        'weight' => $item['weight'] ?? null,
                        'dimensions' => $item['dimensions'] ?? null,
                        'catalog_key' => $item['catalog_key'] ?? null,
                        'line_type' => $item['line_type'] ?? null,
                        // price keyed in on the page for a product without a rate (used only when there is none)
                        'unit_price' => $item['unit_price'] ?? null,
                        // the line total keyed in on the page, kept as keyed (client, 6 Dec 2026); null = unit price x quantity
                        'fixed_total' => $item['fixed_total'] ?? null,
                        'attachments' => array_values(array_filter($item['attachments'] ?? [], 'is_array')),
                    ])->filter(fn (array $item) => filled($item['item_name']))->values()->all(),
                ];
            })->all());

            // an earlier order date (user, 19 Dec 2026; permission "orders.backdate"): the order and its records carry
            // that day as the day they were created (the time of day stays), so lists, filters and reports by order
            // date follow. Document numbers and a Cash Bill keep the day they are really made
            $backdated = null;

            if (filled($data['order_date'] ?? null)) {
                $day = \Illuminate\Support\Carbon::parse((string) $data['order_date'])->startOfDay();

                if ($day->isAfter(now()->startOfDay())) {
                    throw new InvalidArgumentException('The order date cannot be after today.');
                }

                if ($day->isBefore(now()->startOfDay()) && \App\Support\Permissions::allows('orders.backdate', $actor)) {
                    $backdated = $day->setTimeFrom(now());

                    foreach ($orders->all() as $order) {
                        $order->timestamps = false;
                        $order->forceFill(['created_at' => $backdated, 'quoted_at' => $backdated->toDateString()])->saveQuietly();
                        $order->timestamps = true;
                    }

                    $enquiry->timestamps = false;
                    $enquiry->forceFill(['created_at' => $backdated])->saveQuietly();
                    $enquiry->timestamps = true;
                }
            }

            activity()
                ->performedOn($enquiry)
                ->causedBy($actor)
                ->withProperties(['orders' => $orders->pluck('number')->all(), 'received_through' => $receivedThrough, 'order_date' => $backdated?->toDateString()])
                ->log('Order entered by admin on behalf of customer');

            return ['enquiry' => $enquiry->fresh(['quotations', 'salesperson']), 'orders' => $orders];
        });
    }
}
