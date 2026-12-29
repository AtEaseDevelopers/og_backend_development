<?php

namespace App\Support;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Company;
use Illuminate\Support\Carbon;

class CsnDocumentData
{
    /**
     * @return array<string, mixed>
     */
    public function fromConsignmentNote(ConsignmentNote $csn): array
    {
        $csn->loadMissing([
            'company.branch',
            'sourceBranch',
            'fromLocation',
            'toLocation',
            'lines',
            'deliveryOrder.lorry',
            'deliveryOrder.jobSheet',
            'invoice',
            'proformaInvoice',
            'customer',
        ]);

        $matrixState = app(CsnTransportMatrix::class)->toFormState($csn);
        $chargeColumn = $csn->delivery_city ?: $csn->consignee_name ?: ($matrixState['matrix_columns'][0] ?? null);
        $lines = app(CsnTransportMatrix::class)->linesFromMatrix(
            $matrixState['matrix_columns'],
            $matrixState['matrix_rows'],
            $chargeColumn,
        );

        $document = $this->build(
            company: $csn->company,
            branch: $csn->sourceBranch,
            fields: [
                'number' => $csn->number,
                'issued_at' => $csn->issued_at,
                'do_number' => $csn->do_number ?: $csn->deliveryOrder?->number,
                // the order's Proforma when the CSN has none of its own (client, 18 Dec 2026: an order with several
                // consignees has one Proforma, linked to its first CSN only, so the other CSNs printed "—")
                'invoice_number' => $csn->invoice?->number ?: ($csn->proformaInvoice?->number ?: $csn->quotation?->proformaInvoice?->number),
                'lorry_number' => $csn->deliveryOrder?->lorry?->registration_no,
                'job_sheet_number' => $csn->deliveryOrder?->jobSheet?->number ?: $csn->job_no,
                // the QR carries the CSN number (user, 30 Oct 2026: scanned into the search fields); the old token QRs still work
                'qr_value' => $csn->number,
                'payment_label' => match ($csn->billing_type) {
                    \App\Enums\CsnBillingType::CashBill => 'CASH', // the payment term, as the order form (client, 7 Nov 2026)
                    \App\Enums\CsnBillingType::Cod => 'COD',
                    \App\Enums\CsnBillingType::Term => 'CREDIT / TERM',
                    default => '',
                },
                // the billing customer (user, 30 Oct 2026)
                'customer_name' => $csn->customer_name ?: $csn->customer?->company_name,
                'customer_code' => $csn->customer?->code,
                'customer_brn' => $csn->customer_brn ?: $csn->customer?->brn,
                'customer_address' => $csn->customer?->fullAddress(),
                'customer_contact' => $this->dropOffContact($csn->customer?->attention, $csn->customer_phone ?: $csn->customer?->phone),
                'customer_pic' => $csn->customer?->attention,
                'customer_phone' => $csn->customer_phone ?: $csn->customer?->phone,
                'customer_email' => $csn->customer?->email,
                'consignor_phone' => $csn->consignor_phone,
                // every consignee (the main one and the extra drop-off stops), each to chop & sign
                'consignees' => $this->consignees($csn),
                // every consignor (the main one and the extra pick-up stops; client, 30 Oct 2026: there can be more than one)
                'consignors' => $this->consignors($csn),
                // '' = left blank on the order (shown as "—"); not set at all (older CSNs) = the customer
                'consignor_name' => $csn->consignor_name === '' ? null : ($csn->consignor_name ?: $csn->customer_name),
                'consignor_address' => $csn->consignor_address,
                'consignee_name' => $csn->consignee_name,
                'consignee_pic' => $csn->consignee_pic,
                'consignee_phone' => $csn->consignee_phone,
                'delivery_address' => $csn->delivery_address,
                'delivery_postcode' => $csn->delivery_postcode,
                'delivery_city' => $csn->delivery_city,
                'delivery_state' => $csn->delivery_state,
                'from_location' => $csn->fromLocation?->name
                    ?? app(OrderListingData::class)->cityFromAddress($csn->consignor_address)
                    ?? $csn->sourceBranch?->name,
                'to_location' => $csn->toLocation?->name ?? ($csn->delivery_city ?: null),
                'lines' => $lines,
                'transport_charges' => (float) $csn->transport_charges,
                'subtotal' => (float) $csn->subtotal,
                'discount' => (float) $csn->discount,
                'tax_amount' => (float) $csn->tax_amount,
                'total_amount' => (float) $csn->total_amount,
                'remarks' => $csn->remarks,
                'marking' => $csn->marking,
            ],
        );

        // a voided order's CSN says so (client, 14 Dec 2026)
        $document['cancellation'] = OrderCancellation::ofCsn($csn);

        return $document;
    }

    /**
     * The consignor box of a CSN: the one consignor (user, 30 Oct 2026: an order has a single consignor) with its
     * pick-up addresses listed inside the box, each with its DO (the order form's list starts with the main address,
     * so it is the full list); the main address alone when there is no list.
     *
     * @return list<array{name: ?string, address: ?string, contact: ?string, do_number: ?string, pickups: list<array{address: ?string, do_number: ?string}>}>
     */
    private function consignors(ConsignmentNote $csn): array
    {
        $name = $csn->consignor_name === '' ? null : ($csn->consignor_name ?: $csn->customer_name);
        $pickups = collect($csn->stops ?? [])
            ->filter(fn ($stop) => is_array($stop) && ($stop['type'] ?? '') === OrderStops::PICKUP)
            ->map(fn (array $stop) => ['address' => $stop['location'] ?? null, 'do_number' => $stop['do_number'] ?? null])
            ->values()
            ->all();

        return [['name' => $name, 'address' => $csn->consignor_address, 'contact' => $csn->consignor_phone, 'do_number' => null, 'pickups' => $pickups]];
    }

    /** The store a Self Collection order's goods are collected at ("SELF COLLECTION: KL STORE"), else null. */
    public static function collectionStore(?ConsignmentNote $csn): ?string
    {
        return static::collectionLine($csn?->quotation?->consignee_store_id ? $csn->quotation->consigneeStore : null);
    }

    public static function collectionLine(?\App\Domains\MasterData\Models\Store $store): ?string
    {
        return $store ? 'SELF COLLECTION: '.mb_strtoupper(trim((string) $store->name)) : null;
    }

    /**
     * The consignees of a CSN: the main one (its delivery address, PIC and DO) and each extra drop-off stop.
     *
     * @return list<array{name: ?string, address: ?string, contact: ?string, do_number: ?string}>
     */
    public function consignees(ConsignmentNote $csn): array
    {
        $main = [
            'name' => $csn->consignee_name,
            'address' => $this->addressBlock($csn->delivery_address, $csn->delivery_postcode, $csn->delivery_city, $csn->delivery_state, $csn->consignee_name) ?: null,
            'contact' => $this->dropOffContact($csn->consignee_pic, $csn->consignee_phone),
            'do_number' => $csn->customer_do_number ?: null,
            // Self Collection (client, 29 Dec 2026): the store the customer collects the goods at, printed under the name
            ...(filled($collectAt = static::collectionStore($csn)) ? ['collect_at' => $collectAt] : []),
        ];
        $drops = collect($csn->stops ?? [])->filter(fn ($stop) => is_array($stop) && ($stop['type'] ?? '') !== OrderStops::PICKUP);
        // the To area of Consignee 2, 3 ... is its own (client, 19 Dec 2026, Question 5: every consignee printed the
        // first one's); a consignee without one (Consignee 1, an older order) keeps the CSN's
        $areas = \App\Domains\MasterData\Models\Location::query()->withTrashed()->whereIn('id', $drops->pluck('location_id')->filter()->all())->pluck('name', 'id');
        $stops = $drops
            ->map(fn (array $stop) => ['name' => ($stop['name'] ?? null) ?: $csn->consignee_name, 'address' => $stop['location'] ?? null, 'contact' => $this->dropOffContact($stop['pic_name'] ?? null, $stop['pic_phone'] ?? null), 'do_number' => $stop['do_number'] ?? null,
                ...(isset($areas[$stop['location_id'] ?? null]) ? ['to_area' => $areas[$stop['location_id']]] : [])])
            ->values()
            ->all();

        return $stops !== [] ? $stops : [$main];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function fromPreviewFields(array $fields, ?Company $company = null): array
    {
        return $this->build(
            company: $company ?? CurrentCompany::get(),
            branch: null,
            fields: $fields,
        );
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function build(?Company $company, mixed $branch, array $fields): array
    {
        $branch = $branch ?: $company?->branch;

        $companyName = $company?->name ?: $branch?->company_name ?: 'O&G Transport';
        $regNo = $company?->brn ?: $branch?->company_no;

        // an additional charge of the order (forklift, manpower) is not a thing that is carried: it prints on its own
        // line "Additional charges: Forklift", not as an item with a quantity (client via user, 24 Dec 2026)
        [$charges, $goods] = collect($fields['lines'] ?? [])
            ->filter(fn (array $line) => filled($line['item_name'] ?? null))
            ->partition(fn (array $line) => ($line['charge_type'] ?? null) === 'extra');
        $additionalCharges = $charges->map(fn (array $line) => trim((string) $line['item_name']))->unique()->values()->all();
        $chargesTotal = (float) $charges->sum(fn (array $line) => (float) ($line['line_total'] ?? 0));

        $lines = $goods
            ->map(function (array $line) {
                $qty = (float) ($line['quantity'] ?? 0);

                return [
                    'quantity' => $qty > 0 ? $this->formatQuantity($qty) : '—',
                    'uom' => \App\Support\QuantityLabel::unit($line['uom'] ?? null) ?? 'Unit',
                    'description' => '- '.($line['label'] ?? $line['item_name'] ?? '—'),
                    'amount_myr' => $this->nullableAmount($line['line_total'] ?? null),
                    'sst_myr' => null,
                    'total_myr' => $this->nullableAmount($line['line_total'] ?? null),
                ];
            })
            ->values()
            ->all();

        $transportCharges = (float) ($fields['transport_charges'] ?? 0);
        if ($lines === [] && $transportCharges > 0) {
            $lines[] = [
                'quantity' => '—',
                'uom' => '—',
                'description' => '- Transport charges',
                'amount_myr' => $this->formatAmount($transportCharges),
                'sst_myr' => null,
                'total_myr' => $this->formatAmount($transportCharges),
            ];
        }

        $totalMyr = (float) ($fields['total_amount'] ?? 0);
        if ($totalMyr <= 0) {
            $totalMyr = collect($lines)->sum(fn (array $line) => $this->parseAmount($line['total_myr'])) + $chargesTotal;
        }

        $dropOffAddress = $this->addressBlock(
            $fields['delivery_address'] ?? null,
            $fields['delivery_postcode'] ?? null,
            $fields['delivery_city'] ?? null,
            $fields['delivery_state'] ?? null,
            $fields['consignee_name'] ?? null,
        );

        $issuedAt = $fields['issued_at'] ?? null;
        if ($issuedAt && ! $issuedAt instanceof Carbon) {
            $issuedAt = Carbon::parse($issuedAt);
        }

        return [
            // no logo (user, 30 Oct 2026): the company's details only
            'letterhead' => [
                'logo_src' => null,
                'logo_url' => null,
                'company_name' => $companyName,
                'reg_no' => $regNo,
                'address' => $company?->address ?: $branch?->address,
                'phone' => $company?->phone ?: $branch?->phone,
                'email' => $company?->email ?: $branch?->email,
                'sst_no' => ($company?->tin ?: $branch?->sst_no) ?? null,
            ],
            'meta' => [
                'number' => $fields['number'] ?? '—',
                'issued_at' => $issuedAt?->format('d/m/Y') ?? now()->format('d/m/Y'),
                'do_number' => filled($fields['do_number'] ?? null) ? $fields['do_number'] : '—',
                'invoice_number' => filled($fields['invoice_number'] ?? null) ? $fields['invoice_number'] : '—',
                'lorry_number' => filled($fields['lorry_number'] ?? null) ? $fields['lorry_number'] : '—',
                'job_sheet_number' => filled($fields['job_sheet_number'] ?? null) ? $fields['job_sheet_number'] : '—',
                'qr_value' => $fields['qr_value'] ?? ($fields['number'] ?? null),
                // right of the title (client, 7 Nov 2026): CASH, COD or CREDIT / TERM
                'payment_label' => $fields['payment_label'] ?? '',
            ],
            'bill_to' => [
                'name' => $fields['customer_name'] ?? '—',
                'code' => $fields['customer_code'] ?? null,
                'reg_no' => $fields['customer_brn'] ?? null,
                'address' => $fields['customer_address'] ?? null,
                'contact' => $fields['customer_contact'] ?? null,
                'pic' => $fields['customer_pic'] ?? null,
                'phone' => $fields['customer_phone'] ?? null,
                'email' => $fields['customer_email'] ?? null,
            ],
            'consignor' => [
                'name' => $fields['consignor_name'] ?? '—',
                'address' => $fields['consignor_address'] ?? '—',
                'contact' => $fields['consignor_phone'] ?? null,
            ],
            'consignors' => $fields['consignors'] ?? [[
                'name' => $fields['consignor_name'] ?? '—',
                'address' => $fields['consignor_address'] ?? null,
                'contact' => $fields['consignor_phone'] ?? null,
                'do_number' => null,
            ]],
            'consignees' => $fields['consignees'] ?? [[
                'name' => $fields['consignee_name'] ?? '—',
                'address' => $dropOffAddress ?: null,
                'contact' => $this->dropOffContact($fields['consignee_pic'] ?? null, $fields['consignee_phone'] ?? null),
                'do_number' => $fields['customer_do_number'] ?? null,
            ]],
            'consignee' => [
                'name' => $fields['consignee_name'] ?? '—',
                'address' => $dropOffAddress ?: '—',
            ],
            'route' => [
                'from' => $fields['from_location'] ?? '—',
                'to' => $fields['to_location'] ?? '—',
            ],
            'lines' => $lines,
            'additional_charges' => $additionalCharges,
            'drop_off' => [
                'address' => $dropOffAddress ?: '—',
                'contact' => $this->dropOffContact(
                    $fields['consignee_pic'] ?? null,
                    $fields['consignee_phone'] ?? null,
                ),
            ],
            'totals' => [
                'amount_myr' => $this->formatAmount((float) ($fields['subtotal'] ?? 0)),
                'sst_myr' => $this->formatAmount((float) ($fields['tax_amount'] ?? 0)),
                'total_myr' => $this->formatAmount($totalMyr),
            ],
            'footer' => [
                'remarks' => $fields['remarks'] ?? null,
                'marking' => $fields['marking'] ?? null,
                'ccp_no' => null,
                'k2_no' => null,
                'declaration_receipt_no' => null,
            ],
        ];
    }

    /**
     * Address lines without repeats: skips a street line that only repeats the consignee or the
     * city, and city/state/postcode parts that already appear in the street line.
     */
    private function addressBlock(?string $street, ?string $postcode, ?string $city, ?string $state, ?string $consigneeName): string
    {
        $street = trim((string) $street);
        $norm = fn (?string $v) => mb_strtolower(trim((string) $v));

        if ($street !== '' && in_array($norm($street), [$norm($consigneeName), $norm($city), $norm($state)], true)) {
            $street = '';
        }

        // a part the street line names already is not printed again. Named = standing as a piece of its own (client,
        // 24 Dec 2026): "Taman Johor Jaya" does not name the state Johor - it was looked for anywhere in the line, so
        // the state was left off the print
        // and an address that has its town behind its postcode gets no second one: the city kept on the CSN is the
        // area of the price list then (client, 24 Dec 2026: "..., 81100 JOHOR BAHRU, Johor, Mount Austin")
        $tail = collect(AddressNames::fresh($street, $postcode, $city, $state))
            ->filter()
            ->unique(fn ($v) => mb_strtolower($v))
            ->implode(', ');

        return collect([$street, $tail])->filter()->implode("\n");
    }

    private function formatUom(?string $uom): string
    {
        if (! filled($uom)) {
            return 'Box';
        }

        return ucfirst(strtolower($uom));
    }

    private function formatQuantity(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');
    }

    private function formatAmount(float $amount): string
    {
        if ($amount <= 0) {
            return '';
        }

        return number_format($amount, 2);
    }

    private function nullableAmount(mixed $amount): string
    {
        if ($amount === null || $amount === '') {
            return '';
        }

        return $this->formatAmount((float) $amount);
    }

    private function parseAmount(?string $amount): float
    {
        if (! filled($amount)) {
            return 0;
        }

        return (float) str_replace(',', '', $amount);
    }

    private function dropOffContact(?string $pic, ?string $phone): ?string
    {
        // Tel / PIC on one line, the phone first (client, 13 Nov 2026)
        $parts = array_filter([
            filled($phone) ? $phone : null,
            filled($pic) ? $pic : null,
        ]);

        return $parts === [] ? null : implode(' / ', $parts);
    }
}
