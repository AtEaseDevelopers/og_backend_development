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
 * Creates one CSN per destination of a confirmed order (section H).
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

                $subtotal = $destinationLines->sum('line_total');
                $typeSetting = $destinationTypes->first(fn ($row) => ($row['column'] ?? null) === $destination->consignee_name);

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
                    'customer_do_number' => $quotation->customer_do_number ?: (\App\Support\OrderStops::doNumbers($quotation->stops)[0] ?? null),
                    // the record's stops (several pick-up / drop-off locations, each with its DO number) go on the CSN
                    'stops' => $quotation->stops ?: null,
                    'other_do_numbers' => array_slice(\App\Support\OrderStops::doNumbers($quotation->stops), 1) ?: null,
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
                    'consignor_address' => $quotation->pickup_location ?: ($quotation->customer_address ?: $quotation->customer->address),
                    // the consignor's person in charge has no CSN column: only the contact number is carried
                    'consignor_phone' => $quotation->consignor_pic_phone,
                    'consignee_name' => $single && filled($quotation->consignee_name) ? $quotation->consignee_name : $destination->consignee_name,
                    'consignee_pic' => ($single ? $quotation->consignee_pic_name : null) ?: $destination->consignee_pic,
                    'consignee_phone' => ($single ? $quotation->consignee_pic_phone : null) ?: $destination->consignee_phone,
                    // delivery_address is NOT NULL: fall back to the destination label (the PDF hides label-only repeats)
                    'delivery_address' => ($single
                        ? ($quotation->drop_off_location ?: ($quotation->consignee_address ?: $this->realAddress($destination)))
                        : $this->realAddress($destination)) ?? (string) ($destination->address ?? $destination->consignee_name ?? ''),
                    'delivery_postcode' => $destination->postcode,
                    'delivery_state' => $destination->state,
                    'delivery_city' => $single ? ($quotation->toLocation?->name ?? $destination->city) : $destination->city,
                    'from_location_id' => $quotation->from_location_id,
                    'to_location_id' => $single ? $quotation->to_location_id : null,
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

                foreach ($destinationLines as $line) {
                    $csn->lines()->create([
                        'item_name' => $line->item_name,
                        'uom' => $line->uom,
                        'quantity' => $line->quantity,
                        'weight' => $line->weight,
                        'dimensions' => $line->dimensions,
                        // csn_lines.unit_price is NOT NULL (an order is only confirmed once every product is priced)
                        'unit_price' => $line->unit_price ?? 0,
                        'line_total' => $line->line_total,
                    ]);
                }

                // Legacy path (manual convert without an order-level proforma): COD proforma per CSN
                if ($billingType === CsnBillingType::Cod->value && ! $orderProforma) {
                    $this->proforma->execute($csn);
                }

                // consignee Store (user, 27 Oct 2026): the goods go to a store for the customer to collect → a subsheet
                // with transfer code O (own collection), ready to be put on a lorry
                if ($quotation->consignee_store_id) {
                    $store = \App\Domains\MasterData\Models\Store::query()->find($quotation->consignee_store_id);
                    $this->subsheets->forCsn($csn, [
                        'transfer_code' => 'O',
                        'task_type' => 'transfer',
                        'notes' => 'Own collection'.($store ? ' at '.$store->label() : '').' · created with the CSN',
                    ]);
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
    private function assignChosenLorry(Quotation $quotation, Collection $notes, User $actor): void
    {
        $lorry = $quotation->lorry_id ? \App\Domains\MasterData\Models\Lorry::query()->find($quotation->lorry_id) : null;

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
