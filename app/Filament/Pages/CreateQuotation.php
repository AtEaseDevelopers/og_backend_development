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
                    'drop_off_type' => \App\Enums\DropOffType::tryFrom((string) ($pair['drop_off_type'] ?? ''))?->getLabel() ?? \App\Enums\DropOffType::Default->getLabel(),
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
                'Billing address' => trim((string) ($form['customer_address'] ?? '')) ?: $quote->customer?->address,
                'PIC name' => trim((string) ($form['customer_pic_name'] ?? '')) ?: null,
                'Contact number' => trim((string) ($form['customer_pic_phone'] ?? '')) ?: null,
                'Contact person' => $contact ?? $quote->creator?->name,
                'Created by' => $quote->creator?->name,
                'Accepted' => trim(($quote->accepted_by ? 'by '.$quote->accepted_by : '').($quote->accepted_at ? ' · '.$quote->accepted_at->format('d/m/Y') : '')) ?: null,
            ]),
            'products' => $products,
            'extra' => \App\Support\QuoteExtraCharges::lines((array) $quote->pairs),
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

            $this->pairs = $rows;
            $this->orders = [$this->snapshotActive()];

            return;
        }

        $customerId = (int) request()->query('from_customer', 0);

        if ($customerId > 0) {
            $this->prefillFromSpecialPrices($customerId);
        }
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
            'customer_address' => trim((string) $customer->address),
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
            $pickup = filled($price['pickup_location'] ?? null) ? ($locations[mb_strtolower(trim((string) $price['pickup_location']))] ?? null) : null;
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
            $this->pairs = $rows;
        }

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
        ];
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

        if ($key === 'party') {
            parent::updatingForm(str_starts_with((string) $value, 'customer:') ? substr((string) $value, 9) : '', 'customer_id');

            return;
        }

        parent::updatingForm($value, $key);
    }

    /** Picking a customer fills section 1 as on Create order; picking a lead fills it with the lead's details. */
    public function updatedForm($value, string $key): void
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
            // the extra charges of a product, on top of its pick-up minimum (user, 25 Nov 2026)
            'pairs.*.extra_charge' => 'nullable|numeric|min:0|max:9999999',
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

    /**
     * "Duplicate" on a product (user, 25 Nov 2026): the same product again right under it - type, size, locations,
     * minimums, extra charges and quantity ranges - for the user to change what differs.
     */
    public function duplicatePair(int $index): void
    {
        if (! isset($this->pairs[$index])) {
            return;
        }

        $copy = $this->pairs[$index];
        unset($copy['record_id']);
        $copy['items'] = array_map(fn (array $item) => array_merge($item, ['photos' => [], 'existing_photos' => []]), array_values($copy['items'] ?? []));

        array_splice($this->pairs, $index + 1, 0, [$copy]);
        $this->photoUploads = [];
    }

    /** Section 3, the additional charges: each product's pick-up minimum plus its Extra charges, by pickup point. @return list<array{label: string, amount: float, minimum: float, extra: float}> */
    public function extraChargeLines(array $pairs): array
    {
        return \App\Support\QuoteExtraCharges::lines($pairs);
    }

    /** "+ Add range": the next quantity range of a row's special price block is shown (range A always is). */
    public function showRange(int $index, int $itemIndex = 0): void
    {
        $item = &$this->pairs[$index]['items'][$itemIndex];
        $item['ranges_shown'] = min(count(UomPriceRows::RANGES), (int) ($item['ranges_shown'] ?? 1) + 1);
    }

    public function inOrder(int $index, string $method, mixed ...$arguments): void
    {
        abort_if($this->viewOnly, 403);

        if (in_array($method, ['showRange', 'duplicatePair'], true) && isset($this->orders[$index])) {
            $this->switchToOrder($index);
            $this->{$method}(...array_map('intval', $arguments));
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

        $this->stashActive();
        $this->resetErrorBag();
        $this->errorOrder = null;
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
        return array_map(function (array $pair): array {
            unset($pair['pickup_restore'], $pair['pickup_from_location_id']);
            $pair['items'] = array_map(function (array $item): array {
                $item['photos'] = [];
                $item['existing_photos'] = [];

                return array_filter($item, fn ($value) => ! $value instanceof TemporaryUploadedFile);
            }, array_values($pair['items'] ?? []));

            return $pair;
        }, array_values($this->pairs));
    }
}
