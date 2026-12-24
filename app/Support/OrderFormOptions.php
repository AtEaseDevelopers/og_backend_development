<?php

namespace App\Support;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\CustomerAddress;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Store;

/**
 * Option lists and consignor defaults shared by the order pages (create / edit order)
 * and the order-record builders. Replaces the helpers that lived on the retired QuotationForm.
 */
class OrderFormOptions
{
    /** The KL branch's pick-up area (user, 10 Nov 2026), as the price list's Pickup Location. */
    public const KLANG_VALLEY = 'Klang Valley';

    /** Areas inside the Klang Valley: on a KL order's "From" list they are Klang Valley (lower case, exact names). */
    public const KLANG_VALLEY_AREAS = [
        'kuala lumpur', 'kl', 'petaling jaya', 'pj', 'shah alam', 'subang', 'subang jaya', 'usj', 'klang', 'port klang',
        'pelabuhan klang', 'puchong', 'cheras', 'ampang', 'kajang', 'bangi', 'bandar baru bangi', 'semenyih', 'seri kembangan',
        'serdang', 'balakong', 'selayang', 'batu caves', 'gombak', 'rawang', 'sungai buloh', 'kepong', 'damansara',
        'kota damansara', 'mont kiara', 'bukit jalil', 'sri petaling', 'setapak', 'wangsa maju', 'sentul', 'cyberjaya',
        'putrajaya', 'sepang', 'dengkil', 'sri damansara', 'bandar sunway', 'sunway', 'glenmarie', 'ara damansara',
    ];

    /**
     * The "From (price list location)" list of the Create order page: for the KL branch Klang Valley instead of
     * the areas inside it (user, 10 Nov 2026); another branch the destinations as before, without Klang Valley.
     *
     * @return array<int, string>
     */
    public static function fromLocationOptions(?string $branchCode): array
    {
        $isKl = strcasecmp((string) $branchCode, 'KL') === 0;
        $locations = Location::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $options = [];
        // without a Klang Valley area (the client's own area list has none, 16 Nov 2026) the areas inside it are
        // offered as they are
        $isKl = $isKl && $locations->contains(fn ($location) => strcasecmp(trim((string) $location->name), self::KLANG_VALLEY) === 0);

        foreach ($locations as $location) {
            $name = trim((string) $location->name);
            $isValley = strcasecmp($name, self::KLANG_VALLEY) === 0;

            if ($isKl ? in_array(strtolower($name), self::KLANG_VALLEY_AREAS, true) : $isValley) {
                continue;
            }

            $options[$location->id] = $name;
        }

        // Klang Valley first on a KL order
        if ($isKl && ($id = array_search(self::KLANG_VALLEY, $options, true)) !== false) {
            $options = [$id => self::KLANG_VALLEY] + $options;
        }

        return $options;
    }

    /**
     * The From area named in an address (client, 18 Nov 2026: "...42100 Klang, Selangor" gives Klang), out of the From
     * list of the branch; null when the address names none. The town after the postcode counts first, then the area
     * named last in the address (a street such as Jalan Ipoh comes before the town). On a KL order an area inside
     * Klang Valley gives Klang Valley, when the list has it.
     *
     * $destination (user, 10 Dec 2026): the To area of a consignee / drop-off address, out of the To list - no Klang
     * Valley there, so "...47000 Sungai Buloh, Selangor" gives Sungai Buloh itself.
     */
    public static function areaIdFromAddress(?string $address, ?string $branchCode, bool $destination = false): ?string
    {
        $text = mb_strtolower(trim((string) preg_replace('/[ \t]+/', ' ', (string) $address)));

        if ($text === '') {
            return null;
        }

        $names = array_map(fn ($name) => mb_strtolower(trim((string) $name)), $destination ? static::locationOptions() : static::fromLocationOptions($branchCode));

        $valley = false;

        if (! $destination && ($valley = array_search(mb_strtolower(self::KLANG_VALLEY), $names, true)) !== false) {
            foreach (self::KLANG_VALLEY_AREAS as $i => $area) {
                $names['v'.$i] = $area;
            }
        }

        $find = function (string $text) use ($names, $valley): ?string {
            $best = null;

            foreach ($names as $id => $name) {
                if (mb_strlen($name) < 3 || ! preg_match_all('/(?<![a-z0-9])'.preg_quote($name, '/').'(?![a-z0-9])/u', $text, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }

                $hit = end($m[0]);
                $rank = [$hit[1] + strlen($hit[0]), strlen($hit[0])];

                if ($best === null || $rank > $best[0]) {
                    $best = [$rank, is_string($id) && str_starts_with($id, 'v') ? $valley : $id];
                }
            }

            return $best !== null ? (string) $best[1] : null;
        };

        // the town follows the 5-digit postcode
        if (preg_match_all('/(?<!\d)\d{5}(?!\d)\s+([^,\n]+)/u', $text, $m) && ($id = $find(end($m[1]))) !== null) {
            return $id;
        }

        return $find($text);
    }

    /** @return array<int, string> */
    public static function locationOptions(): array
    {
        // the location's name only (its code repeated the name: "BAN_LONG — Ban Long", user 20 Oct 2026); Klang Valley
        // is a pick-up area, not a destination (user, 10 Nov 2026)
        return Location::query()
            ->where('is_active', true)
            ->where('name', '!=', self::KLANG_VALLEY)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Location $location) => [
                $location->id => trim((string) $location->name),
            ])
            ->all();
    }

    /** @return array<string, string> */
    public static function customerAddressOptions(?string $customerId): array
    {
        if (! $customerId) {
            return [];
        }

        return CustomerAddress::query()
            ->where('customer_id', $customerId)
            ->orderByDesc('is_default')
            ->get()
            ->mapWithKeys(fn (CustomerAddress $address) => [
                (string) $address->id => trim(($address->label ?: 'Address').' — '.$address->address),
            ])
            ->all();
    }

    /**
     * Consignor defaults for a customer: billing address, BRN, attention, payment terms,
     * the branch's "from" location and (optionally) the default pickup address.
     *
     * @return array<string, mixed>
     */
    public static function consignorStateForCustomer(?string $customerId, bool $withPickupPreset = true): array
    {
        if (! $customerId) {
            return [];
        }

        $customer = Customer::query()->with(['pics', 'addresses'])->find($customerId);

        if (! $customer) {
            return [];
        }

        $state = [
            // with the customer's Postcode and State at its end when the address does not end with them already
            'customer_address' => \App\Filament\Pages\CreateOrder::addressWithPostcodeState($customer->address, $customer->postcode, $customer->state, $customer->city),
            // the Postcode and State boxes under the billing address show the customer's own (client, 21 Dec 2026)
            'customer_postcode' => trim((string) $customer->postcode),
            'customer_city' => trim((string) $customer->city),
            'customer_state' => (string) (\App\Support\MalaysiaStates::name($customer->state) ?? ''),
            'consignor_brn' => $customer->brn ?? '',
            // the customer's person in charge: the default PIC, else the first, else the customer's attention / phone
            'attention' => $customer->pics->firstWhere('is_default', true)?->name
                ?? $customer->pics->first()?->name
                ?? ($customer->attention ?? ''),
            'customer_pic_phone' => ($customer->pics->firstWhere('is_default', true) ?? $customer->pics->first())?->phone
                ?? ($customer->phone ?? ''),
            'terms_of_payment' => $customer->credit_term_days
                ? $customer->credit_term_days.' days'
                : 'Cash / COD',
        ];

        $branchId = $customer->branch_id ?? CurrentCompany::branchId();
        $fromLocationId = static::fromLocationIdForBranch($branchId);

        if ($fromLocationId) {
            $state['from_location_id'] = (string) $fromLocationId;
        }

        if ($withPickupPreset) {
            $defaultAddress = $customer->addresses->firstWhere('is_default', true)
                ?? $customer->addresses->first();

            if ($defaultAddress) {
                $state['pickup_location_preset'] = (string) $defaultAddress->id;
                $state['pickup_location'] = static::formatAddress($defaultAddress);
                $state['pickup_postcode'] = trim((string) $defaultAddress->postcode);
                $state['pickup_city'] = trim((string) $defaultAddress->city);
                $state['pickup_state'] = (string) (\App\Support\MalaysiaStates::name($defaultAddress->state) ?? '');
            } elseif (filled($customer->address)) {
                // no saved address: the consignor address starts as the billing address (client, 17 Nov 2026) and
                // can be typed over
                $state['pickup_location_preset'] = static::NEW_ADDRESS;
                $state['pickup_location'] = trim((string) preg_replace('/\s+/', ' ', (string) $customer->address));
                $state['pickup_postcode'] = $state['customer_postcode'];
                $state['pickup_city'] = $state['customer_city'];
                $state['pickup_state'] = $state['customer_state'];
            }

            // the From follows the address (client, 18 Nov 2026), else it stays the branch's
            if (($area = static::areaIdFromAddress($state['pickup_location'] ?? null, CurrentCompany::branch()?->code)) !== null) {
                $state['from_location_id'] = $area;
            }
        }

        return $state;
    }

    public static function fromLocationIdForBranch(?int $branchId): ?int
    {
        if (! $branchId) {
            return null;
        }

        $branch = Branch::query()->find($branchId);

        if (! $branch) {
            return null;
        }

        return Location::query()
            ->where('is_active', true)
            ->where(function ($query) use ($branch) {
                $query->where('code', $branch->code)
                    ->orWhere('name', 'like', '%'.$branch->name.'%');
            })
            ->value('id');
    }

    public static function formatAddress(CustomerAddress $address): string
    {
        // each part once (full scan, 24 Dec 2026): a saved address that holds its postcode and city in the address
        // text and in their own boxes was written "..., 80000 Johor Bahru, 80000, Johor Bahru, Johor"
        return trim(collect([
            $address->label,
            AddressNames::line($address->address, $address->postcode, $address->city, $address->state),
        ])->filter()->implode(', '));
    }

    /** formatAddress() as it was before 24 Dec 2026 (every part joined): an order saved then still finds its saved address. */
    private static function formatAddressAsBefore(CustomerAddress $address): string
    {
        return trim(collect([$address->label, $address->address, $address->postcode, $address->city, $address->state])->filter()->implode(', '));
    }

    /** Pickup location picker value for "type a new address" (saved addresses use their id). */
    public const NEW_ADDRESS = 'new';

    /**
     * Pickup / drop-off location picker value for an address text: the saved customer address it was taken
     * from, else "new address" when there is text, else nothing.
     */
    public static function pickupPresetFor(?string $customerId, ?string $text): string
    {
        $text = trim((string) $text);

        if ($text === '') {
            return '';
        }

        if ($customerId) {
            $match = CustomerAddress::query()->where('customer_id', $customerId)->get()
                ->first(fn (CustomerAddress $address) => in_array($text, [static::formatAddress($address), static::formatAddressAsBefore($address)], true));

            if ($match) {
                return (string) $match->id;
            }
        }

        return self::NEW_ADDRESS;
    }

    /**
     * Stores (Master Data → Stores) a consignor can bring the goods to: the company's active stores, plus the
     * given ids so a record keeps showing a store that was deactivated since. Each option has the store name
     * (with its branch) and a second line with the address, From, PIC and contact number.
     *
     * @param  list<int|string|null>  $keep
     * @return array<int, array{label: string, sub: string}>
     */
    public static function storeOptions(array $keep = []): array
    {
        $keep = array_values(array_filter(array_map('intval', $keep)));

        return Store::query()
            ->with(['branch:id,name,code', 'saLocation:id,name,csn_prefix', 'location:id,name'])
            ->when(CurrentCompany::id(), fn ($query, $id) => $query->where('company_id', $id))
            ->where(fn ($query) => $query->where('is_active', true)->when($keep !== [], fn ($q) => $q->orWhereIn('id', $keep)))
            ->get()
            ->sortBy(fn (Store $store) => [$store->saLocation?->name ?? $store->branch?->name, $store->name])
            ->mapWithKeys(fn (Store $store) => [$store->id => [
                // the store with its branch (several stores per branch, user 28 Oct 2026)
                'label' => $store->label().(($store->saLocation ?? $store->branch) ? ' · '.($store->saLocation?->name ?? $store->branch->name) : ''),
                'sub' => collect([
                    static::oneLine($store->address),
                    $store->location ? 'From '.$store->location->name : null,
                    filled($store->pic_name) ? 'PIC '.$store->pic_name : null,
                    $store->pic_phone,
                ])->filter()->implode(' · '),
            ]])
            ->all();
    }

    /**
     * What a Store block takes from the picked store: its address as the pickup location (the store name when it
     * has none), its PIC and contact number, its "From" location (else the price-list location of its branch)
     * and its branch.
     *
     * @return array{store_id: int, branch_id: int, pickup_location: string, consignor_pic_name: string, consignor_pic_phone: string, from_location_id: string}|null
     */
    public static function storeDefaults(mixed $storeId): ?array
    {
        $store = filled($storeId) ? Store::query()->find($storeId) : null;

        if (! $store) {
            return null;
        }

        return [
            'store_id' => (int) $store->id,
            'branch_id' => (int) $store->branch_id,
            'pickup_location' => static::storeAddress($store),
            'consignor_pic_name' => trim((string) $store->pic_name),
            'consignor_pic_phone' => trim((string) $store->pic_phone),
            'from_location_id' => (string) ($store->location_id ?: (static::fromLocationIdForBranch($store->branch_id) ?? '')),
        ];
    }

    /** A store's pickup location: its address on one line, else its branch's address (user, 28 Oct 2026), else its name. */
    public static function storeAddress(?Store $store): string
    {
        if (! $store) {
            return '';
        }

        return static::oneLine($store->address) ?: static::oneLine($store->branch?->address) ?: (string) $store->name;
    }

    private static function oneLine(?string $text): string
    {
        return trim((string) preg_replace('/\s*\R\s*/', ', ', trim((string) $text)));
    }
}
