<?php

namespace App\Support;

use App\Domains\Quotation\Models\PortalEnquiry;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\CsnStatus;
use App\Enums\OrderType;
use App\Enums\QuotationStatus;

/**
 * An order as one row of the customer portal's lists (the client's design "O&G Customer Portal UI", user 3 Dec 2026):
 * the order with the customer's own reference, its route, ONE status in the customer's words, the amount, and the one
 * thing to do next. The earlier lists showed the type, the stage and the payment as three tags.
 *
 *   Awaiting quotation      an order form O&G has not priced yet            -> View request
 *   Review quotation        the quotation waits for the customer            -> Review quote
 *   Payment needed          accepted, a cash order not paid in full         -> Payment details
 *   Delivery being arranged accepted (and paid, or COD / credit)            -> Track delivery
 *   On the way              a consignment is on a lorry / in transit        -> Track delivery
 *   Delivered               every consignment delivered                     -> View details
 *
 * group: quote (a quotation to review), payment (a payment to make) - the two tabs that were "Needs attention" (user,
 * 19 Dec 2026) - progress, done: the tabs of My Orders.
 */
class PortalOrderRow
{
    public const GROUPS = ['quote' => 'Pending Reply', 'payment' => 'Make Payment', 'progress' => 'In progress', 'done' => 'Completed'];

    /** The tabs where the customer has something to do: their count is shown on the tab. */
    public const TO_DO = ['quote', 'payment'];

    /** @return array<string, mixed> */
    public static function forQuotation(Quotation $q): array
    {
        $status = $q->status instanceof QuotationStatus ? $q->status : QuotationStatus::tryFrom((string) $q->status);
        $csns = $q->relationLoaded('consignmentNotes') ? $q->consignmentNotes : $q->consignmentNotes()->get(['id', 'quotation_id', 'number', 'status']);
        $live = $csns->filter(fn ($csn) => static::value($csn->status) !== CsnStatus::Cancelled->value);
        $show = route('portal.quotations.show', $q);
        // one consignment: Track goes straight to it; several: the order page lists them
        $track = $live->count() === 1 ? route('portal.csns.show', $live->first()) : $show;

        [$label, $tone, $group, $action, $url] = match (true) {
            in_array($status, [QuotationStatus::Sent, QuotationStatus::PendingReview], true) => ['Review quotation', 'amber', 'quote', 'Review quote', $show],
            in_array($status, [QuotationStatus::Draft, QuotationStatus::Negotiation], true) => ['Preparing quotation', 'stone', 'progress', 'View details', $show],
            $status === QuotationStatus::PendingApproval => ['Awaiting approval', 'stone', 'progress', 'View details', $show],
            $status === QuotationStatus::Rejected => ['Rejected', 'stone', 'done', 'View details', $show],
            $status === QuotationStatus::Expired => ['Expired', 'stone', 'done', 'View details', $show],
            $status === QuotationStatus::Cancelled => ['Cancelled', 'stone', 'done', 'View details', $show],
            in_array($status, [QuotationStatus::Superseded, QuotationStatus::Closed], true) => ['Earlier version', 'stone', 'done', 'View details', $show],
            default => static::afterAcceptance($q, $live, $show, $track),
        };

        $from = $q->fromLocation?->name ?? $q->branch?->name;
        $to = $q->toLocation?->name ?? ($q->consignee_name ?: null);

        return [
            // the order form no. (OF...), as on the admin CSN; it showed the quotation no. (user, 19 Dec 2026)
            'number' => $q->orderNumber(),
            'version' => (int) $q->version,
            // the consignment notes of the order, each opening its delivery page (user, 19 Dec 2026)
            'csns' => $live->map(fn ($csn) => ['number' => (string) $csn->number, 'url' => route('portal.csns.show', $csn)])->values()->all(),
            'reference' => filled($q->customer_do_number) ? (string) $q->customer_do_number : null,
            'date' => $q->created_at,
            'from' => $from,
            'to' => $to,
            'status' => ['label' => $label, 'tone' => $tone],
            'group' => $group,
            'amount' => (float) $q->total_amount > 0 ? 'RM '.number_format((float) $q->total_amount, 2) : null,
            'action' => ['label' => $action, 'url' => $url, 'new_tab' => false],
            // the row's menu (user, 24 Dec 2026: three dots, then View details and Track delivery together): the
            // order page first - under its own name when the order waits for the customer (Review quote, Payment
            // details) - then each consignment's delivery page
            // No "View details" any more (user, 24 Dec 2026): the order page opens only where the customer has
            // something to do there - Review quote, Payment details; the documents are lines of the menu themselves,
            // each opening its PDF in a new tab
            'actions' => [
                ...(in_array($group, ['quote', 'payment'], true) ? [['label' => $action === 'View details' ? 'Payment details' : $action, 'url' => $show, 'new_tab' => false]] : []),
                ...$live->values()->map(fn ($csn) => ['label' => 'Track delivery', 'tag' => $live->count() === 1 ? null : (string) $csn->number, 'url' => route('portal.csns.show', $csn), 'new_tab' => false])->all(),
                ...static::documents($q),
            ],
            'old' => PortalBadge::isOld($q->status),
        ];
    }

    /**
     * The order's documents as lines of the row's menu: the proforma invoice, then each invoice / cash bill that is
     * issued (a draft is not shown). Each opens in a new tab, shown in the browser.
     *
     * @return list<array{label: string, tag: ?string, url: string, new_tab: bool}>
     */
    protected static function documents(Quotation $q): array
    {
        $links = [];

        // the order form the customer sent (user, 29 Dec 2026): once the order was priced nothing opened it any more
        if ($q->portal_enquiry_id) {
            $links[] = ['label' => 'View order form', 'tag' => null, 'url' => route('portal.enquiry.pdf', $q->portal_enquiry_id), 'new_tab' => true];
        }

        if ($proforma = $q->proformaInvoice) {
            $links[] = ['label' => 'Proforma invoice', 'tag' => null, 'url' => route('portal.documents.proforma', $proforma), 'new_tab' => true];
        }

        $invoices = $q->invoices->filter(fn ($invoice) => static::value($invoice->status) !== 'draft')->values();

        foreach ($invoices as $invoice) {
            $links[] = ['label' => $invoice->isCashBill() ? 'Cash bill' : 'Invoice', 'tag' => $invoices->count() > 1 ? (string) $invoice->number : null,
                'url' => route('portal.documents.invoice', $invoice), 'new_tab' => true];
        }

        return $links;
    }

    /** An order form not priced yet: no order record of its own. @return array<string, mixed> */
    public static function forEnquiry(PortalEnquiry $enquiry): array
    {
        return [
            'number' => (string) ($enquiry->order_number ?: $enquiry->reference_no),
            'version' => null,
            'csns' => [],
            'reference' => null,
            'date' => $enquiry->created_at,
            'from' => null,
            'to' => null,
            'status' => ['label' => 'Awaiting quotation', 'tone' => 'stone'],
            'group' => 'progress',
            'amount' => null,
            'action' => ['label' => 'View request', 'url' => route('portal.enquiry.pdf', $enquiry), 'new_tab' => true],
            'old' => false,
        ];
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string} label, tone, group, action, url */
    protected static function afterAcceptance(Quotation $q, $live, string $show, string $track): array
    {
        $statuses = $live->map(fn ($csn) => static::value($csn->status));

        if ($statuses->isNotEmpty() && $statuses->every(fn ($s) => $s === CsnStatus::Delivered->value)) {
            return ['Delivered', 'green', 'done', 'View details', $show];
        }

        if ($statuses->contains(fn ($s) => in_array($s, [CsnStatus::InTransit->value, CsnStatus::Assigned->value], true))) {
            return ['On the way', 'blue', 'progress', 'Track delivery', $track];
        }

        // a cash order is paid before it is delivered; COD is paid on delivery, credit on its invoice
        $payment = PortalPaymentStatus::for($q);

        if ($q->orderType() === OrderType::Cash && ! in_array($payment['label'], ['Paid', 'Counter payment', 'Pending verification'], true)) {
            return ['Payment needed', 'amber', 'payment', 'Payment details', $show];
        }

        if ($payment['tone'] === 'red') {
            return [$payment['label'], 'red', 'payment', 'View details', $show];
        }

        return ['Delivery being arranged', 'stone', 'progress', $statuses->isNotEmpty() ? 'Track delivery' : 'View details', $statuses->isNotEmpty() ? $track : $show];
    }

    protected static function value(mixed $status): string
    {
        return (string) ($status instanceof \BackedEnum ? $status->value : $status);
    }
}
