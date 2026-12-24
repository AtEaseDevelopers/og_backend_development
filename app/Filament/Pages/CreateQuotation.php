<?php

namespace App\Filament\Pages;

use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Lead;
use App\Domains\MasterData\Models\Uom;
use App\Domains\Quotation\Models\Quote;
use App\Enums\DropOffType;
use App\Enums\OrderType;
use App\Enums\ServiceType;
use App\Filament\Resources\LeadResource;
use App\Filament\Resources\QuoteResource;
use App\Filament\Resources\UomResource;
use App\Services\Imports\ClientPriceListImporter;
use App\Support\CurrentCompany;
use App\Support\UomPriceRows;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * Create quotation (Operations → Quotation, user 20 Oct 2026): the Create order page for a quotation. A customer
 * or a lead ("+ New lead" adds one to Master Data → Leads), the quotation date (today), PIC and billing address,
 * and the consignor & consignee blocks with products at the default price (editable: the price quoted). Saved as a
 * Pending confirmation quotation; "Accept by customer" on the quotation list makes the order from it later.
 */
class CreateQuotation extends CreateOrder
{
    /** Open to the roles ticked for "quotations.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canAccess(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $slug = 'quotations/new';

    /** Editing a quotation (?quote=id): its id. */
    public ?int $quoteId = null;

    /**
     * An accepted quotation is opened to be read (user, 26 Nov 2026 - it opened the customer's page, there was no
     * page of the quotation itself): the same form, nothing editable, with a PDF button at the top right.
     */
    #[\Livewire\Attributes\Locked]
    public bool $viewOnly = false;

    /** A new quotation started from a customer's special prices (?from_customer=id): that customer's name. */
    public ?string $prefilledFrom = null;

    public function isViewOnly(): bool
    {
        return $this->viewOnly;
    }

    /** An accepted quotation has its own page to read (user, 26 Nov 2026: not the form with its fields greyed out). */
    public function getView(): string
    {
        return $this->viewOnly ? 'filament.pages.quotation-view' : parent::getView();
    }

    /**
     * What the view page shows: the quotation's details, then each product - its type, locations, size, minimum
     * charges, extra charges and quantity ranges - and the additional charges.
     *
     * @return array<string, mixed>
     */
    public function quotationView(): array
    {
        $quote = Quote::query()->with(['customer', 'lead', 'creator'])->findOrFail($this->quoteId);
        $form = (array) $quote->form;
        $locations = \App\Domains\MasterData\Models\Location::query()->withTrashed()->pluck('name', 'id');
        $money = fn ($value) => is_numeric($value) ? 'RM '.number_format((float) $value, 2) : null;
        $size = function (array $item): ?string {
            $range = function (string $dim) use ($item): ?string {
                $min = $item[$dim] ?? null;
                $max = $item[$dim.'_max'] ?? null;

                return match (true) {
                    ! is_numeric($min) && ! is_numeric($max) => null,
                    is_numeric($min) && is_numeric($max) && (float) $min !== (float) $max => (float) $min.' – '.(float) $max,
                    default => (string) (float) (is_numeric($max) ? $max : $min),
                };
            };
            $parts = array_filter(['L' => $range('length'), 'W' => $range('width'), 'H' => $range('height')]);
            $text = implode(' × ', array_map(fn ($label, $value) => $label.' '.$value, array_keys($parts), $parts));
            $kg = is_numeric($item['weight'] ?? null) ? (float) $item['weight'].' kg' : null;

            return trim($text.($text !== '' ? ' cm' : '').($kg ? ($text !== '' ? ' · ' : '').$kg : '')) ?: null;
        };

        $products = [];

        foreach (array_values((array) $quote->pairs) as $pair) {
            foreach ((array) ($pair['items'] ?? []) as $item) {
                $special = (array) ($item['special'] ?? []);
                $kind = $this->itemKind($item);
                $products[] = [
                    'name' => (string) ($item['item_name'] ?? '') ?: '—',
                    'type' => trim((Uom::CATEGORIES[$kind] ?? '').(filled($item['sub_category'] ?? null) && ! in_array($item['sub_category'], ['__new__'], true) ? ' · '.$item['sub_category'] : ''), ' ·'),
                    'pickup' => filled($pair['from_location_id'] ?? null) ? ($locations[$pair['from_location_id']] ?? null) : null,
                    'dropoff' => filled($pair['to_location_id'] ?? null) ? ($locations[$pair['to_location_id']] ?? null) : null,
                    'drop_off_type' => \App\Support\DropOffTypes::label((string) ($pair['drop_off_type'] ?? '')),
                    'size' => $size($item),
                    'charges' => array_filter([
                        'Pick-up minimum' => $money($special['pickup_min_charge'] ?? null),
                        'Extra charges' => $money($pair['extra_charge'] ?? null),
                        'Construction site minimum' => $money($special['construction_min_charge'] ?? null),
                        'Drop-off minimum' => $money($special['drop_off_min_charge'] ?? null),
                    ]),
                    'ranges' => UomPriceRows::rangeLines($special),
                ];
            }
        }

        $contact = filled($form['contact_person_id'] ?? null) ? \App\Models\User::query()->whereKey($form['contact_person_id'])->value('name') : null;

        return [
            'number' => $quote->number,
            'details' => array_filter([
                'Quotation type' => Quote::TYPES[$quote->type] ?? null,
                'Quotation date' => $quote->quote_date?->format('d/m/Y'),
                'Customer / lead' => $quote->customer ? trim(($quote->customer->code ? $quote->customer->code.' — ' : '').$quote->customer->company_name) : ($quote->partyName() ?? null),
                'Billing address' => trim((string) ($form['customer_address'] ?? '')) ?: $quote->customer?->fullAddress(),
                'PIC name' => trim((string) ($form['customer_pic_name'] ?? '')) ?: null,
                'Contact number' => trim((string) ($form['customer_pic_phone'] ?? '')) ?: null,
                'Contact person' => $contact ?? $quote->creator?->name,
                'Created by' => $quote->creator?->name,
                'Accepted' => trim(($quote->accepted_by ? 'by '.$quote->accepted_by : '').($quote->accepted_at ? ' · '.$quote->accepted_at->format('d/m/Y') : '')) ?: null,
            ]),
            'products' => $products,
            'extra' => \App\Support\QuoteExtraCharges::lines((array) $quote->pairs, $form['pickups'] ?? null, $form['pickup_min_charge'] ?? null),
        ];
    }

    /** What the view page shows beside the title: the status line, the PDF and the customer's special prices. @return array{status: string, pdf: string, customer_url: ?string}|null */
    public function viewInfo(): ?array
    {
        $quote = $this->viewOnly && $this->quoteId ? Quote::query()->with('customer')->find($this->quoteId) : null;

        if (! $quote) {
            return null;
        }

        return [
            'status' => $quote->statusLabel().(filled($quote->accepted_by) ? ' by '.$quote->accepted_by : '').($quote->accepted_at ? ' · '.$quote->accepted_at->format('d/m/Y') : ''),
            'pdf' => QuoteResource::pdfUrl($quote),
            'customer_url' => $quote->customer ? \App\Filament\Resources\CustomerResource::specialPriceUrl($quote->customer) : null,
        ];
    }

    public function mount(): void
    {
        parent::mount();

        $id = (int) request()->query('quote', 0);

        if ($id > 0) {
            $quote = Quote::query()->when(CurrentCompany::id(), fn ($q, $companyId) => $q->where('company_id', $companyId))->find($id);
            abort_unless($quote, 404);

            $this->quoteId = $quote->id;
            // no longer pending (accepted): shown, not edited
            $this->viewOnly = ! $quote->isPending();
            $this->form = array_merge($this->formTemplate(), (array) $quote->form, [
                'customer_id' => $quote->customer_id ? (string) $quote->customer_id : '',
                'lead_id' => $quote->lead_id ? (string) $quote->lead_id : '',
                'party' => $quote->customer_id ? 'customer:'.$quote->customer_id : ($quote->lead_id ? 'lead:'.$quote->lead_id : ''),
                'quote_date' => $quote->quote_date?->toDateString() ?? today()->toDateString(),
                'quote_type' => $quote->type ?: Quote::TYPE_CUSTOMER,
            ]);
            // a quotation saved without a billing address shows the customer's own from Master Data (client, 23 Dec 2026)
            if (blank($this->form['customer_address'] ?? null) && $quote->customer_id) {
                $own = \App\Support\OrderFormOptions::consignorStateForCustomer((string) $quote->customer_id, false);

                foreach (['customer_address', 'customer_postcode', 'customer_city', 'customer_state'] as $key) {
                    $this->form[$key] = (string) ($own[$key] ?? '');
                }
            }
            // one product per row (an older quotation's block of several products becomes one row each)
            $rows = [];

            foreach ((array) ($quote->pairs ?: [$this->pairTemplate()]) as $pair) {
                foreach (($pair['items'] ?? []) ?: [$this->itemTemplate()] as $item) {
                    $item = array_merge($this->itemTemplate(), $item);

                    // an older quotation kept the product only: its type and sub-category are read from the product, so
                    // the three dropdowns of the row show what was quoted
                    if (blank($item['sub_category'] ?? null) && preg_match('/^uom:(\d+)$/', (string) ($item['catalog_key'] ?? ''), $m) && ($product = Uom::query()->find((int) $m[1]))) {
                        $item['kind'] = $item['kind'] ?: (string) $product->category;
                        $item['sub_category'] = (string) $product->sub_category;
                    }

                    $rows[] = array_merge($this->pairTemplate(), $pair, ['items' => [$item]]);
                }
            }

            $savedPickups = (array) (((array) $quote->form)['pickups'] ?? []);
            $this->pairs = $this->groupRows($rows, $savedPickups !== [] ? (array) ($quote->pairs ?: []) : []);
            $this->form['pickups'] = $this->pickupsFor($savedPickups);
            $this->readDropOffMinimum();
            $this->orders = [$this->snapshotActive()];

            return;
        }

        $customerId = (int) request()->query('from_customer', 0);

        if ($customerId > 0) {
            $this->prefillFromSpecialPrices($customerId);
            // the minimum of each drop-off location, from what the special price rows carry
            $this->readDropOffMinimum();
        }

        $this->form['pickups'] = $this->pickupsFor(array_filter((array) ($this->form['pickups'] ?? []), fn ($pickup) => filled($pickup['location_id'] ?? null)));
        $this->orders = [$this->snapshotActive()];
    }

    /**
     * "Edit" on a customer without a quotation (user, 26 Nov 2026 - a customer from the old system: its prices came in
     * with the special price list, there is no quotation of them): a new quotation for that customer with one product
     * row per special price row - product, pickup and drop-off location, drop-off type, minimum charges and quantity
     * ranges - to change and save, so the record is made up afterwards.
     */
    protected function prefillFromSpecialPrices(int $customerId): void
    {
        $customer = Customer::query()->when(CurrentCompany::id(), fn ($q, $companyId) => $q->where('company_id', $companyId))->find($customerId);

        if (! $customer) {
            return;
        }

        $this->form = array_merge($this->form, [
            'quote_type' => Quote::TYPE_CUSTOMER,
            'party' => 'customer:'.$customer->id,
            'customer_id' => (string) $customer->id,
            'lead_id' => '',
            // the billing address and its Postcode, City and State boxes, as picking the customer fills them
            ...array_intersect_key(\App\Support\OrderFormOptions::consignorStateForCustomer((string) $customer->id, false), array_flip(['customer_address', 'customer_postcode', 'customer_city', 'customer_state'])),
            'customer_pic_name' => trim((string) ($customer->attention ?? '')),
            'customer_pic_phone' => trim((string) ($customer->phone ?? '')),
        ]);

        $locations = \App\Domains\MasterData\Models\Location::query()->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower(trim((string) $name)) => $id]);
        $rows = [];

        foreach (\App\Filament\Resources\CustomerResource::specialPrices($customer) as $price) {
            $uom = Uom::query()->find($price['uom_id']);

            if (! $uom) {
                continue;
            }

            $special = array_merge(UomPriceRows::blankRow(), array_intersect_key($price, UomPriceRows::blankRow()), ['effective_from' => null, 'expires_on' => null]);
            $shown = count(array_filter(UomPriceRows::RANGES, fn (string $l) => filled($special["range_{$l}_from"] ?? null) || filled($special["range_{$l}_price"] ?? null)));
            // the Pickup Location column may name several ("Rawang, Klang"): each is a pickup, the first the row's
            $named = array_values(array_filter(array_map(fn (string $name) => $locations[mb_strtolower(trim($name))] ?? null, explode(',', (string) ($price['pickup_location'] ?? '')))));
            $pickup = $named[0] ?? null;

            foreach ($named as $id) {
                $pickups[(string) $id] ??= ['location_id' => (string) $id, 'extra_charge' => ''];
            }

            // a special price kept per pickup (client, 1 Dec 2026): that pickup with its extra charges, the product once
            if (filled($price['pickup_location_id'] ?? null)) {
                $pickups[(string) $price['pickup_location_id']] = ['location_id' => (string) $price['pickup_location_id'], 'extra_charge' => (string) ($price['pickup_extra_charge'] ?? '')];
                $once = $uom->id.'|'.($price['location_id'] ?? '').'|'.(($price['drop_off_type'] ?? '') ?: DropOffType::Default->value);

                if (isset($seen[$once])) {
                    continue;
                }

                $seen[$once] = true;
            }
            $dropOff = ($price['drop_off_type'] ?? '') ?: DropOffType::Default->value;
            $item = array_merge($this->itemTemplate(), [
                'kind' => (string) ($uom->category ?: Uom::MEASUREMENT),
                'sub_category' => (string) $uom->sub_category,
                'base_item' => (string) ($uom->base_item ?? ''),
                'line_type' => 'uom',
                'catalog_key' => 'uom:'.$uom->id,
                'item_name' => $uom->name,
                'uom' => $uom->code,
                'special' => $special,
                'special_for' => 'uom:'.$uom->id.'|'.$price['location_id'].'|'.$dropOff,
                'ranges_shown' => max(1, $shown),
            ]);

            $rows[] = array_merge($this->pairTemplate(), [
                'from_location_id' => $pickup ? (string) $pickup : '',
                'to_location_id' => filled($price['location_id'] ?? null) ? (string) $price['location_id'] : '',
                'drop_off_type' => $dropOff,
                'items' => [$item],
            ]);
        }

        if ($rows !== []) {
            $this->pairs = $this->groupRows($rows, []);
        }

        $this->form['pickups'] = array_values($pickups ?? []);

        $this->prefilledFrom = $customer->company_name;
        $this->orders = [$this->snapshotActive()];
    }

    public static function getRelativeRouteName(): string
    {
        return 'quotations.create';
    }

    public function getTitle(): string
    {
        return $this->viewOnly ? 'Quotation' : ($this->quoteId ? 'Edit quotation' : 'Create quotation');
    }

    public function isQuote(): bool
    {
        return true;
    }

    public function quoteNumber(): ?string
    {
        return $this->quoteId ? 'Quotation '.Quote::query()->whereKey($this->quoteId)->value('number') : null;
    }

    public function pageCopy(): array
    {
        $number = $this->quoteId ? Quote::query()->whereKey($this->quoteId)->value('number') : null;

        return [
            'back_url' => QuoteResource::getUrl('index'),
            'back_label' => '', // the path above leads to Quotations (user, 4 Nov 2026)
            'crumb' => 'Operations / Quotation',
            'title' => $number ? ($this->viewOnly ? 'Quotation '.$number : 'Edit quotation '.$number) : 'Create quotation',
            'sub' => 'Quote a customer or a lead. When the customer agrees, use Accept by customer on the quotation list.',
            'cancel_url' => QuoteResource::getUrl('index'),
            'submit' => $this->quoteId ? 'Save quotation' : 'Create quotation',
        ];
    }

    /** @return array<string, mixed> */
    protected function formTemplate(): array
    {
        return parent::formTemplate() + [
            // "customer:12" or "lead:3"
            'party' => '',
            'lead_id' => '',
            'quote_date' => today()->toDateString(),
            'quote_type' => Quote::TYPE_CUSTOMER,
            // the pickup locations of the quotation, each with its optional extra charges (client, 1 Dec 2026)
            'pickups' => [['location_id' => '', 'extra_charge' => '']],
            // the default charges of the quotation, filled at the top of section 3; empty = the price list's
            'pickup_min_charge' => '',
            'construction_min_charge' => '',
            // the drop-off minimum of the quotation (user, 1 Dec 2026: one box in section 3, not one a price row);
            // empty = none. It is written on every row (what the result, the PDF and Accept by customer read)
            'drop_off_min_charge' => '',
            // a minimum of its own for a drop-off type used in section 2 (user, 2 Dec 2026: "Shopping Centre minimum"),
            // by type; empty = the drop-off minimum above
            'drop_off_type_min' => [],
            // the tick in front of each site minimum of section 3 (user, 8 Dec 2026): ticked = its line is printed
            // under the quotation ("Minimum charge to construction site RM 80.00 per trip"), by drop-off type
            'site_min_note' => [],
        ];
    }

    /**
     * The pickups of a quotation: as saved, or - a quotation saved before 1 Dec 2026, or a new one - read from its
     * rows (each pickup location and extra charges once). The rows no longer carry extra charges.
     *
     * @param  array<int, mixed>  $saved
     * @return list<array{location_id: string, extra_charge: string}>
     */
    protected function pickupsFor(array $saved): array
    {
        $pickups = [];

        foreach ($saved as $pickup) {
            if (is_array($pickup)) {
                $pickups[] = ['location_id' => (string) ($pickup['location_id'] ?? ''), 'extra_charge' => (string) ($pickup['extra_charge'] ?? '')];
            }
        }

        if ($pickups === []) {
            foreach ($this->pairs as $pair) {
                $location = (string) ($pair['from_location_id'] ?? '');
                $extra = is_numeric($pair['extra_charge'] ?? null) && (float) $pair['extra_charge'] > 0 ? (string) $pair['extra_charge'] : '';

                if ($location !== '' || $extra !== '') {
                    $pickups[$location.'|'.$extra] = ['location_id' => $location, 'extra_charge' => $extra];
                }
            }
        }

        foreach ($this->pairs as &$pair) {
            $pair['extra_charge'] = '';
        }

        return array_values($pickups) ?: [['location_id' => '', 'extra_charge' => '']];
    }

    /**
     * Every row is picked up at the first pickup location: what the price list's pick-up minimum, the PDF and the
     * special price made by Accept by customer read. A first pickup still empty takes the rows' location (the
     * customer's own area).
     */
    /**
     * Each drop-off location has its own minimum (client, 6 Dec 2026): the box beside the Drop-off location of a card.
     * Every row of the card keeps it ('drop_off_min'), so it survives a row being removed. A saved quotation opened
     * that has none yet (the minimum was one box of section 3 from 1 Dec, a box on each price row before that) takes
     * it from what its rows carry; a card whose rows carry different minimums is left as it is until its box is filled.
     */
    protected function readDropOffMinimum(): void
    {
        // a drop-off type used in section 2 has a site minimum of its own in section 3 (user, 8 Dec 2026)
        $byType = $this->dropOffTypeMinimums();

        foreach ($this->dropOffCards() as $rows) {
            if (array_filter($rows, fn (int $n) => array_key_exists('drop_off_min', $this->pairs[$n])) !== []) {
                continue;
            }

            // the rows whose minimum is not their drop-off type's own (section 3) say what the location's is
            $own = collect($rows)
                ->reject(fn (int $n) => is_numeric($byType[(string) (($this->pairs[$n]['drop_off_type'] ?? '') ?: 'default')] ?? null))
                // a per-piece product's minimum is its own, not the location's
                ->reject(fn (int $n) => $this->perPieceProduct($this->pairs[$n]) !== null)
                ->map(fn (int $n) => $this->pairs[$n]['items'][0]['special']['drop_off_min_charge'] ?? null)
                ->map(fn ($value) => is_numeric($value) && (float) $value > 0 ? rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') : '')
                ->unique()->values();

            foreach ($rows as $n) {
                if ($own->count() > 1) {
                    $this->pairs[$n]['drop_off_min_mixed'] = true;
                }

                $this->pairs[$n]['drop_off_min'] = $own->count() === 1 ? (string) $own[0] : '';
            }
        }

        // the one box of section 3 is gone: its amount is on the cards now
        $this->form['drop_off_min_charge'] = '';
    }

    /** The row's product when its minimum is per piece (Master Data: a cable drum, by its diameter), else null. */
    public function perPieceProduct(array $pair): ?Uom
    {
        $item = (array) (($pair['items'] ?? [])[0] ?? []);
        [$type, $id] = array_pad(explode(':', (string) ($item['catalog_key'] ?? ''), 2), 2, null);
        $name = trim((string) ($item['item_name'] ?? ''));

        if ($type !== 'uom' && $name === '') {
            return null;
        }

        // only the few products switched to a minimum per piece are looked at
        return Uom::query()->where('min_charge_per_piece', true)->when($type === 'uom', fn ($q) => $q->whereKey($id), fn ($q) => $q->where('name', $name))->first();
    }

    /** The price list's minimum per piece of the row's product at its drop-off location and type; null = none. */
    public function perPieceDefault(array $pair): ?float
    {
        $uom = $this->perPieceProduct($pair);

        if (! $uom || blank($pair['to_location_id'] ?? null)) {
            return null;
        }

        $row = UomPriceRows::defaultRow($uom->id, (int) $pair['to_location_id'], (string) (($pair['drop_off_type'] ?? '') ?: 'default'), null, today()->toDateString());

        return is_numeric($row['drop_off_min_charge'] ?? null) && (float) $row['drop_off_min_charge'] > 0 ? (float) $row['drop_off_min_charge'] : null;
    }

    /** The rows of each drop-off card, in order. @return list<list<int>> */
    protected function dropOffCards(): array
    {
        $cards = [];

        foreach ($this->pairs as $n => $pair) {
            $cards[(string) ($pair['pickup_group'] ?? 'row-'.$n)][] = $n;
        }

        return array_values($cards);
    }

    /**
     * The minimum of each row: its drop-off location's (the card's box), unless its drop-off type has a minimum of
     * its own in section 3.
     */
    protected function pushDropOffMinimum(): void
    {
        // a drop-off type used in section 2 has a site minimum of its own in section 3 (user, 8 Dec 2026)
        $byType = $this->dropOffTypeMinimums();

        foreach ($this->dropOffCards() as $rows) {
            // the card's amount is on its first row (the box is bound to it); a row added to the card has none yet
            $holder = collect($rows)->first(fn (int $n) => array_key_exists('drop_off_min', $this->pairs[$n]));
            $value = $holder !== null && is_numeric($this->pairs[$holder]['drop_off_min']) ? (string) $this->pairs[$holder]['drop_off_min'] : '';
            $mixed = ! empty($this->pairs[$rows[0]]['drop_off_min_mixed']);

            foreach ($rows as $n) {
                $this->pairs[$n]['drop_off_min'] = $value;

                // a product whose minimum is per piece (a cable drum): its row keeps the minimum of ONE piece, keyed in
                // on the row, else the price list's - not the drop-off location's (client, 21 Dec 2026)
                if ($this->perPieceProduct($this->pairs[$n])) {
                    if (isset($this->pairs[$n]['items'][0])) {
                        $keyed = $this->pairs[$n]['per_piece_min'] ?? '';
                        $this->pairs[$n]['items'][0]['special']['drop_off_min_charge'] = is_numeric($keyed) ? (string) $keyed : (string) ($this->perPieceDefault($this->pairs[$n]) ?? '');
                    }

                    continue;
                }

                $own = $byType[(string) (($this->pairs[$n]['drop_off_type'] ?? '') ?: 'default')] ?? null;

                if ($mixed) {
                    $this->pairs[$n]['drop_off_min_mixed'] = true;

                    if (! is_numeric($own)) {
                        continue;
                    }
                }

                if (isset($this->pairs[$n]['items'][0])) {
                    $this->pairs[$n]['items'][0]['special']['drop_off_min_charge'] = is_numeric($own) ? (string) $own : $value;
                }
            }
        }
    }

    /**
     * The drop-off types of section 2 that get a site minimum box in section 3 (user, 8 Dec 2026: Hospital chosen
     * above, "Hospital site minimum" below): each one used other than Default (the box beside the drop-off location)
     * and Construction Site (its own box, see usesConstructionSite).
     *
     * @return array<string, string> type => label
     */
    public function dropOffMinimumTypes(array $pairs): array
    {
        $used = array_unique(array_map(fn ($pair) => (string) (($pair['drop_off_type'] ?? '') ?: 'default'), $pairs));

        return array_diff_key(array_intersect_key(\App\Support\DropOffTypes::options(), array_flip($used)), ['default' => 1, 'construction' => 1]);
    }

    /** Section 3 shows the construction site minimum box only when a drop-off of section 2 is a Construction Site. */
    public function usesConstructionSite(array $pairs): bool
    {
        return collect($pairs)->contains(fn ($pair) => ($pair['drop_off_type'] ?? '') === \App\Enums\DropOffType::Construction->value);
    }

    /** The site minimums keyed in section 3, of the drop-off types still used in section 2. @return array<string, string> */
    protected function dropOffTypeMinimums(): array
    {
        return array_map('strval', array_filter(array_intersect_key((array) ($this->form['drop_off_type_min'] ?? []), $this->dropOffMinimumTypes($this->pairs)), 'is_numeric'));
    }

    protected function pushPickup(): void
    {
        $this->form['pickups'] = array_values((array) ($this->form['pickups'] ?? [])) ?: [['location_id' => '', 'extra_charge' => '']];
        $first = (string) ($this->form['pickups'][0]['location_id'] ?? '');

        if ($first === '') {
            $first = (string) (collect($this->pairs)->pluck('from_location_id')->filter()->first() ?? '');
            $this->form['pickups'][0]['location_id'] = $first;
        }

        foreach ($this->pairs as &$pair) {
            $pair['from_location_id'] = $first;
            $pair['extra_charge'] = '';
        }
    }

    /**
     * The price list's minimum charge of a product row (user, 21 Oct 2026): with a pickup location the goods are
     * collected, so the pick-up minimum applies (e.g. RM 250); without one only the drop-off / construction site
     * minimums do. The highest applies; a row below it is topped up.
     */
    public function pairMinimum(int $index, array $lineTotals): ?array
    {
        if (! isset($this->pairs[$index])) {
            return null;
        }

        $service = $this->pairs[$index]['service_type'] ?? null;
        $this->pairs[$index]['service_type'] = filled($this->pairs[$index]['from_location_id'] ?? null) ? ServiceType::Pickup->value : ServiceType::Store->value;

        try {
            return parent::pairMinimum($index, $lineTotals);
        } finally {
            $this->pairs[$index]['service_type'] = $service;
        }
    }

    /** One quotation per page. */
    public function canAddOrder(): bool
    {
        return false;
    }

    /** Prices show at once (the default price, editable). */
    public function showPrices(): bool
    {
        return true;
    }

    public function showReceivedThrough(): bool
    {
        return false;
    }

    /** The default price is quoted (not the customer's special price). */
    protected function pricingCustomerId(): ?int
    {
        return null;
    }

    /** @return array<string, string> */
    public function catalogOptions(string $type): array
    {
        return app(\App\Support\QuotationPricingLookup::class)->catalogOptionsForType($type ?: 'uom', null);
    }

    /** Customers and leads of the company for the picker ("customer:12" / "lead:3"). @return array<string, array{label: string, lead: bool}> */
    public function partyOptions(): array
    {
        $companyId = CurrentCompany::id();
        $customers = Customer::query()->when($companyId, fn ($q, $id) => $q->where('company_id', $id))->where('status', 'active')->orderBy('company_name')->get(['id', 'code', 'company_name'])
            ->mapWithKeys(fn (Customer $c) => ['customer:'.$c->id => ['label' => trim(($c->code ? $c->code.' — ' : '').$c->company_name), 'lead' => false]]);
        $leads = Lead::query()->when($companyId, fn ($q, $id) => $q->where('company_id', $id))->whereNull('customer_id')->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            ->mapWithKeys(fn (Lead $lead) => ['lead:'.$lead->id => ['label' => $lead->name, 'lead' => true]]);

        return $leads->all() + $customers->all();
    }

    public function customerName(): ?string
    {
        if (filled($this->form['customer_id'] ?? null)) {
            return parent::customerName();
        }

        return filled($this->form['lead_id'] ?? null) ? Lead::query()->whereKey($this->form['lead_id'])->value('name') : null;
    }

    /** A lead (not a customer yet): Cash or COD (Credit / Term needs a credit customer). */
    public function orderTypeOptions(): array
    {
        if (blank($this->form['customer_id'] ?? null) && filled($this->form['lead_id'] ?? null)) {
            return [OrderType::Cash->value => OrderType::Cash->getLabel(), OrderType::Cod->value => OrderType::Cod->getLabel()];
        }

        return parent::orderTypeOptions();
    }

    public function updatingForm(mixed $value, ?string $key = null): void
    {
        abort_if($this->viewOnly, 403);

        if (str_starts_with((string) $key, 'pickups.')) {
            return;
        }

        if ($key === 'party') {
            parent::updatingForm(str_starts_with((string) $value, 'customer:') ? substr((string) $value, 9) : '', 'customer_id');

            return;
        }

        parent::updatingForm($value, $key);
    }

    /** Picking a customer fills section 1 as on Create order; picking a lead fills it with the lead's details. */
    public function updatedForm($value, string $key): void
    {
        // a pickup's own field needs nothing else; any other change (the customer: the rows take its area) goes first
        if (! str_starts_with($key, 'pickups.')) {
            $this->applyFormUpdate($value, $key);
        }

        // the first pickup set back to "Select" stays empty (client, 21 Dec 2026: a pickup chosen by accident could not be
        // removed - pushPickup filled it again from the rows)
        if ($key === 'pickups.0.location_id' && blank($value)) {
            foreach ($this->pairs as &$pair) {
                $pair['from_location_id'] = '';
            }
            unset($pair);
        }

        $this->pushPickup();
        $this->pushDropOffMinimum();
    }

    protected function applyFormUpdate($value, string $key): void
    {
        if ($key !== 'party') {
            parent::updatedForm($value, $key);

            return;
        }

        [$type, $id] = array_pad(explode(':', (string) $value, 2), 2, '');

        if ($type === 'customer' && $id !== '') {
            $this->form['lead_id'] = '';
            $this->form['customer_id'] = $id;
            parent::updatedForm($id, 'customer_id');

            return;
        }

        $previousPic = [
            'customer_pic_name' => trim((string) ($this->form['customer_pic_name'] ?? '')),
            'customer_pic_phone' => trim((string) ($this->form['customer_pic_phone'] ?? '')),
        ];
        $lead = $type === 'lead' && $id !== '' ? Lead::query()->find($id) : null;
        $this->form['lead_id'] = $lead ? (string) $lead->id : '';
        $this->form['customer_id'] = '';
        parent::updatedForm('', 'customer_id');

        if ($lead) {
            $this->form['customer_address'] = (string) ($lead->billing_address ?: $lead->address);
            $this->form['customer_city'] = (string) $lead->city;
            $this->form['customer_pic_name'] = (string) $lead->pic_name;
            $this->form['customer_pic_phone'] = (string) $lead->contact;
            $this->syncConsignorPic($previousPic);
        }
    }

    /**
     * "History" at the top of the Edit quotation page (user, 16 Nov 2026): every save that changed something — when,
     * who, and each field from which value to which value.
     */
    public function historyAction(): Action
    {
        return Action::make('history')
            ->label('History')
            ->modalHeading(fn () => 'History of '.($this->quoteNumber() ?? 'the quotation'))
            ->modalDescription('The changes saved on this quotation, the latest first.')
            ->modalContent(fn () => view('filament.pages.partials.quote-history', [
                'history' => $this->quoteId ? \App\Support\QuoteChangeLog::history($this->quoteId) : collect(),
            ]))
            ->modalWidth(MaxWidth::FourExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /** "+ New lead": added to Master Data → Leads and picked for this quotation. */
    public function createLeadAction(): Action
    {
        return Action::make('createLead')
            ->label('New lead')
            ->modalHeading('New lead')
            ->modalDescription('A customer without a record yet. The lead is kept in Master Data → Leads; it becomes a customer when its quotation is made into an order.')
            ->modalWidth(MaxWidth::TwoExtraLarge)
            ->form(LeadResource::leadFields())
            ->modalSubmitActionLabel('Create lead')
            ->action(function (array $data): void {
                $lead = Lead::query()->create($data + ['company_id' => CurrentCompany::id()]);
                $this->stashActive();
                $this->form['party'] = 'lead:'.$lead->id;
                $this->updatedForm($this->form['party'], 'party');
                $this->stashActive();
                Notification::make()->title('Lead '.$lead->name.' created and selected')->success()->send();
            });
    }

    protected function orderValidationRules(): array
    {
        $rules = parent::orderValidationRules();
        unset($rules['form.customer_id']);

        return array_merge($rules, [
            // a price list needs no customer or lead (user, 29 Oct 2026): the PDF is addressed to the company itself
            'form.party' => ['required_if:form.quote_type,'.Quote::TYPE_CUSTOMER, 'nullable', 'regex:/^(customer|lead):\d+$/'],
            'form.quote_date' => 'required|date',
            'form.quote_type' => 'required|in:'.implode(',', array_keys(Quote::TYPES)),
            // no salesperson and no DO number on a quotation (user, 21 Oct 2026)
            'form.salesperson_id' => 'nullable|exists:users,id',
            'form.contact_person_id' => 'nullable|exists:users,id',
            'pairs.*.customer_do_number' => 'nullable|string|max:100',
            // the extra charges of a pickup card (user, 30 Nov 2026; of a product before), optional
            'pairs.*.extra_charge' => 'nullable|numeric|min:0|max:9999999',
            'form.pickups' => 'array',
            'form.pickups.*.location_id' => 'nullable|exists:locations,id',
            'form.pickups.*.extra_charge' => 'nullable|numeric|min:0|max:9999999',
            'form.pickup_min_charge' => 'nullable|numeric|min:0|max:9999999',
            'form.construction_min_charge' => 'nullable|numeric|min:0|max:9999999',
            'form.drop_off_min_charge' => 'nullable|numeric|min:0|max:9999999',
            'form.drop_off_type_min.*' => 'nullable|numeric|min:0|max:9999999',
            'form.site_min_note.*' => 'nullable|boolean',
            'pairs.*.drop_off_min' => 'nullable|numeric|min:0|max:9999999',
            'pairs.*.per_piece_min' => 'nullable|numeric|min:0|max:9999999',
            // a quotation has no pickup date box: its rows keep the day they were made, which is in the past when the
            // quotation is edited or duplicated later - the order's "today or later" check failed unseen (user, 8 Dec 2026)
            'pairs.*.pickup_date' => 'nullable',
            // each product's drop-off location: its price list price, and its special price once accepted
            'pairs.*.to_location_id' => 'required|exists:locations,id',
            // the new product and the special price block of each row
            'pairs.*.items.*.product.sub_category' => 'nullable|string|max:100',
            'pairs.*.items.*.product.base_item' => 'nullable|string|max:150',
            'pairs.*.items.*.special.pickup_location' => 'nullable|string|max:150',
            ...array_fill_keys(array_map(fn (string $column) => 'pairs.*.items.*.product.'.$column, array_keys(UomResource::LIMITS)), 'nullable|numeric|min:0'),
            ...array_fill_keys(array_map(fn (string $column) => 'pairs.*.items.*.special.'.$column, ['pickup_min_charge', 'construction_min_charge', 'drop_off_min_charge']), 'nullable|numeric|min:0'),
            ...array_fill_keys(array_merge(...array_map(fn (string $l) => ["pairs.*.items.*.special.range_{$l}_from", "pairs.*.items.*.special.range_{$l}_to", "pairs.*.items.*.special.range_{$l}_price", "pairs.*.items.*.special.range_{$l}_fixed"], UomPriceRows::RANGES)), 'nullable|numeric|min:0'),
            // range A is the price offered: every row needs it (no unit price box on a quotation); after the
            // nullable rules above, which it replaces
            'pairs.*.items.*.special.range_a_from' => 'required|numeric|min:0',
            'pairs.*.items.*.special.range_a_price' => 'required|numeric|min:0',
        ]);
    }

    protected function orderValidationMessages(): array
    {
        return parent::orderValidationMessages() + [
            'form.party.required' => 'Select a customer or a lead (or create a new lead).',
            'pairs.*.to_location_id.required' => 'Select the drop-off location.',
            'form.pickups.*.extra_charge.numeric' => 'Enter the extra charges as an amount.',
            'pairs.*.items.*.item_name.required' => 'Select the product, or type the new product\'s name.',
            'form.party.required_if' => 'Select a customer or lead (a price list needs none).',
            'pairs.*.items.*.special.range_a_from.required' => 'Enter range A: the quantity from and its price.',
            'pairs.*.items.*.special.range_a_price.required' => 'Enter range A\'s price.',
        ];
    }

    /*
     * The special price block of a product row (user, 21 Oct 2026): a quotation is the customer's special price in
     * the making, so each row carries the price list template's columns for its category (the conditions, minimum
     * charges and quantity ranges A–E), filled from the product's default price row and changed here; "+ New …"
     * describes a product not in the price list yet (sub-category, item, size and weight limits). Accept by
     * customer saves the block as the customer's special price and adds the new product.
     */

    /** @return array<string, mixed> */
    protected function itemTemplate(): array
    {
        return parent::itemTemplate() + [
            'product' => array_fill_keys(array_merge(['sub_category', 'base_item'], array_keys(UomResource::LIMITS)), ''),
            'special' => UomPriceRows::blankRow(),
            // what the block was filled for ("uom:12|34|default", or "new"): it starts again when that changes
            'special_for' => null,
        ];
    }

    /** The price list columns a row's category uses, as on the product pages. */
    public function specialColumns(array $item): array
    {
        return UomResource::columnsFor($this->itemKind($item) ?: Uom::MEASUREMENT);
    }

    /*
     * Section 2 (client, 1 Dec 2026). The pickups are a list on top (form.pickups: location and optional extra
     * charges). Under them a card per drop-off location; in a card the products, each chosen first (type,
     * sub-category, size, L W H) and then priced by its own rows - one per drop-off type (Default, Hospital …):
     * quantity from / to, price, fixed charge, drop-off minimum ("Product A: Default is how much, Hospital is how
     * much"). The quotation is still kept as one row per product and drop-off type - what Accept by customer, the PDF
     * and the special prices read - so a row carries the card (pickup_group) and the product (product_group) it
     * belongs to. The page shows the card's drop-off location from its first row and a product's fields from that
     * product's first row; what is typed there is copied to the other rows (syncGroups). The price rows are what the
     * user types: choosing a product or a location does not replace them.
     */

    /** @return array<string, mixed> */
    protected function pairTemplate(): array
    {
        return array_merge(parent::pairTemplate(), [
            'pickup_group' => $this->nextGroup('pickup_group'),
            'product_group' => $this->nextGroup('product_group'),
            'extra_charge' => '',
        ]);
    }

    private function nextGroup(string $key): int
    {
        return 1 + (int) max([0, ...array_map(fn ($pair) => (int) ($pair[$key] ?? 0), array_values($this->pairs ?? []))]);
    }

    /**
     * The rows of a saved quotation with their card and product. A quotation saved before the cards has neither: its
     * rows with the same pickup location and extra charges make a card, and in it the rows of the same product, size
     * and drop-off location make a product with one drop-off type each.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int, mixed>  $saved  the rows as saved
     * @return list<array<string, mixed>>
     */
    protected function groupRows(array $rows, array $saved): array
    {
        $grouped = $saved !== [] && collect($saved)->every(fn ($pair) => is_array($pair) && filled($pair['pickup_group'] ?? null) && filled($pair['product_group'] ?? null));

        if ($grouped) {
            return array_values($rows);
        }

        // the products: rows of the same pickup location, product, size and drop-off location, one per drop-off type
        $products = [];
        $types = [];

        foreach ($rows as $n => $row) {
            $item = (array) ($row['items'][0] ?? []);
            $type = ($row['drop_off_type'] ?? '') ?: DropOffType::Default->value;
            $base = ($row['from_location_id'] ?? '').'|'.(is_numeric($row['extra_charge'] ?? null) ? (float) $row['extra_charge'] : '').'|'
                .implode('|', array_map(fn (string $k) => (string) ($item[$k] ?? ''), ['catalog_key', 'item_name', 'length', 'length_max', 'width', 'width_max', 'height', 'height_max', 'weight'])).'|'.($row['to_location_id'] ?? '');
            // the same product twice with the same drop-off type: two products
            $copy = 0;

            while (isset($types[$base.'#'.$copy][$type])) {
                $copy++;
            }

            $types[$base.'#'.$copy][$type] = true;
            $products[$base.'#'.$copy][] = $n;
            $rows[$n]['drop_off_type'] = $type;
        }

        // the cards: products of the same pickup location and extra charges quoted at the same price rows
        $cards = [];
        $ordered = [];
        $group = 0;

        foreach ($products as $indexes) {
            $group++;
            $first = $rows[$indexes[0]];
            $prices = array_map(fn (int $n) => [$rows[$n]['drop_off_type'], $this->rangeFields((array) ($rows[$n]['items'][0]['special'] ?? []))], $indexes);
            // a card per drop-off location (client, 1 Dec 2026; per pickup location before)
            $cardKey = (string) ($first['to_location_id'] ?? '');
            $cards[$cardKey] ??= count($cards) + 1;

            foreach ($indexes as $n) {
                $rows[$n]['pickup_group'] = $cards[$cardKey];
                $rows[$n]['product_group'] = $group;
                $ordered[$cards[$cardKey]][$group][] = $rows[$n];
            }
        }

        ksort($ordered);

        return array_merge([], ...array_map(fn (array $card) => array_merge([], ...array_values($card)), array_values($ordered)));
    }

    /**
     * The rows as the page shows them: each card with its first row and its products, each product with its first
     * row and the rows of its drop-off types.
     *
     * @param  array<int, array<string, mixed>>  $pairs
     * @return list<array{lead: int, products: list<array{lead: int, types: list<int>}>}>
     */
    public function quoteTree(array $pairs): array
    {
        $tree = [];

        foreach (array_values($pairs) as $index => $pair) {
            $pickup = 'p'.($pair['pickup_group'] ?? 0);
            $product = 'q'.($pair['product_group'] ?? $index);
            $tree[$pickup] ??= ['lead' => $index, 'products' => []];
            $tree[$pickup]['products'][$product] ??= ['lead' => $index, 'types' => []];
            $tree[$pickup]['products'][$product]['types'][] = $index;
        }

        return array_values(array_map(fn (array $card) => ['lead' => $card['lead'], 'products' => array_values($card['products'])], $tree));
    }

    /** The rows of the card / product a row belongs to. @return list<int> */
    private function groupRowIndexes(int $index, string $key): array
    {
        $group = $this->pairs[$index][$key] ?? null;

        return array_keys(array_filter($this->pairs, fn (array $pair) => ($pair[$key] ?? null) === $group));
    }

    /** The drop-off types a row may take: all but those of the other rows of its product. @return array<string, string> */
    public function dropOffTypesFor(array $pairs, int $index): array
    {
        $group = $pairs[$index]['product_group'] ?? null;
        $used = [];

        foreach ($pairs as $n => $pair) {
            if ($n !== $index && ($pair['product_group'] ?? null) === $group) {
                $used[] = ($pair['drop_off_type'] ?? '') ?: DropOffType::Default->value;
            }
        }

        return array_diff_key($this->dropOffTypeOptions(), array_flip($used));
    }

    /**
     * Drop-off location 'Others' with a place name (client, 18 Dec 2026: a price to one consignee's own place, e.g.
     * 'To <consignee> per pallet RM ...'): the place becomes an area (Master Data > Area, found by its name when it is
     * there already) and is the card's drop-off location. A consignee whose Area is that place takes its price on an order.
     */
    public function otherLocation(int $order, int $row, string $name): void
    {
        abort_if($this->viewOnly, 403);

        $name = mb_substr(trim((string) preg_replace('/\s+/', ' ', $name)), 0, 150);

        if ($name === '' || ! isset($this->orders[$order]['pairs'][$row])) {
            return;
        }

        $location = \App\Domains\MasterData\Models\Location::query()->withTrashed()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        if ($location?->trashed()) {
            $location->restore();
        }

        $location ??= \App\Domains\MasterData\Models\Location::query()->create(['name' => $name, 'type' => 'delivery', 'is_active' => true]);

        if (! $location->is_active) {
            $location->update(['is_active' => true]);
        }

        $this->orders[$order]['pairs'][$row]['to_location_id'] = (string) $location->id;
        $this->updatedOrders((string) $location->id, $order.'.pairs.'.$row.'.to_location_id');
    }

    /** The row's drop-off type before '+ New drop-off type' was chosen: it stays until the new type is added. */
    public string $typeBeforeNew = '';

    public function updatingOrders(mixed $value, string $key): void
    {
        if ($value === '__new' && preg_match('/^(\d+)\.pairs\.(\d+)\.drop_off_type$/', $key, $m)) {
            $this->typeBeforeNew = (string) ($this->orders[(int) $m[1]]['pairs'][(int) $m[2]]['drop_off_type'] ?? '');
        }

        parent::updatingOrders($value, $key);
    }

    /** The small window of '+ New drop-off type' (user, 17 Dec 2026): the type's name and its minimum charge. */
    public function newDropOffTypeAction(): Action
    {
        return Action::make('newDropOffType')
            ->modalHeading('New drop-off type')
            ->modalWidth(MaxWidth::Small)
            ->modalSubmitActionLabel('Add')
            ->form([
                \Filament\Forms\Components\TextInput::make('name')->label('Drop-off type')->placeholder('e.g. Jetty')->required()->maxLength(60)->autofocus(),
                \Filament\Forms\Components\TextInput::make('minimum_charge')->label('Minimum charge (RM)')->numeric()->minValue(0)->default(0)->prefix('RM'),
            ])
            ->action(function (array $data, array $arguments): void {
                $this->newDropOffType((int) ($arguments['order'] ?? 0), (int) ($arguments['row'] ?? -1), (string) $data['name'], $data['minimum_charge'] ?? null);
            });
    }

    /**
     * '+ New drop-off type' at the end of a Drop-off type list (user, 17 Dec 2026): its name and minimum charge. The
     * type is a row of Master Data > Drop-off Min Charges (found by its name when it is there already, switched on
     * again when it was off) and is the row's drop-off type.
     */
    public function newDropOffType(int $order, int $row, string $name, $minimum = null): void
    {
        abort_if($this->viewOnly, 403);

        $name = mb_substr(trim((string) preg_replace('/\s+/', ' ', $name)), 0, 60);

        if ($name === '' || ! isset($this->orders[$order]['pairs'][$row])) {
            return;
        }

        if (filled($minimum) && (! is_numeric($minimum) || (float) $minimum < 0)) {
            \Filament\Notifications\Notification::make()->danger()->title('The minimum charge must be a number, 0 or more.')->send();

            return;
        }

        $value = \App\Support\DropOffTypes::fromLabel($name) ?? \App\Support\DropOffTypes::valueForName($name);

        if ($value === '' || $value === DropOffType::Default->value) {
            $value = DropOffType::Default->value;
        } else {
            $type = \App\Domains\MasterData\Models\DropOffMinCharge::query()->where('drop_off_type', $value)->first();

            if (! $type) {
                \App\Domains\MasterData\Models\DropOffMinCharge::query()->create(['drop_off_type' => $value, 'name' => $name, 'minimum_charge' => filled($minimum) ? (float) $minimum : 0, 'is_active' => true]);
            } elseif (! $type->is_active) {
                $type->update(['is_active' => true] + (filled($minimum) ? ['minimum_charge' => (float) $minimum] : []));
            }
        }

        // the product has this type on another row already: this row takes the first type still free
        $pairs = $this->orders[$order]['pairs'];
        $free = $this->dropOffTypesFor($pairs, $row);

        if (! isset($free[$value])) {
            \Filament\Notifications\Notification::make()->warning()->title('This product already has a row for '.\App\Support\DropOffTypes::label($value).'.')->send();
            $value = (string) (array_key_first($free) ?? DropOffType::Default->value);
        }

        $this->orders[$order]['pairs'][$row]['drop_off_type'] = $value;
        $this->updatedOrders($value, $order.'.pairs.'.$row.'.drop_off_type');
    }

    /** "+ Add pickup location": another pickup of the quotation, with its own extra charges. */
    public function addPickup(): void
    {
        $this->form['pickups'][] = ['location_id' => '', 'extra_charge' => ''];
    }

    /** ✕ on a pickup (a quotation keeps at least one). */
    public function removePickup(int $index): void
    {
        if (isset($this->form['pickups'][$index]) && count($this->form['pickups']) > 1) {
            unset($this->form['pickups'][$index]);
            $this->pushPickup();
        }
    }

    /** "+ Add drop-off location": a new card with one empty product. */
    public function addDropOff(): void
    {
        $this->pairs[] = array_merge($this->pairTemplate(), ['to_location_id' => '']);
        $this->pushPickup();
    }

    /**
     * "Duplicate" on a drop-off card (user, 1 Dec 2026; it was on each product): the whole card again - every product
     * with its size, drop-off types and prices - for another drop-off location, asked for in a window. A location that
     * has a card already is not offered.
     */
    public function duplicateDropOffAction(): Action
    {
        return Action::make('duplicateDropOff')
            ->label('Duplicate')
            ->modalHeading('Duplicate this drop-off')
            ->modalDescription('Its products and prices are copied to a new drop-off card. Choose the drop-off location of the copy; the prices can be changed afterwards.')
            ->modalWidth(MaxWidth::Medium)
            ->modalSubmitActionLabel('Duplicate')
            ->form(fn (array $arguments) => [
                \Filament\Forms\Components\Select::make('to_location_id')
                    ->label('Duplicate to which drop-off location')
                    ->options(fn () => array_diff_key($this->locationOptions(), array_flip(array_map('strval', array_filter(array_column($this->orders[(int) ($arguments['order'] ?? 0)]['pairs'] ?? $this->pairs, 'to_location_id'))))))
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                abort_if($this->viewOnly, 403);
                $order = (int) ($arguments['order'] ?? 0);

                if (! isset($this->orders[$order])) {
                    return;
                }

                $this->switchToOrder($order);
                $this->duplicateDropOff((int) ($arguments['pair'] ?? -1), (string) $data['to_location_id']);
                $this->stashActive();
            });
    }

    /** The card of a row copied to another drop-off location: new card, its products and their price rows as they are. */
    public function duplicateDropOff(int $index, string $locationId): void
    {
        if (! isset($this->pairs[$index]) || $locationId === '') {
            return;
        }

        $rows = $this->groupRowIndexes($index, 'pickup_group');
        $card = $this->nextGroup('pickup_group');
        $next = $this->nextGroup('product_group');
        $products = [];
        $copies = [];

        foreach ($rows as $n) {
            $copy = $this->pairs[$n];
            unset($copy['record_id']);
            $products[$copy['product_group'] ?? $n] ??= $next++;
            $copy['pickup_group'] = $card;
            $copy['product_group'] = $products[$copy['product_group'] ?? $n];
            $copy['to_location_id'] = $locationId;
            $copy['items'] = array_map(fn (array $item) => array_merge($item, [
                'photos' => [], 'existing_photos' => [],
                // the prices are the copy's own: named for its location, so a later change does not refill them
                'special_for' => str_starts_with((string) ($item['catalog_key'] ?? ''), 'uom:')
                    ? $item['catalog_key'].'|'.$locationId.'|'.((($copy['drop_off_type'] ?? '') ?: DropOffType::Default->value))
                    : ($item['special_for'] ?? null),
            ]), array_values($copy['items'] ?? []));
            $copies[] = $copy;
        }

        array_push($this->pairs, ...$copies);
        $this->photoUploads = [];
        $this->pushPickup();
    }

    /** A field of a card's price row: a quantity range ("range_a_from" …) or the row's drop-off minimum. */
    private static function isRowField(string $key): bool
    {
        return str_starts_with($key, 'range_');
    }

    /** The filled fields of a price row: its quantity ranges and its drop-off minimum. @return array<string, mixed> */
    private function rangeFields(array $special): array
    {
        return array_filter($special, fn ($value, $key) => static::isRowField((string) $key) && filled($value), ARRAY_FILTER_USE_BOTH);
    }

    /** "+ Add product" in a card: an empty product for the card's drop-off location, with one price row to fill. */
    public function addQuoteProduct(int $index): void
    {
        if (! isset($this->pairs[$index])) {
            return;
        }

        // one empty price row (the Default drop-off type): a product has its own prices (client, 1 Dec 2026)
        $new = array_merge($this->pairTemplate(), array_intersect_key($this->pairs[$index], array_flip(['pickup_group', 'from_location_id', 'to_location_id'])), ['drop_off_type' => DropOffType::Default->value]);

        array_splice($this->pairs, max($this->groupRowIndexes($index, 'pickup_group')) + 1, 0, [$new]);
    }

    /** "+ Add drop-off type" on a product: another price row of that product, for a drop-off type it has not yet. */
    public function addDropOffType(int $index): void
    {
        if (! isset($this->pairs[$index])) {
            return;
        }

        $rows = $this->groupRowIndexes($index, 'product_group');
        $used = array_map(fn (int $n) => ($this->pairs[$n]['drop_off_type'] ?? '') ?: DropOffType::Default->value, $rows);
        $free = array_key_first(array_diff_key($this->dropOffTypeOptions(), array_flip($used)));

        if ($free === null) {
            return;
        }

        $new = $this->pairs[$rows[0]];
        unset($new['record_id']);
        $new['drop_off_type'] = (string) $free;
        $new['items'] = [array_merge($new['items'][0] ?? $this->itemTemplate(), [
            'special' => UomPriceRows::blankRow(), 'special_for' => null, 'ranges_shown' => 1,
            'manual_price' => '', 'price_edited' => false, 'photos' => [], 'existing_photos' => [],
        ])];

        array_splice($this->pairs, max($rows) + 1, 0, [$new]);
    }

    /**
     * "Duplicate" on a drop-off type's box (user, 2 Dec 2026): the same quantity rows and prices again for the next
     * drop-off type of the product - the quantities are mostly the same from type to type, so the user changes the
     * type and the prices only.
     */
    public function duplicateDropOffType(int $index): void
    {
        if (! isset($this->pairs[$index])) {
            return;
        }

        $rows = $this->groupRowIndexes($index, 'product_group');
        $used = array_map(fn (int $n) => ($this->pairs[$n]['drop_off_type'] ?? '') ?: DropOffType::Default->value, $rows);
        $free = array_key_first(array_diff_key($this->dropOffTypeOptions(), array_flip($used)));

        if ($free === null) {
            return;
        }

        $new = $this->pairs[$index];
        unset($new['record_id']);
        $new['drop_off_type'] = (string) $free;
        $item = $new['items'][0] ?? $this->itemTemplate();
        $special = (array) ($item['special'] ?? []);
        $shown = max(1, (int) ($item['ranges_shown'] ?? 1), count(UomPriceRows::ranges($special)));
        $new['items'] = [array_merge($item, [
            'special' => array_merge(UomPriceRows::blankRow(), $this->rangeFields($special)),
            // its prices are its own: named for its type, so nothing refills them from the price list
            'special_for' => str_starts_with((string) ($item['catalog_key'] ?? ''), 'uom:') && filled($new['to_location_id'] ?? null)
                ? $item['catalog_key'].'|'.$new['to_location_id'].'|'.$free
                : ($item['special_for'] ?? null),
            'ranges_shown' => $shown,
            'manual_price' => '', 'price_edited' => false, 'photos' => [], 'existing_photos' => [],
        ])];

        array_splice($this->pairs, max($rows) + 1, 0, [$new]);
    }

    /** ✕ on the last quantity row of a drop-off type's box: that row is emptied and closed (a box keeps one row). */
    public function removeRange(int $index): void
    {
        if (! isset($this->pairs[$index]['items'][0])) {
            return;
        }

        $item = &$this->pairs[$index]['items'][0];
        $special = (array) ($item['special'] ?? []);
        $last = 1;

        foreach (UomPriceRows::RANGES as $n => $letter) {
            if (filled($special["range_{$letter}_from"] ?? null) || filled($special["range_{$letter}_to"] ?? null) || filled($special["range_{$letter}_price"] ?? null)) {
                $last = $n + 1;
            }
        }

        $shown = min(count(UomPriceRows::RANGES), max($last, (int) ($item['ranges_shown'] ?? 1)));

        if ($shown <= 1) {
            return;
        }

        $letter = UomPriceRows::RANGES[$shown - 1];

        foreach (['from', 'to', 'price', 'fixed'] as $part) {
            $special["range_{$letter}_{$part}"] = '';
        }

        $item['special'] = $special;
        $item['ranges_shown'] = $shown - 1;
        $this->refreshItemPrice($index, 0);
    }

    /** ✕ on a price row: that drop-off type of the product (a product keeps at least one). */
    public function removeDropOffType(int $index): void
    {
        if (! isset($this->pairs[$index])) {
            return;
        }

        if (count($this->groupRowIndexes($index, 'product_group')) > 1) {
            $this->dropRows([$index]);
        }
    }

    /** ✕ on a product: all its drop-off types (the quotation keeps at least one product). */
    public function removeQuoteProduct(int $index): void
    {
        if (isset($this->pairs[$index])) {
            $this->dropRows($this->groupRowIndexes($index, 'product_group'));
        }
    }

    /** ✕ on a drop-off card: all its products. */
    public function removeDropOff(int $index): void
    {
        if (isset($this->pairs[$index])) {
            $this->dropRows($this->groupRowIndexes($index, 'pickup_group'));
        }
    }

    /** @param  list<int>  $indexes */
    private function dropRows(array $indexes): void
    {
        if (count($indexes) >= count($this->pairs)) {
            return;
        }

        $this->pairs = array_values(array_diff_key($this->pairs, array_flip($indexes)));
        $this->photoUploads = [];
    }

    /**
     * "Duplicate" on a product (user, 25 Nov 2026): the same product again right under it in its card - type, size,
     * drop-off location, drop-off types and their quantity ranges - for the user to change what differs.
     */
    public function duplicatePair(int $index): void
    {
        if (! isset($this->pairs[$index])) {
            return;
        }

        $rows = $this->groupRowIndexes($index, 'product_group');
        $group = $this->nextGroup('product_group');
        $copies = array_map(function (int $n) use ($group): array {
            $copy = $this->pairs[$n];
            unset($copy['record_id']);
            $copy['product_group'] = $group;
            $copy['items'] = array_map(fn (array $item) => array_merge($item, ['photos' => [], 'existing_photos' => []]), array_values($copy['items'] ?? []));

            return $copy;
        }, $rows);

        array_splice($this->pairs, max($rows) + 1, 0, $copies);
        $this->photoUploads = [];
    }

    /**
     * What is typed on a card (its drop-off location) or on a product (the product and its size) goes to the other
     * rows it stands for: the card's location to every row of the card, a product field to the product's row of each
     * drop-off type. A price row is its own.
     */
    protected function syncGroups(int $index, string $key): void
    {
        if (! isset($this->pairs[$index])) {
            return;
        }

        if (preg_match('/^\d+\.to_location_id$/', $key)) {
            foreach ($this->groupRowIndexes($index, 'pickup_group') as $n) {
                $this->pairs[$n]['to_location_id'] = $this->pairs[$index]['to_location_id'] ?? '';
                $now = $this->specialKey($n, 0);

                // the price list's minimum charges for the new destination (not shown); the price rows stay as typed
                if ($n !== $index && $now !== null && $now !== ($this->pairs[$n]['items'][0]['special_for'] ?? null)) {
                    $this->prefillKeepingRows($n);
                }
            }

            return;
        }

        if (! preg_match('/^\d+\.items\.0\.(?!special\.|ranges_shown)/', $key)) {
            return;
        }

        $own = ['special', 'special_for', 'ranges_shown', 'unit_price', 'tier', 'source', 'manual_price', 'price_edited'];
        $lead = $this->pairs[$index];

        foreach ($this->groupRowIndexes($index, 'product_group') as $n) {
            if ($n === $index) {
                continue;
            }

            $this->pairs[$n]['items'][0] = array_merge($lead['items'][0] ?? [], array_intersect_key($this->pairs[$n]['items'][0] ?? [], array_flip($own)));
            $now = $this->specialKey($n, 0);

            // the price list's minimum charges of the row's product, destination and drop-off type (not shown)
            if ($now !== null && $now !== ($this->pairs[$n]['items'][0]['special_for'] ?? null)) {
                $this->prefillKeepingRows($n);
            }
        }
    }

    /** A row takes the price list's minimum charges of its product and destination; its price rows stay as typed. */
    private function prefillKeepingRows(int $n): void
    {
        $typed = $this->rangeFields((array) ($this->pairs[$n]['items'][0]['special'] ?? []));
        $this->prefillSpecial($n, 0);
        $special = (array) ($this->pairs[$n]['items'][0]['special'] ?? []);
        $this->pairs[$n]['items'][0]['special'] = array_merge(UomPriceRows::blankRow(), array_filter($special, fn ($k) => ! static::isRowField((string) $k), ARRAY_FILTER_USE_KEY), $typed);
        $this->refreshItemPrice($n, 0);
    }

    /** Section 3, the additional charges: each product's pick-up minimum plus its Extra charges, by pickup point. @return list<array{label: string, amount: float, minimum: float, extra: float}> */
    /** The notes printed under the quotation PDF, shown in section 3. @return array<string, mixed> */
    public function quoteNotes(array $pairs, array $form): array
    {
        return \App\Support\QuoteExtraCharges::notes($pairs, $form, ($form['quote_type'] ?? null) === Quote::TYPE_PRICE_LIST);
    }

    public function extraChargeLines(array $pairs, ?array $pickups = null, mixed $pickupMinimum = null): array
    {
        return \App\Support\QuoteExtraCharges::lines($pairs, $pickups, $pickupMinimum);
    }

    /** Section 3, the result: the drop-off minimums keyed in on section 2's price rows. @return list<array{label: string, amount: float}> */
    public function dropOffMinimumLines(array $pairs): array
    {
        // only the Default rows (user, 10 Dec 2026): a drop-off type (Shopping Centre, Construction Site ...) is listed
        // once under the table, in general ("Minimum drop-off charge to shopping centre RM 60.00 per trip")
        return array_values(array_map(
            fn (array $line) => ['label' => $line['label'], 'amount' => $line['amount']],
            array_filter(\App\Support\QuoteExtraCharges::dropOffMinimums($pairs, true), fn (array $line) => $line['type'] === 'default'),
        ));
    }

    /** "+ Add range": the next quantity range of a row's special price block is shown (range A always is). */
    public function showRange(int $index, int $itemIndex = 0): void
    {
        $item = &$this->pairs[$index]['items'][$itemIndex];
        // one more than the rows on the page: those filled (also from the price list) and those opened before
        $filled = 1;

        foreach (UomPriceRows::RANGES as $n => $letter) {
            if (filled($item['special']["range_{$letter}_from"] ?? null) || filled($item['special']["range_{$letter}_to"] ?? null) || filled($item['special']["range_{$letter}_price"] ?? null)) {
                $filled = $n + 1;
            }
        }

        $item['ranges_shown'] = min(count(UomPriceRows::RANGES), max($filled, (int) ($item['ranges_shown'] ?? 1)) + 1);
    }

    public function inOrder(int $index, string $method, mixed ...$arguments): void
    {
        abort_if($this->viewOnly, 403);

        if (in_array($method, ['showRange', 'duplicatePair', 'addPickup', 'removePickup', 'addDropOff', 'removeDropOff', 'addQuoteProduct', 'addDropOffType', 'duplicateDropOffType', 'removeRange', 'removeDropOffType', 'removeQuoteProduct'], true) && isset($this->orders[$index])) {
            $this->switchToOrder($index);
            $this->{$method}(...array_map('intval', $arguments));
            $this->pushDropOffMinimum();
            $this->stashActive();

            return;
        }

        parent::inOrder($index, $method, ...$arguments);
    }

    /** "+ New …" chosen: a product not in the price list yet. */
    public function isNewProduct(array $item): bool
    {
        return ($item['catalog_key'] ?? '') === 'new';
    }

    /** The sub-categories of a category, offered when a new product is typed. @return list<string> */
    public function subCategoryOptions(string $kind): array
    {
        return Uom::query()->where('category', $kind)->whereNotNull('sub_category')->distinct()->orderBy('sub_category')->pluck('sub_category')->all();
    }

    /** A new product's name, built as on the product pages: the item and its limits ("Carton · L+W+H ≤ 149 cm"). */
    protected function newProductName(array $item): string
    {
        $product = (array) ($item['product'] ?? []);
        $base = trim((string) ($product['base_item'] ?? '')) ?: trim((string) ($product['sub_category'] ?? ''));

        if ($base === '') {
            return '';
        }

        if ($this->itemKind($item) === Uom::LORRY) {
            return $base;
        }

        $bands = [];

        foreach (array_keys(UomResource::LIMITS) as $column) {
            $bands[$column] = is_numeric($product[$column] ?? null) ? (float) $product[$column] : null;
        }

        return app(ClientPriceListImporter::class)->productName($base, $bands);
    }

    public function updatedPairs($value, string $key): void
    {
        abort_if($this->viewOnly, 403);

        // 'Others' on a drop-off location: nothing to price until its place name is added (otherLocation)
        if ($value === 'other' && preg_match('/^\d+\.to_location_id$/', $key)) {
            return;
        }

        // '+ New drop-off type': the row keeps its type, a small window asks for the new type (newDropOffTypeAction)
        if ($value === '__new' && preg_match('/^(\d+)\.drop_off_type$/', $key, $new)) {
            $this->pairs[(int) $new[1]]['drop_off_type'] = $this->typeBeforeNew ?: DropOffType::Default->value;
            $this->mountAction('newDropOffType', ['order' => $this->activeOrder, 'row' => (int) $new[1]]);

            return;
        }

        // the price rows are what the user typed: a change of product, destination or drop-off type (which starts a
        // row again from the price list) leaves their quantity ranges as they are
        $typed = preg_match('/^\d+\.items\.\d+\.special\./', $key) ? null : array_map(fn (array $pair) => $this->rangeFields((array) ($pair['items'][0]['special'] ?? [])), $this->pairs);

        $this->applyPairUpdate($value, $key);

        // the minimum of a drop-off location, typed in its card's box: every row of the card has it from now on
        if (preg_match('/^(\d+)\.drop_off_min$/', $key, $m) && isset($this->pairs[(int) $m[1]])) {
            foreach ($this->groupRowIndexes((int) $m[1], 'pickup_group') as $n) {
                $this->pairs[$n]['drop_off_min'] = is_numeric($value) ? (string) $value : '';
                unset($this->pairs[$n]['drop_off_min_mixed']);
            }
        }

        if ($typed !== null) {
            foreach ($typed as $n => $ranges) {
                if (isset($this->pairs[$n]['items'][0])) {
                    $special = (array) ($this->pairs[$n]['items'][0]['special'] ?? []);
                    $this->pairs[$n]['items'][0]['special'] = array_merge(UomPriceRows::blankRow(), array_filter($special, fn ($k) => ! static::isRowField((string) $k), ARRAY_FILTER_USE_KEY), $ranges);
                    $this->refreshItemPrice($n, 0);
                }
            }
        }

        $this->syncGroups((int) explode('.', $key, 2)[0], $key);

        $this->pushDropOffMinimum();
    }

    protected function applyPairUpdate($value, string $key): void
    {
        // the new product's fields name the row
        if (preg_match('/^(\d+)\.items\.(\d+)\.product\./', $key, $m)) {
            $item = &$this->pairs[(int) $m[1]]['items'][(int) $m[2]];

            if ($this->isNewProduct($item)) {
                $item['item_name'] = $this->newProductName($item);
                $this->refreshItemPrice((int) $m[1], (int) $m[2]);
            }

            return;
        }

        // the special price block changed: its ranges set the unit price
        if (preg_match('/^(\d+)\.items\.(\d+)\.special\./', $key, $m)) {
            $this->pairs[(int) $m[1]]['items'][(int) $m[2]]['price_edited'] = false;
            $this->refreshItemPrice((int) $m[1], (int) $m[2]);

            return;
        }

        // "+ New …": the row describes a product not in the price list yet
        if (preg_match('/^(\d+)\.items\.(\d+)\.(catalog_key|sub_category)$/', $key, $m) && in_array($value, ['new', '__new__'], true)) {
            $item = &$this->pairs[(int) $m[1]]['items'][(int) $m[2]];
            $item = array_merge($item, [
                'line_type' => 'uom', 'catalog_key' => 'new', 'uom' => '', 'no_band' => false, 'manual_price' => '', 'price_edited' => false,
                'sub_category' => $m[3] === 'sub_category' ? '__new__' : ($item['sub_category'] ?? ''),
                'special' => UomPriceRows::blankRow(),
                'special_for' => 'new',
                'ranges_shown' => 1,
            ]);

            // "+ New item" under a sub-category: the new product starts in that sub-category (user, 9 Dec 2026)
            if ($m[3] === 'catalog_key' && filled($item['sub_category'] ?? null) && $item['sub_category'] !== '__new__' && blank($item['product']['sub_category'] ?? null)) {
                $item['product'] = array_merge($this->itemTemplate()['product'], (array) ($item['product'] ?? []), ['sub_category' => (string) $item['sub_category']]);
            }

            $item['item_name'] = $this->newProductName($item);
            $this->refreshItemPrice((int) $m[1], (int) $m[2]);

            return;
        }

        // the rows whose product, destination or drop-off type this change may alter
        $index = (int) explode('.', $key, 2)[0];
        $itemIndexes = preg_match('/^\d+\.items\.(\d+)\./', $key, $m) ? [(int) $m[1]] : array_keys($this->pairs[$index]['items'] ?? []);

        parent::updatedPairs($value, $key);

        if (preg_match('/^(\d+)\.items\.(\d+)\.kind$/', $key, $m)) {
            // another type: the row starts again, its new product and special price too
            $item = &$this->pairs[(int) $m[1]]['items'][(int) $m[2]];
            $item['product'] = $this->itemTemplate()['product'];
            $item['special'] = UomPriceRows::blankRow();
            $item['special_for'] = null;

            // a type with one sub-category only (Chartered Lorry): it is chosen already (user, 25 Nov 2026)
            $subs = in_array($value, [Uom::ITEM, Uom::LORRY], true) ? $this->subCategoryOptions((string) $value) : [];

            if (count($subs) === 1) {
                $item['sub_category'] = (string) $subs[0];
            }

            return;
        }

        if (preg_match('/^(\d+)\.items\.(\d+)\.manual_price$/', $key, $m)) {
            // the unit price typed goes into the range that holds the quantity (what Accept would save)
            $item = &$this->pairs[(int) $m[1]]['items'][(int) $m[2]];

            if (is_numeric($item['manual_price'] ?? null)) {
                $item['special'] = UomPriceRows::withPrice($item['special'] ?? UomPriceRows::blankRow(), max(1.0, (float) ($item['quantity'] ?: 1)), round((float) $item['manual_price'], 2));
            }

            return;
        }

        // a block filled for another product, destination or drop-off type (special_for) starts again
        foreach ($itemIndexes as $i) {
            $now = $this->specialKey($index, $i);

            if ($now !== null && $now !== ($this->pairs[$index]['items'][$i]['special_for'] ?? null)) {
                $this->prefillSpecial($index, $i);
            }
        }
    }

    /** "uom:12|34|default": the product, destination and drop-off type a row's special price is for (null until all are set). */
    private function specialKey(int $index, int $itemIndex): ?string
    {
        $pair = $this->pairs[$index] ?? null;
        $item = $pair['items'][$itemIndex] ?? null;

        if (! $item || ! str_starts_with((string) ($item['catalog_key'] ?? ''), 'uom:') || blank($pair['to_location_id'] ?? null)) {
            return null;
        }

        return $item['catalog_key'].'|'.$pair['to_location_id'].'|'.(($pair['drop_off_type'] ?? '') ?: DropOffType::Default->value);
    }

    /** The special price block starts as the product's default price row for the destination and drop-off type. */
    protected function prefillSpecial(int $index, int $itemIndex): void
    {
        $pair = &$this->pairs[$index];
        $item = &$pair['items'][$itemIndex];
        $date = (string) (($this->form['quote_date'] ?? '') ?: today()->toDateString());
        $row = UomPriceRows::defaultRow(
            (int) (explode(':', (string) $item['catalog_key'], 2)[1] ?? 0),
            (int) $pair['to_location_id'],
            ($pair['drop_off_type'] ?? '') ?: DropOffType::Default->value,
            CurrentCompany::branch()?->id,
            $date,
        );

        // no dates on the page: the special price is effective from the day the customer accepts (AcceptQuote)
        $item['special'] = array_merge(UomPriceRows::blankRow(), array_intersect_key($row ?? [], UomPriceRows::blankRow()), ['effective_from' => null, 'expires_on' => null]);
        $item['special_for'] = $this->specialKey($index, $itemIndex);
        $item['ranges_shown'] = 1;
        $item['price_edited'] = false;
        $this->refreshItemPrice($index, $itemIndex);
    }

    /** The unit price of a row with quantity ranges is the price of the range that holds its quantity. */
    protected function refreshItemPrice(int $index, int $itemIndex): void
    {
        parent::refreshItemPrice($index, $itemIndex);

        $item = &$this->pairs[$index]['items'][$itemIndex];
        $quantity = max(1.0, (float) ($item['quantity'] ?: 1));

        foreach (UomPriceRows::ranges($item['special'] ?? []) as [$from, $to, $price, $fixed]) {
            if ($from <= $quantity + 0.0001 && ($to === null || $quantity <= $to + 0.0001)) {
                // a fixed amount on top ("(250+4.0X)", user 29 Oct 2026): spread over the quantity
                $item['unit_price'] = round($price + ($fixed ?? 0) / $quantity, 2);
                $item['source'] = 'quote_range';
                $item['tier'] = 'Qty '.rtrim(rtrim(number_format($from, 2, '.', ''), '0'), '.').($to === null ? '+' : '–'.rtrim(rtrim(number_format($to, 2, '.', ''), '0'), '.'));
                $this->fillPriceBox($item);

                return;
            }
        }
    }

    /** Saves the quotation (Pending confirmation) and goes back to the quotation list. */
    public function save(): void
    {
        abort_if($this->viewOnly, 403);

        // the Postcode, City and State boxes go into the billing address kept on the quotation (client, 23 Dec 2026)
        $this->mergePostcodeState();
        $this->stashActive();
        $this->resetErrorBag();
        $this->errorOrder = null;
        $this->pushPickup();
        $this->validateWorkingOrder();

        $branch = CurrentCompany::branch();

        if (! $branch) {
            Notification::make()->title('Select a company first')->danger()->send();

            return;
        }

        try {
            $quote = DB::transaction(function () use ($branch) {
                $quote = $this->quoteId ? Quote::query()->lockForUpdate()->findOrFail($this->quoteId) : null;

                if ($quote && ! $quote->isPending()) {
                    throw new InvalidArgumentException('Quotation '.$quote->number.' is already an order.');
                }

                // what was saved before, to record what this save changes (the History window)
                $before = $quote ? \App\Support\QuoteChangeLog::snapshot($quote) : null;

                // numbered when first saved, from its customer and month (Quote::booted); an edited quotation always
                // keeps its number, whatever is changed on it (user, 16 Nov 2026)
                $quote ??= new Quote([
                    'status' => Quote::PENDING,
                    'created_by' => auth()->id(),
                ]);

                [$type, $id] = filled($this->form['party'] ?? null) ? explode(':', (string) $this->form['party'], 2) : [null, null];

                $quote->fill([
                    'company_id' => CurrentCompany::id(),
                    'branch_id' => $branch->id,
                    'customer_id' => $type === 'customer' ? (int) $id : null,
                    'lead_id' => $type === 'lead' ? (int) $id : null,
                    'quote_date' => $this->form['quote_date'],
                    'type' => $this->form['quote_type'] ?? Quote::TYPE_CUSTOMER,
                    'form' => [
                        'customer_address' => trim((string) ($this->form['customer_address'] ?? '')),
                        'customer_pic_name' => trim((string) ($this->form['customer_pic_name'] ?? '')),
                        'customer_pic_phone' => trim((string) ($this->form['customer_pic_phone'] ?? '')),
                        'salesperson_id' => $this->form['salesperson_id'] ?: null,
                        'contact_person_id' => $this->form['contact_person_id'] ?: null,
                        'order_type' => $this->form['order_type'] ?? null,
                        'pickups' => array_values((array) ($this->form['pickups'] ?? [])),
                        'pickup_min_charge' => is_numeric($this->form['pickup_min_charge'] ?? null) ? (string) $this->form['pickup_min_charge'] : '',
                        'construction_min_charge' => is_numeric($this->form['construction_min_charge'] ?? null) ? (string) $this->form['construction_min_charge'] : '',
                        // each drop-off location has its own minimum, on its rows ('drop_off_min', client 6 Dec 2026)
                        'drop_off_min_charge' => '',
                        // the site minimums of section 3, only of the types still in section 2 (user, 8 Dec 2026)
                        'drop_off_type_min' => $this->dropOffTypeMinimums(),
                        // the site minimum lines to print: the ticked types still in section 2
                        'site_min_note' => array_map(fn () => true, array_filter(array_intersect_key((array) ($this->form['site_min_note'] ?? []), $this->dropOffMinimumTypes($this->pairs) + ($this->usesConstructionSite($this->pairs) ? ['construction' => 1] : [])))),
                    ],
                    'pairs' => $this->quotePairs(),
                    'total_amount' => $this->pairTotals()['total'],
                ])->save();

                if ($before !== null) {
                    \App\Support\QuoteChangeLog::record($quote->fresh(), $before, auth()->id());
                }

                return $quote;
            });
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title('Quotation '.$quote->number.' '.($this->quoteId ? 'saved' : 'created'))
            ->body(($quote->partyName() ?? '').' · RM '.number_format((float) $quote->total_amount, 2).' · Pending confirmation')
            ->success()
            ->send();

        $this->redirect(QuoteResource::getUrl('index'), navigate: false);
    }

    /** The blocks as kept on the quotation (no picked files). @return list<array<string, mixed>> */
    protected function quotePairs(): array
    {
        $this->pushDropOffMinimum();

        return array_map(function (array $pair): array {
            unset($pair['pickup_restore'], $pair['pickup_from_location_id'], $pair['drop_off_min_mixed']);
            $pair['items'] = array_map(function (array $item): array {
                $item['photos'] = [];
                $item['existing_photos'] = [];

                return array_filter($item, fn ($value) => ! $value instanceof TemporaryUploadedFile);
            }, array_values($pair['items'] ?? []));

            return $pair;
        }, array_values($this->pairs));
    }
}
