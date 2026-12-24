<?php

namespace App\Http\Controllers\Admin;

use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Location;
use App\Domains\Quotation\Models\Quote;
use App\Models\User;
use App\Enums\ServiceType;
use App\Support\CurrentCompany;
use App\Support\OrderMinimumCharge;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Symfony\Component\HttpFoundation\Response;

/**
 * The PDF of a quotation of Operations → Quotation, in the client's quotation format (user, 26 Oct 2026: as their
 * "Quotation of Transportation Charges"): letterhead, Ref No. / Page No. / QUOTATION, the customer with date and
 * issued by, then the rates in a typewriter style — ITEM and a column per destination, each product a heading with a
 * line per quantity range (RM 14-00), the chartered lorries their own block — the minimum charges and the notes.
 */
class QuotePdfController
{
    public function __invoke(string $tenant, int|string $quote): Response
    {
        abort_unless(Filament::auth()->user(), 403);

        $record = Quote::query()->with(['customer', 'lead', 'branch'])->findOrFail($quote);
        $companyId = CurrentCompany::id();
        abort_if($companyId && (int) $record->company_id !== (int) $companyId, 404);

        // a number with slashes (QKL/3000-A001/2611) is not a file name: the download failed with an error page
        return $this->build($record)->stream(str_replace('/', '-', (string) $record->number).'.pdf');
    }

    /**
     * A customer's special prices as the PDF, shown in the browser (user, 6 Dec 2026: 'View special price' on the
     * Quotation page opens the PDF itself - no need to go to the customer and press Export special price (PDF)).
     * The same document as that export, not saved as a file.
     */
    public function specialPrice(string $tenant, int|string $customer): Response
    {
        abort_unless(Filament::auth()->user(), 403);

        $record = \App\Domains\MasterData\Models\Customer::query()->findOrFail($customer);
        $companyId = CurrentCompany::id();
        abort_if($companyId && (int) $record->company_id !== (int) $companyId, 404);

        $name = preg_replace('/\.xlsx$/', '.pdf', \App\Support\SpecialPriceExport::filename($record));

        return $this->build(\App\Support\SpecialPriceExport::asQuote($record), 'SPECIAL PRICE')->stream($name);
    }

    /**
     * A customer's special prices laid out as the quotation PDF lays them out (client, 8 Dec 2026: the Special price
     * tab of the customer page must follow the quotation): ITEM and a column per location, each product a heading
     * with a line per quantity range, the chartered lorries their own block, then the additional charges and the
     * minimum charge notes. The same data the special price PDF prints.
     *
     * @return array{tables: array<string, mixed>, minimums: list<string>, extraCharges: list<string>}
     */
    public function specialPriceLayout(\App\Domains\MasterData\Models\Customer $customer): array
    {
        $quote = \App\Support\SpecialPriceExport::asQuote($customer);

        return [
            'tables' => $this->rateTables($quote),
            'minimums' => [...$this->minimumNotes($quote, $this->blocks($quote)), ...\App\Support\QuoteExtraCharges::dropOffNotes((array) $quote->pairs)],
            'extraCharges' => array_map(fn (array $line) => $line['label'].' ADD(+)  '.$this->rm($line['amount']).' PER SERVICE', \App\Support\QuoteExtraCharges::lines((array) $quote->pairs, null, null)),
        ];
    }

    /**
     * The quotation document of a quotation - a saved one, or one made up from a customer's special prices (the
     * customer page's Export special price (PDF), user 30 Nov 2026: the same layout as a quotation). $title is the
     * word under the letterhead (QUOTATION).
     */
    public function build(Quote $record, string $title = 'QUOTATION'): \Barryvdh\DomPDF\PDF
    {
        $form = (array) $record->form;
        $customer = $record->customer;
        $lead = $record->lead;
        $company = ($record->company_id ? Company::query()->find($record->company_id) : null) ?? $record->branch?->defaultCompany();
        // no customer or lead (a price list): addressed to the company itself, as the client's sample
        $own = ! $customer && ! $lead;

        $pdf = Pdf::loadView('pdf.quote', [
            'quote' => $record,
            'title' => $title,
            'company' => $company,
            'salesperson' => filled($form['salesperson_id'] ?? null) ? User::query()->find($form['salesperson_id']) : null,
            // the contact person named at the foot (client, 6 Nov 2026): the chosen staff, else who created it
            'contact' => (filled($form['contact_person_id'] ?? null) ? User::query()->find($form['contact_person_id']) : null) ?? $record->creator,
            'party' => [
                'name' => $customer?->company_name ?? $lead?->name ?? ($own ? ($company?->name ?? $record->branch?->company_name) : null) ?? '—',
                'address' => filled($form['customer_address'] ?? null) ? $form['customer_address'] : (($customer?->fullAddress() ?: null) ?? $lead?->billing_address ?? $lead?->address ?? ($own ? ($company?->address ?? $record->branch?->address) : null)),
                'email' => $customer?->email ?? $lead?->email ?? ($own ? ($company?->email ?? $record->branch?->email) : null),
                'phone' => filled($form['customer_pic_phone'] ?? null) ? $form['customer_pic_phone'] : ($customer?->phone ?? $lead?->contact ?? ($own ? ($company?->phone ?? $record->branch?->phone) : null)),
                'code' => $customer?->code,
                'reg_no' => $customer?->brn ?? ($own ? ($company?->brn ?? $record->branch?->company_no) : null),
                'attention' => filled($form['customer_pic_name'] ?? null) ? $form['customer_pic_name'] : ($customer?->attention ?? $lead?->pic_name),
                'credit_term_days' => $customer?->credit_term_days,
            ],
            'blocks' => $blocks = $this->blocks($record),
            'tables' => $this->rateTables($record),
            // the drop-off minimums are lines here too (client, 9 Dec 2026), not a row under every product
            // the notes in the client's order (client via user, 10 Dec 2026): the pick-up minimum, then a pickup point
            // that costs more as "Minimum charges per pick up RM 350.00 - RAWANG" (it was the bold line "PICK UP POINT
            // RAWANG ADD(+) RM 350.00 PER SERVICE"), then the drop-off type minimums, then the drop-off locations'
            'minimums' => (function () use ($record, $blocks): array {
                $notes = $this->minimumNotes($record, $blocks);
                $pickups = array_values(array_filter(
                    \App\Support\QuoteExtraCharges::lines((array) $record->pairs, ((array) $record->form)['pickups'] ?? null, ((array) $record->form)['pickup_min_charge'] ?? null),
                    fn (array $line) => (float) ($line['extra'] ?? 0) > 0,
                ));

                return [
                    ...array_slice($notes, 0, 1),
                    ...array_map(fn (array $line) => 'Minimum charges per pick up '.$this->rm($line['amount']).' - '.trim(preg_replace('/^PICK UP POINT /', '', (string) $line['label'])), $pickups),
                    ...array_slice($notes, 1),
                    ...\App\Support\QuoteExtraCharges::dropOffNotes((array) $record->pairs),
                ];
            })(),
            'extraCharges' => [],
        ])->setPaper('a4');

        return \App\Support\PdfPageNumbers::stamp($pdf, capitals: true); // Page X of Y bottom right (client, 5 Nov 2026)
    }

    /**
     * Each consignor & consignee block: its destination, products (qty, quoted price, amount) and minimum charge top-up.
     *
     * @return list<array{destination: string, consignee: ?string, lines: list<array{item: string, uom: ?string, qty: float, price: ?float, amount: ?float}>, minimum: ?array, total: float}>
     */
    private function blocks(Quote $quote): array
    {
        $locations = Location::query()->whereIn('id', collect($quote->pairs)->pluck('to_location_id')->filter()->all())->pluck('name', 'id');
        $blocks = [];

        foreach (array_values((array) $quote->pairs) as $pair) {
            $lines = [];

            foreach ($pair['items'] ?? [] as $item) {
                if (blank($item['item_name'] ?? null)) {
                    continue;
                }

                $qty = max(0.01, (float) (($item['quantity'] ?? 1) ?: 1));
                $price = is_numeric($item['manual_price'] ?? null)
                    ? round((float) $item['manual_price'], 2)
                    : (($item['unit_price'] ?? null) !== null ? round((float) $item['unit_price'], 2) : null);

                $lines[] = [
                    'item' => (string) $item['item_name'],
                    'uom' => filled($item['uom'] ?? null) ? (string) $item['uom'] : null,
                    'qty' => $qty,
                    'price' => $price,
                    'amount' => $price !== null ? round($price * $qty, 2) : null,
                ];
            }

            $location = $locations[$pair['to_location_id'] ?? 0] ?? null;
            // the price list's minimum charge (as on Create quotation): with a pickup location the pick-up minimum applies
            $minimum = $location && $lines !== [] ? app(OrderMinimumCharge::class)->forDestination(
                null,
                $location,
                ($pair['drop_off_type'] ?? '') ?: null,
                filled($pair['from_location_id'] ?? null) ? ServiceType::Pickup->value : ServiceType::Store->value,
                array_map(fn (array $line) => ['item_name' => $line['item'], 'quantity' => $line['qty'], 'line_total' => (float) ($line['amount'] ?? 0), 'priced' => $line['price'] !== null], $lines),
            ) : null;
            $minimum = $minimum && (float) ($minimum['top_up'] ?? 0) > 0 ? $minimum : null;

            $blocks[] = [
                'destination' => $location ?? '—',
                'consignee' => filled($pair['from_location_id'] ?? null) && ($from = Location::query()->whereKey($pair['from_location_id'])->value('name'))
                    ? 'from '.$from
                    : (filled($pair['consignee_name'] ?? null) ? (string) $pair['consignee_name'] : null),
                'lines' => $lines,
                'minimum' => $minimum,
                'total' => round(collect($lines)->sum(fn (array $line) => (float) ($line['amount'] ?? 0)) + (float) ($minimum['top_up'] ?? 0), 2),
            ];
        }

        return $blocks;
    }

    /**
     * The quotation body as the client's quotations (user, 29 Oct 2026: their two samples): ITEM then a column per
     * destination; each product a heading with a line per quantity range ("2 - 9 CTN   RM 11-00   RM 12-00"), a
     * product with one price a single line; the chartered lorries their own block (CHARTED LORRY). Four destination
     * columns per table.
     *
     * @return array{columns: list<string>, groups: list<array{name: string, rows: list<array{label: string, prices: array<string, ?string>}>}>, lorry: ?array{columns: list<string>, rows: list<array{label: string, prices: array<string, ?string>}>}}
     */
    private function rateTables(Quote $quote): array
    {
        // destinations with the same quotation column label print as one column (user, 29 Oct 2026: "S'BAN / MELAKA")
        $locations = Location::query()->withTrashed()->whereIn('id', collect($quote->pairs)->pluck('to_location_id')->filter()->all())->get(['id', 'name', 'quote_column'])
            ->mapWithKeys(fn (Location $l) => [$l->id => strtoupper(trim((string) ($l->quote_column ?: $l->name)))]);
        $uoms = \App\Domains\MasterData\Models\Uom::query()->withoutGlobalScopes()
            ->whereIn('id', collect($quote->pairs)->flatMap(fn ($pair) => collect($pair['items'] ?? [])->pluck('catalog_key'))
                ->map(fn ($key) => (int) (explode(':', (string) $key, 2)[1] ?? 0))->filter()->all())
            ->get(['id', 'name', 'category', 'sub_category', 'min_charge_per_piece'])->keyBy('id');
        $columns = [];
        $groups = [];
        $lorry = [];
        foreach ((array) $quote->pairs as $pair) {
            $destination = strtoupper((string) ($locations[$pair['to_location_id'] ?? 0] ?? '-'));
            $dropOff = (string) (($pair['drop_off_type'] ?? '') ?: 'default');
            $dropLabel = $dropOff !== 'default' ? strtoupper((string) (\App\Support\DropOffTypes::label($dropOff))) : null;

            // a Construction Site row is not a block of the table (client, 17 Dec 2026): its minimum prints at the bottom,
            // as the pick-up minimum does. The row and its prices stay on the quotation and are used on an order.
            if ($dropOff === 'construction') {
                continue;
            }

            $columns[$destination] = true;

            foreach ($pair['items'] ?? [] as $item) {
                // Courier (the quotation's font) has no ≤ or –: written as the original does (< and -)
                $name = strtoupper(strtr(trim((string) ($item['item_name'] ?? '')), ['≤' => '<', '≥' => '>', '–' => '-', '—' => '-', '·' => '-']));

                if ($name === '') {
                    continue;
                }

                $uom = $uoms[(int) (explode(':', (string) ($item['catalog_key'] ?? ''), 2)[1] ?? 0)] ?? null;
                $ranges = \App\Support\UomPriceRows::ranges((array) ($item['special'] ?? []));

                if ($ranges === []) {
                    $price = is_numeric($item['manual_price'] ?? null) ? (float) $item['manual_price'] : (is_numeric($item['unit_price'] ?? null) ? (float) $item['unit_price'] : null);
                    $ranges = [[1.0, null, $price]];
                }

                // chartered lorries: their own block, a line per lorry
                if ($uom?->category === \App\Domains\MasterData\Models\Uom::LORRY) {
                    // a drop-off type other than Default has its own line (user, 30 Nov 2026: a product is quoted for
                    // several drop-off types), named as the products are: "10 FT LORRY (HOSPITAL)"
                    $lorry[$name.($dropLabel ? ' ('.$dropLabel.')' : '')][$destination][] = [$ranges[0][2], $ranges[0][3] ?? null];

                    continue;
                }

                $label = $name.($dropLabel ? ' ('.$dropLabel.')' : '');
                $unit = $uom?->category === \App\Domains\MasterData\Models\Uom::MEASUREMENT ? $this->unitAbbreviation((string) $uom->sub_category) : null;

                // a product with one price is also a heading with its line under it ("1 CTN & ABOVE"), as a product
                // with several quantity ranges (user, 9 Dec 2026; one line before)
                foreach ($ranges as $range) {
                    $groups[$label][$this->quantityLabel(max(1.0, (float) $range[0]), $range[1], $unit)][$destination][] = [$range[2], $range[3] ?? null];
                }

                // a product whose minimum is per piece (a cable drum): the least one piece costs, a line under its
                // prices - "MINIMUM CHARGE PER DRUM  RM 70.00" (client, 21 Dec 2026)
                $perPiece = ((array) ($item['special'] ?? []))['drop_off_min_charge'] ?? null;

                if ($uom?->min_charge_per_piece && is_numeric($perPiece) && (float) $perPiece > 0) {
                    $groups[$label]['MINIMUM CHARGE PER '.(str_contains($name, 'DRUM') ? 'DRUM' : 'PIECE')][$destination][] = [(float) $perPiece, null];
                }

                // the product's drop-off minimum is a line under the tables (client, 9 Dec 2026; a row under the
                // product from 30 Oct 2026): QuoteExtraCharges::dropOffNotes
            }
        }

        $columns = array_keys($columns);
        // a column's cell: the price (or formula) of its destinations; different prices in one column are both printed
        $cell = fn (array $entries) => collect($entries)
            ->map(fn (array $e) => $e[0] === null ? null : ($e[1] !== null ? $this->formula((float) $e[1], (float) $e[0]) : $this->rm((float) $e[0], 4)))
            ->filter()->unique()->implode("
") ?: null; // one line per different price (merged columns)
        $rows = fn (array $prices, array $columns) => array_combine($columns, array_map(fn (string $column) => isset($prices[$column]) ? $cell($prices[$column]) : null, $columns));
        // each table lists only the destinations it has a price for (user, 29 Oct 2026: no empty columns)
        $used = fn (array $table) => array_values(array_filter($columns, fn (string $column) => collect($table)->contains(fn (array $lines) => collect($lines)->contains(fn ($prices) => isset($prices[$column])))));
        $productColumns = $used($groups);
        $lorryColumns = $used(['lorry' => $lorry]);

        return [
            'columns' => $productColumns,
            'groups' => array_map(
                fn (string $name, array $lines) => ['name' => $name, 'rows' => array_map(fn (string $label, array $prices) => ['label' => $label, 'prices' => $rows($prices, $productColumns)], array_keys($lines), array_values($lines))],
                array_keys($groups),
                array_values($groups),
            ),
            'lorry' => $lorry === [] ? null : [
                'columns' => $lorryColumns,
                'rows' => array_map(fn (string $label, array $prices) => ['label' => $label, 'prices' => $rows($prices, $lorryColumns)], array_keys($lorry), array_values($lorry)),
            ],
        ];
    }

    /** "(250+4.0X)": a fixed charge plus a rate per unit, as the client's quotation writes it. */
    private function formula(float $fixed, float $rate): string
    {
        $num = fn (float $v, int $min) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . (str_contains(rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.'), '.') || $min === 0 ? '' : '.0');

        return '('.$num($fixed, 0).'+'.$num($rate, 1).'X)';
    }

    /** The unit as the client writes it: CTN, PALLET, DRUM, BAG … */
    private function unitAbbreviation(string $subCategory): string
    {
        $unit = strtoupper(trim($subCategory));

        return ['CARTON' => 'CTN', 'CARTONS' => 'CTN'][$unit] ?? ($unit !== '' ? $unit : 'UNIT');
    }

    /** The quantity line, as the client writes it: "1 CTN", "2 - 9 CTN", "20 CTN & ABOVE", "1 - 9 UNITS", "10 & ABOVE". */
    private function quantityLabel(float $from, ?float $to, ?string $unit): string
    {
        $unit ??= 'UNIT';
        $plural = $unit === 'UNIT' ? 'UNITS' : $unit;

        return match (true) {
            $to === null => $this->qty($from).' '.($from == 1 ? $unit : $plural).' & ABOVE',
            $to === $from => $this->qty($from).' '.($from == 1 ? $unit : $plural),
            default => $this->qty($from).' - '.$this->qty($to).' '.$plural,
        };
    }

    /**
     * The minimum charge lines under the tables (as "* Minimum charge Door To Door Service is RM 250.00 per trip"): the
     * pick-up and construction-site minimums of the whole quotation — the quoted rows' when they carry one, else the
     * standard RM 250 / RM 80 (client, 30 Oct 2026). The drop-off minimums follow them (QuoteExtraCharges::dropOffNotes).
     *
     * @return list<string>
     */
    private function minimumNotes(Quote $quote, array $blocks): array
    {
        $notes = [];
        $customerType = ! $quote->isPriceList();

        foreach ((array) $quote->pairs as $pair) {
            foreach ($pair['items'] ?? [] as $item) {
                $row = (array) ($item['special'] ?? []);

                if (is_numeric($row['pickup_min_charge'] ?? null)) {
                    $notes['pickup'][] = (float) $row['pickup_min_charge'];
                }

                if (is_numeric($row['construction_min_charge'] ?? null)) {
                    $notes['construction'][] = (float) $row['construction_min_charge'];
                }

            }
        }

        foreach ($blocks as $block) {
            // only a pick-up minimum: a drop-off type's minimum (the company's RM 80 of a construction site) was
            // printed as "Minimum charges per pick up" in place of the standard RM 250 (user, 9 Dec 2026)
            if (($block['minimum']['minimum'] ?? null) !== null && ($block['minimum']['kind'] ?? null) === 'pickup' && ! isset($notes['pickup'])) {
                $notes['pickup'][] = (float) $block['minimum']['minimum'];
            }
        }

        // the standard minimums when the quoted rows carry none
        $notes['pickup'] = $notes['pickup'] ?? [\App\Support\QuoteExtraCharges::companyPickupMinimum()];
        $notes['construction'] = $notes['construction'] ?? [\App\Support\QuoteExtraCharges::companyConstructionMinimum()];

        // keyed in at the top of the quotation's section 3 (client, 1 Dec 2026): the pick-up and construction site minimums
        $form = (array) $quote->form;

        if (is_numeric($form['pickup_min_charge'] ?? null)) {
            $notes['pickup'] = [(float) $form['pickup_min_charge']];
        }

        if (is_numeric($form['construction_min_charge'] ?? null)) {
            $notes['construction'] = [(float) $form['construction_min_charge']];
        }

        $lines = [];

        // the wording of each type (user, 29 Oct 2026): the price list's "Door To Door … per trip", the customer quotation's "per point / DO" and "per pick up"
        $lines[] = sprintf($customerType ? 'Minimum charges per pick up %s' : 'Minimum charge Door To Door Service is %s per trip', $this->rm(max($notes['pickup'])));

        // a line per site minimum ticked in section 3 (user, 8 Dec 2026); a quotation from before the ticks: the construction site's
        return [...$lines, ...\App\Support\QuoteExtraCharges::siteNotes((array) $quote->pairs, $form, ! $customerType, max($notes['construction']))];
    }

    /** RM 1050.00 (the client's rate card writes RM 1050-00; a dot was asked for on 29 Oct 2026). */
    private function rm(float $amount, int $width = 1): string
    {
        $cents = (int) round($amount * 100);

        return sprintf('RM %'.$width.'d.%02d', intdiv($cents, 100), $cents % 100); // RM 14.00 (user, 29 Oct 2026: a dot, not the samples' hyphen)
    }

    private function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
