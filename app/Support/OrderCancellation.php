<?php

namespace App\Support;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Quotation\Models\Quotation;
use App\Models\User;

/**
 * A voided order's documents say so (client, via user 14 Dec 2026): the word CANCELLATION beside the title and a box
 * with the reason, when and by whom - on the order's PDF, its CSNs, its Cash Bill / invoice and its proforma invoice.
 * Black only, no filled colour (printed by the client). Views: pdf.partials.cancellation-mark / cancellation-box.
 */
class OrderCancellation
{
    /** @return array{reason: string, at: string, by: string}|null null: the order is not voided */
    public static function ofOrder(?Quotation $order): ?array
    {
        if (! $order || $order->voided_at === null) {
            return null;
        }

        return [
            'reason' => trim((string) $order->void_reason) ?: '—',
            'at' => $order->voided_at->format('d/m/Y g:i A'),
            'by' => ($order->voided_by ? User::query()->whereKey($order->voided_by)->value('name') : null) ?: '—',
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

        return static::ofOrder($orders->sortByDesc('voided_at')->first());
    }
}
