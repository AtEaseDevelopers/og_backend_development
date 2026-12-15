<?php

namespace App\Support;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Quotation\Models\Quotation;
use App\Models\User;

/**
 * A voided order's documents say so (client, via user 14-15 Dec 2026): the word CANCELLATION above the barcode and a
 * line through each item - on the order's PDF, its CSNs, its Cash Bill / invoice and its proforma invoice. The box with
 * the reason, when and by whom is on the order's PDF only. A bill with a cancellation fee shows the fee as its only
 * amount. Black only, no filled colour (printed by the client). Views: pdf.partials.cancellation-mark / cancellation-box.
 */
class OrderCancellation
{
    /** @return array{reason: string, at: string, by: string, fee: ?float}|null null: the order is not voided */
    public static function ofOrder(?Quotation $order): ?array
    {
        if (! $order || $order->voided_at === null) {
            return null;
        }

        return [
            'reason' => trim((string) $order->void_reason) ?: '—',
            'at' => $order->voided_at->format('d/m/Y g:i A'),
            'by' => ($order->voided_by ? User::query()->whereKey($order->voided_by)->value('name') : null) ?: '—',
            // the customer was charged for the void (VoidOrder: an Other Invoice 'Void charge · order ...'): its amount
            // from 16 Dec 2026 the fee is on the order (void_fee): taken on its bill, or - not billed yet - an Other Invoice
            'fee' => ((float) $order->void_fee) ?: ((float) \App\Domains\Billing\Models\OtherInvoice::query()->withoutGlobalScopes()
                ->where('company_id', $order->company_id)->where('remarks', 'Void charge · order '.$order->orderNumber())->whereNull('voided_at')->sum('total_amount')) ?: null,
        ];
    }

    public static function ofCsn(ConsignmentNote $csn): ?array
    {
        return static::ofOrder($csn->quotation);
    }

    /** A bill is marked only when every order on it is voided: a bill that also bills a live order is not cancelled. */
    public static function ofInvoice(Invoice $invoice): ?array
    {
        $orders = $invoice->quotations()->get();
        if ($orders->isEmpty() && $invoice->quotation) {
            $orders = collect([$invoice->quotation]);
        }

        if ($orders->isEmpty() || $orders->contains(fn (Quotation $order) => $order->voided_at === null)) {
            return null;
        }

        $mark = static::ofOrder($orders->sortByDesc('voided_at')->first());

        // a bill that stays as issued (a Credit Note was made for the rest, client 16 Dec 2026) keeps its own amounts:
        // the fee is the bill's only amount when the bill was cancelled or brought down to the fee
        if ($mark && $mark['fee'] && $invoice->status !== \App\Enums\InvoiceStatus::Cancelled->value && abs((float) $invoice->total_amount - (float) $mark['fee']) >= 0.005) {
            $mark['fee'] = null;
        }

        return $mark;
    }
}
