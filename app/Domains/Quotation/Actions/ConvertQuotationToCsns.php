<?php

namespace App\Domains\Quotation\Actions;

use App\Domains\Billing\Actions\GenerateProformaInvoice;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Quotation\Models\Quotation;
use App\Domains\Quotation\Models\QuotationStatusLog;
use App\Enums\CsnBillingType;
use App\Enums\CsnStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\QuotationStatus;
use App\Models\User;
use App\Support\CsnDocumentNumbers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Creates the CSNs of a confirmed order (section H). How many (client's table via user, 10 Dec 2026):
 *   - loose goods (no chartered lorry on the order): one CSN per consignee - the number of pick-ups does not matter
 *     (3 pick-ups, 1 consignee = 1 CSN; 1 pick-up, 3 consignees = 3 CSNs);
 *   - chartered lorry: one CSN per lorry - the number of consignees does not matter (1 lorry, 3 consignees = 1 CSN;
 *     2 lorries, 1 or several consignees = 2 CSNs).
 * The order keeps one bill (Cash Bill / COD invoice) for all its CSNs. See units().
 *
 * In the new flow this runs automatically from GenerateOrderBilling after the Invoice /
 * Cash Bill succeeded, so the CSN starts at "Pending Lorry Assignment" and carries the
 * salesperson, SA prefix, order type, invoice / proforma numbers, DO number, transfer
 * code (if any), destination and service types.
 */
class ConvertQuotationToCsns
{
    public function __construct(
        private GenerateProformaInvoice $proforma,
        private CsnDocumentNumbers $documentNumbers,
        private \App\Domains\Dispatch\Actions\CreateSubsheet $subsheets,
    ) {}

    /** @return Collection<int, ConsignmentNote> */
    public function execute(Quotation $quotation, User $actor, string $billingType = 'cash_bill'): Collection
    {
        if ($quotation->status !== QuotationStatus::Confirmed && $quotation->status !== QuotationStatus::Accepted) {
            throw new InvalidArgumentException('Only confirmed or accepted quotations can be converted.');
        }

        if ($quotation->destinations()->count() === 0) {
            throw new InvalidArgumentException('Quotation has no areas to convert.');
        }

        $notes = DB::transaction(function () use ($quotation, $actor, $billingType) {
            $quotation->load(['destinations', 'lines', 'customer', 'branch', 'saLocation', 'salesperson', 'invoices', 'proformaInvoice', 'toLocation']);
            // Order records from the Orders workspace have one consignor & consignee each: the record
            // itself holds the real consignee, addresses and locations (the destination row only holds
            // the price-list column label).
            $single = $quotation->destinations->count() === 1;
            $notes = collect();

            $orderType = $quotation->orderType() ?? OrderType::fromBillingType($billingType);
            $billingType = $orderType?->billingType()->value ?? $billingType;
            $saLocation = ($quotation->service_type === \App\Enums\ServiceType::Store ? $quotation->store?->saLocation : null)
                ?? $quotation->saLocation ?? $quotation->salesperson?->saLocation;
            $csnPrefix = $saLocation?->csn_prefix;
            $latestInvoice = $quotation->invoices->sortByDesc('id')->first();
            $orderProforma = $quotation->proformaInvoice;
            $destinationTypes = collect($quotation->destination_types ?? []);

            foreach ($quotation->destinations as $destination) {
                $destinationLines = $quotation->lines
                    ->where('quotation_destination_id', $destination->id);

                if ($destinationLines->isEmpty()) {
                    $destinationLines = $quotation->lines;
                }

                $typeSetting = $destinationTypes->first(fn ($row) => ($row['column'] ?? null) === $destination->consignee_name);

                foreach ($single ? $this->units($quotation, $destinationLines) : [['lines' => $destinationLines->map->toArray()->all()]] as $unit) {
                $subtotal = round(array_sum(array_column($unit['lines'], 'line_total')), 2);
                $unitStops = array_key_exists('stops', $unit) ? $unit['stops'] : ($quotation->stops ?: null);
                $unitConsignee = $unit['consignee'] ?? null;
                $unitTo = filled($unitConsignee['location_id'] ?? null) ? (int) $unitConsignee['location_id'] : null;

                $csnData = $this->documentNumbers->assign([
                    'company_id' => $quotation->company_id,
                    'source_branch_id' => $quotation->branch_id,
                    'quotation_id' => $quotation->id,
                    'quotation_destination_id' => $destination->id,
                    'customer_id' => $quotation->customer_id,
                    'salesperson_id' => $quotation->salesperson_id,
                    'sa_location_id' => $saLocation?->id,
                    'sa_prefix' => $csnPrefix,
                    'order_type' => $orderType?->value,
                    'billing_type' => $billingType,
                    'invoice_number' => $latestInvoice?->number,
                    'proforma_number' => $orderProforma?->number,
                    'customer_do_number' => $unitConsignee
                        ? ($unitConsignee['do_number'] ?: null)
                        : ($quotation->customer_do_number ?: (\App\Support\OrderStops::doNumbers($quotation->stops)[0] ?? null)),
                    // the record's stops (several pick-up / drop-off locations, each with its DO number) go on the CSN;
                    // a CSN of one consignee keeps the pick-ups only
                    'stops' => $unitStops,
                    'other_do_numbers' => ($unitConsignee ? \App\Support\OrderStops::doNumbers($unitStops) : array_slice(\App\Support\OrderStops::doNumbers($quotation->stops), 1)) ?: null,
                    'service_type' => $destination->service_type ?? ($typeSetting['service_type'] ?? $quotation->service_type?->value),
                    'drop_off_type' => $destination->drop_off_type ?? ($typeSetting['drop_off_type'] ?? null),
                    'status' => CsnStatus::PendingAssignment,
                    'payment_status' => $this->paymentStatus($quotation, $billingType),
                    'customer_name' => $quotation->customer->company_name,
                    'customer_brn' => $quotation->customer->brn,
                    'customer_tin' => $quotation->customer->tin,
                    // the contact number entered on the order (section 1), else the customer's
                    'customer_phone' => $quotation->customer_pic_phone ?: $quotation->customer->phone,
                    // the consignor & consignee's instructions on the order
                    'remarks' => UpdateOrderRecords::instructionsFromNotes($quotation->notes) ?: null,
                    // a consignor left blank on the order stays blank ('' = blank on purpose; the CSN document shows "—").
                    // Older records without an order form never had one: the customer, as before.
                    'consignor_name' => $quotation->consignor_name ?: ($quotation->portal_enquiry_id ? '' : $quotation->customer->company_name),
                    // a Store record's pickup location is the store (branch) address
                    'consignor_address' => $quotation->pickup_location ?: ($quotation->customer_address ?: $quotation->customer->fullAddress()),
                    // the consignor's person in charge has no CSN column: only the contact number is carried
                    'consignor_phone' => $quotation->consignor_pic_phone,
                    'consignee_name' => $unitConsignee ? ($unitConsignee['name'] ?: $quotation->consignee_name) : ($single && filled($quotation->consignee_name) ? $quotation->consignee_name : $destination->consignee_name),
                    'consignee_pic' => $unitConsignee ? ($unitConsignee['pic_name'] ?? null) : (($single ? $quotation->consignee_pic_name : null) ?: $destination->consignee_pic),
                    'consignee_phone' => $unitConsignee ? ($unitConsignee['pic_phone'] ?? null) : (($single ? $quotation->consignee_pic_phone : null) ?: $destination->consignee_phone),
                    // delivery_address is NOT NULL: fall back to the destination label (the PDF hides label-only repeats)
                    'delivery_address' => filled($unitConsignee['location'] ?? null) ? $unitConsignee['location'] : ($single
                        ? ($quotation->drop_off_location ?: ($quotation->consignee_address ?: $this->realAddress($destination)))
                        : $this->realAddress($destination)) ?? (string) ($destination->address ?? $destination->consignee_name ?? ''),
                    'delivery_postcode' => $destination->postcode,
                    'delivery_state' => $destination->state,
                    // a CSN of one consignee (Consignee 2, 3 ...) goes to that consignee's own To (client, 19 Dec 2026,
                    // Question 5), not the order's, which is Consignee 1's
                    'delivery_city' => $single ? (($unitTo ? \App\Domains\MasterData\Models\Location::query()->whereKey($unitTo)->value('name') : null) ?? $quotation->toLocation?->name ?? $destination->city) : $destination->city,
                    'from_location_id' => $quotation->from_location_id,
                    'to_location_id' => $single ? ($unitTo ?: $quotation->to_location_id) : null,
                    'subtotal' => $subtotal,
                    // SST for a customer ticked "Charge SST" (user, 3 Nov 2026), at the system rate
                    'is_taxable' => (bool) $quotation->customer?->charges_sst,
                    'tax_code' => $quotation->customer?->charges_sst ? ($quotation->customer->tax_type ?: 'SST') : null,
                    'tax_rate' => \App\Support\QuotationMatrix::sstRate(),
                    'tax_amount' => \App\Support\QuotationMatrix::sstFor($quotation->customer, (float) $subtotal),
                    'total_amount' => round($subtotal + \App\Support\QuotationMatrix::sstFor($quotation->customer, (float) $subtotal), 2),
                    // the CSN date is the day the CSN is created (the expected delivery date is a free-text remark)
                    'issued_at' => now()->toDateString(),
                    'qr_token' => (string) Str::uuid(),
                    'tracking_token' => Str::random(40),
                    'created_by' => $actor->id,
                ], $quotation->branch, $csnPrefix, $quotation->portalEnquiry?->created_at ?? $quotation->created_at);

                $csn = ConsignmentNote::query()->create($csnData);

                foreach ($unit['lines'] as $line) {
                    $csn->lines()->create([
                        'item_name' => $line['item_name'],
                        // an extra charge (forklift, manpower) stays one on the CSN: the bill prints it apart
                        'charge_type' => $line['charge_type'] ?? null,
                        'uom' => $line['uom'] ?? null,
                        'quantity' => $line['quantity'],
                        'weight' => $line['weight'] ?? null,
                        'dimensions' => $line['dimensions'] ?? null,
                        // csn_lines.unit_price is NOT NULL (an order is only confirmed once every product is priced)
                        'unit_price' => $line['unit_price'] ?? 0,
                        'line_total' => $line['line_total'],
                    ]);
                }

                // Legacy path (manual convert without an order-level proforma): COD proforma per CSN
                if ($billingType === CsnBillingType::Cod->value && ! $orderProforma) {
                    $this->proforma->execute($csn);
                }

                // consignee Store (user, 27 Oct 2026): the goods go to a store for the customer to collect. Code O (own
                // collection) is the CSN's own code (client, 29 Dec 2026: it shows beside the CSN number, as a code picked
                // by hand does); a code chosen on the order replaces it below. No subsheet beside it (client, 31 Dec
                // 2026: "transfer code O doesn't need to show subsheet") - the CSN goes on a lorry as any CSN with a code.
                // Only a company without an active code O still gets the O subsheet of 27 Oct.
                // The store's own collection code first (client, 31 Dec 2026: JB Store JO, Muar Store PO, G.Y.L MO -
                // Master Data > Stores), when the CSN's company has it; else O.
                if ($quotation->consignee_store_id) {
                    $store = \App\Domains\MasterData\Models\Store::query()->find($quotation->consignee_store_id);
                    $ownCode = fn (?string $code) => filled($code) ? \App\Domains\MasterData\Models\TransferCode::query()->withoutGlobalScopes()->where('company_id', $csn->company_id)->where('code', $code)->where('is_active', true)->first() : null;

                    if ($own = $ownCode($store?->own_collection_code) ?? $ownCode('O')) {
                        $csn->forceFill(['transfer_code_id' => $own->id])->save();
                    } else {
                        $this->subsheets->forCsn($csn, [
                            'transfer_code' => 'O',
                            'task_type' => 'transfer',
                            'notes' => 'Own collection'.($store ? ' at '.$store->label() : '').' · created with the CSN',
                        ]);
                    }
                }

                // a Pickup order (client, 26 Nov 2026): the pickup task is made with the CSN - a Pickup subsheet with no
                // lorry yet; it is found under Unassigned + Pick Up in CSN management and put on a lorry from there
                // (a lorry chosen on the order collects and delivers it itself: no separate pickup task)
                if (($csn->service_type?->value ?? $csn->service_type) === \App\Enums\ServiceType::Pickup->value && ! $quotation->lorry_id && ! $csn->subsheets()->where('task_type', 'incoming_psi')->exists()) {
                    $this->subsheets->forCsn($csn, [
                        'task_type' => 'incoming_psi',
                        'notes' => 'Pickup at the consignor · created with the CSN',
                    ]);
                }

                $notes->push($csn);
                }
            }

            $from = $quotation->status->value;
            $quotation->update([
                'status' => QuotationStatus::Converted,
                'converted_at' => now(),
            ]);

            QuotationStatusLog::query()->create([
                'quotation_id' => $quotation->id,
                'from_status' => $from,
                'to_status' => QuotationStatus::Converted->value,
                'user_id' => $actor->id,
                'remarks' => 'CSN created: '.$notes->pluck('number')->implode(', ').' (Pending Lorry Assignment)',
            ]);

            return $notes;
        });

        // a lorry and a transfer code per CSN (client, 16 Dec 2026): the first CSN takes the first row, and so on
        if (is_array($quotation->csn_assignments)) {
            foreach ($notes->values() as $n => $csn) {
                $row = $quotation->csn_assignments[$n] ?? [];
                $code = filled($row['transfer_code_id'] ?? null) ? \App\Domains\MasterData\Models\TransferCode::query()->find($row['transfer_code_id']) : null;

                if ($code) {
                    try {
                        app(\App\Domains\Dispatch\Actions\ChangeCsnTransferCode::class)->execute($csn->fresh(), $code, $actor);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }

                $this->assignChosenLorry($quotation, collect([$csn]), $actor, $row['lorry_id'] ?? null);
            }

            return $notes;
        }

        // the transfer code picked in Create order's window (user, 10 Dec 2026) goes on the CSN first, so a lorry
        // picked with it opens that code's job
        if ($quotation->transfer_code_id && ($code = \App\Domains\MasterData\Models\TransferCode::query()->find($quotation->transfer_code_id))) {
            foreach ($notes as $csn) {
                try {
                    app(\App\Domains\Dispatch\Actions\ChangeCsnTransferCode::class)->execute($csn->fresh(), $code, $actor);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        $this->assignChosenLorry($quotation, $notes, $actor);

        return $notes;
    }

    /**
     * The lorry chosen when the order was keyed in (client, 23 Nov 2026): each new CSN goes on its job sheet of the
     * pickup date (today when that day has passed). A CSN that cannot go on it stays "Pending Lorry Assignment" - the
     * reason is kept on the order's history - and is assigned in CSN management as before.
     *
     * @param  Collection<int, ConsignmentNote>  $notes
     */
    private function assignChosenLorry(Quotation $quotation, Collection $notes, User $actor, int|string|null $lorryId = null): void
    {
        // $lorryId: the lorry of one CSN (a lorry per CSN, client 16 Dec 2026); without it, the order's own lorry
        $lorryId = func_num_args() > 3 ? $lorryId : $quotation->lorry_id;
        $lorry = $lorryId ? \App\Domains\MasterData\Models\Lorry::query()->find($lorryId) : null;

        if (! $lorry || $notes->isEmpty()) {
            return;
        }

        $date = max((string) ($quotation->pickup_date?->toDateString() ?? ''), now()->toDateString());
        [$done, $failed] = [[], []];

        foreach ($notes as $csn) {
            try {
                app(\App\Domains\Dispatch\Actions\AssignCsnToLorry::class)->execute($csn->fresh(), $lorry, $date, null, $actor);

                $done[] = $csn->number;
            } catch (\Throwable $e) {
                $failed[] = $csn->number.' ('.$e->getMessage().')';
            }
        }

        QuotationStatusLog::query()->create([
            'quotation_id' => $quotation->id,
            'from_status' => QuotationStatus::Converted->value,
            'to_status' => QuotationStatus::Converted->value,
            'user_id' => $actor->id,
            'remarks' => trim(($done !== [] ? 'Lorry '.$lorry->registration_no.' (chosen on the order) assigned for '.\Illuminate\Support\Carbon::parse($date)->format('d/m/Y').': '.implode(', ', $done).'. ' : '')
                .($failed !== [] ? 'Lorry '.$lorry->registration_no.' not assigned: '.implode('; ', $failed) : '')),
        ]);
    }

    /**
     * The CSNs an order record makes, each with its lines (client's table via user, 10 Dec 2026):
     *   - two or more chartered lorries: one CSN per lorry, each with its lorry (quantity 1, its share of the line);
     *     the other lines (extra charges) go on the first CSN; every CSN keeps all the consignees;
     *   - no chartered lorry and two or more consignees (Multiple consignees): one CSN per consignee, with that
     *     consignee's name, PIC, address and DO number and the order's pick-ups; the goods are not keyed in per
     *     consignee, so each line is shared equally between the CSNs (the last one takes the odd cent);
     *   - anything else: one CSN with every line.
     *
     * @return list<array{lines: list<array<string, mixed>>, consignee?: array<string, mixed>, stops?: ?array}>
     */
    private function units(Quotation $quotation, Collection $lines): array
    {
        $rows = $lines->map->toArray()->values();
        $lorryCodes = \App\Domains\MasterData\Models\Uom::query()->withoutGlobalScopes()
            ->where('category', \App\Domains\MasterData\Models\Uom::LORRY)
            ->whereIn('code', $rows->pluck('uom')->filter()->unique())
            ->pluck('code')->flip();
        $isLorry = fn (array $row): bool => filled($row['uom'] ?? null) && $lorryCodes->has($row['uom']);
        $lorryRows = $rows->filter($isLorry);

        if ($lorryRows->isNotEmpty()) {
            // each lorry of the order, one by one
            $lorries = [];

            foreach ($lorryRows as $row) {
                $count = (float) $row['quantity'];

                if ($count < 1 || abs($count - round($count)) > 0.0001) {
                    return [['lines' => $rows->all()]];
                }

                foreach ($this->shares((float) $row['line_total'], (int) round($count)) as $share) {
                    $lorries[] = ['quantity' => 1, 'line_total' => $share] + $row;
                }
            }

            if (count($lorries) < 2) {
                return [['lines' => $rows->all()]];
            }

            $others = $rows->reject($isLorry)->values()->all();

            return array_map(fn (array $lorry, int $n) => ['lines' => [$lorry, ...($n === 0 ? $others : [])]], $lorries, array_keys($lorries));
        }

        $stops = collect($quotation->stops ?? []);
        $consignees = $stops->filter(fn ($stop) => ($stop['type'] ?? '') !== \App\Support\OrderStops::PICKUP)->values();

        if ($consignees->count() < 2) {
            return [['lines' => $rows->all()]];
        }

        $pickups = $stops->filter(fn ($stop) => ($stop['type'] ?? '') === \App\Support\OrderStops::PICKUP)->values()->all() ?: null;
        $n = $consignees->count();
        $units = array_fill(0, $n, ['lines' => []]);

        foreach ($rows as $row) {
            $totals = $this->shares((float) $row['line_total'], $n);
            $quantity = round((float) $row['quantity'] / $n, 3);

            foreach ($totals as $i => $share) {
                $units[$i]['lines'][] = ['quantity' => $quantity, 'line_total' => $share, 'weight' => filled($row['weight'] ?? null) ? round((float) $row['weight'] / $n, 3) : null] + $row;
            }
        }

        foreach ($consignees as $i => $consignee) {
            $units[$i]['consignee'] = $consignee;
            $units[$i]['stops'] = $pickups;
        }

        return $units;
    }

    /** An amount in $n equal parts to the cent; the last part takes what is left. @return list<float> */
    private function shares(float $amount, int $n): array
    {
        $part = round($amount / $n, 2);
        $parts = array_fill(0, $n, $part);
        $parts[$n - 1] = round($amount - $part * ($n - 1), 2);

        return $parts;
    }

    /** The destination address, unless it only repeats the column label (consignee / city). */
    private function realAddress($destination): ?string
    {
        $address = trim((string) $destination->address);

        if ($address === '' || $address === trim((string) $destination->consignee_name) || $address === trim((string) $destination->city)) {
            return null;
        }

        return $address;
    }

    private function paymentStatus(Quotation $quotation, string $billingType): string
    {
        if ($billingType === CsnBillingType::Term->value) {
            return PaymentStatus::Credit->value;
        }

        if ($billingType === CsnBillingType::Cod->value) {
            return PaymentStatus::CodPending->value;
        }

        if ($quotation->isFullyPaid()) {
            return PaymentStatus::Paid->value;
        }

        return (float) $quotation->paid_amount > 0 ? PaymentStatus::Partial->value : PaymentStatus::Unpaid->value;
    }
}
