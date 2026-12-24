<?php

namespace App\Support;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\ProformaInvoice;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Quotation\Actions\UpdateOrderRecords;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\OrderType;
use App\Http\Controllers\Admin\ConsignmentNotePdfController;
use App\Http\Controllers\Admin\ProformaInvoicePdfController;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * The documents the counter prints for an order, in ONE PDF (client, 23 Nov 2026: one print, no second tab and no
 * "2 copies" to set): by the payment term of each consignor & consignee record -
 * Cash = Cash Bill + CSN · COD = Proforma Invoice + CSN · Credit / Term = CSN twice. Each copy is named above its
 * barcode (client, 26 Nov 2026): the Cash Bill and the Proforma 'CUSTOMER COPY', the CSN beside them 'OFFICE USE'; the
 * Credit / Term CSN 'CUSTOMER USE' and 'OFFICE USE'. Every CSN of the record is in
 * the set. Each document is rendered as its own PDF (same pages and "Page x of y" as on its own) and the pages are
 * put together.
 */
class OrderPrintSet
{
    /** The merger library is installed (composer install); without it the documents open one by one as before. */
    public static function available(): bool
    {
        return class_exists(Fpdi::class);
    }

    /**
     * The live records of the order a record belongs to (every consignor & consignee block of it).
     *
     * @return Collection<int, Quotation>
     */
    public static function recordsOf(Quotation $record): Collection
    {
        $enquiry = $record->portalEnquiry;

        return $enquiry ? UpdateOrderRecords::recordsQuery($enquiry)->get() : collect([$record]);
    }

    /**
     * The documents of the set, in print order; a CSN printed twice is listed twice.
     *
     * @param  iterable<Quotation>  $records
     * @return list<array{label: string, document: Invoice|ProformaInvoice|ConsignmentNote, copy: ?string}>
     */
    public static function documents(iterable $records): array
    {
        $set = [];

        foreach ($records as $record) {
            $record->loadMissing(['invoices', 'proformaInvoice', 'consignmentNotes']);
            $type = $record->orderType();
            $csns = $record->consignmentNotes->sortBy('id');

            if ($type === OrderType::Cash) {
                foreach ($record->invoices->sortBy('id') as $invoice) {
                    $set[] = ['label' => $invoice->documentLabel().' '.$invoice->number, 'document' => $invoice, 'copy' => 'CUSTOMER COPY'];
                }
            } elseif ($type === OrderType::Cod && $record->proformaInvoice) {
                $set[] = ['label' => 'Proforma Invoice '.$record->proformaInvoice->number, 'document' => $record->proformaInvoice, 'copy' => 'CUSTOMER COPY'];
            }

            // Cash / COD: the CSN is the office's (the customer has the bill); Credit / Term: no bill at the counter,
            // the CSN twice - the customer's and the office's
            foreach ($csns as $csn) {
                foreach (static::csnCopies($csn, $type) as $copy) {
                    $set[] = ['label' => 'CSN '.$csn->number, 'document' => $csn, 'copy' => $copy];
                }
            }
        }

        return $set;
    }

    /**
     * The same set, starting from CSNs (Bulk order processing, Ready for CSN): the customer's bill of each CSN, once,
     * then the CSN in its copies.
     *
     * @param  iterable<ConsignmentNote>  $csns
     * @return list<array{label: string, document: Invoice|ProformaInvoice|ConsignmentNote, copy: ?string}>
     */
    public static function documentsOfCsns(iterable $csns): array
    {
        $set = [];
        $seen = [];

        foreach ($csns as $csn) {
            $order = $csn->quotation;
            $type = $order?->orderType();
            $bills = [];

            if ($type === OrderType::Cash) {
                $own = \App\Domains\Billing\Actions\IssueCreditNote::invoiceOf($csn);
                $bills = $own ? [$own] : ($order?->invoices->sortBy('id')->all() ?? []);
            } elseif ($type === OrderType::Cod && $order?->proformaInvoice) {
                $bills = [$order->proformaInvoice];
            }

            foreach ($bills as $bill) {
                if (in_array((string) $bill->status, ['cancelled', 'draft'], true) || isset($seen[$bill::class.'#'.$bill->getKey()])) {
                    continue;
                }

                $seen[$bill::class.'#'.$bill->getKey()] = true;
                $set[] = ['label' => ($bill instanceof ProformaInvoice ? 'Proforma Invoice' : $bill->documentLabel()).' '.$bill->number, 'document' => $bill, 'copy' => 'CUSTOMER COPY'];
            }

            foreach (static::csnCopies($csn, $type) as $copy) {
                $set[] = ['label' => 'CSN '.$csn->number, 'document' => $csn, 'copy' => $copy];
            }
        }

        return $set;
    }

    /**
     * The copies a CSN is printed in, wherever it is opened (client, 18 Dec 2026: every PDF names its copy, not only
     * the counter's print set): Cash / COD - 'OFFICE USE' (the customer has the bill); Credit / Term - page 1
     * 'CUSTOMER USE', page 2 'OFFICE USE'.
     *
     * @return list<string>
     */
    public static function csnCopies(ConsignmentNote $csn, ?OrderType $type = null): array
    {
        $type ??= $csn->quotation?->orderType() ?? match ((string) ($csn->billing_type instanceof \BackedEnum ? $csn->billing_type->value : $csn->billing_type)) {
            'cash_bill', 'cash' => OrderType::Cash,
            'cod' => OrderType::Cod,
            default => null,
        };

        return in_array($type, [OrderType::Cash, OrderType::Cod], true) ? ['OFFICE USE'] : ['CUSTOMER USE', 'OFFICE USE'];
    }

    /**
     * A CSN on its own as one PDF, in its copies (the Preview PDF of a CSN, the bulk print). Without the merger
     * library: its first copy only.
     */
    public static function csnPdf(ConsignmentNote $csn, string $layout = 'stack'): string
    {
        $copies = static::csnCopies($csn);

        if (count($copies) === 1 || ! static::available()) {
            return ConsignmentNotePdfController::build($csn, $layout, $copies[0])->output();
        }

        $merged = new Fpdi;
        $merged->SetAutoPageBreak(false);

        foreach ($copies as $copy) {
            $pages = $merged->setSourceFile(StreamReader::createByString(ConsignmentNotePdfController::build($csn, $layout, $copy)->output()));

            for ($page = 1; $page <= $pages; $page++) {
                $template = $merged->importPage($page);
                $size = $merged->getTemplateSize($template);
                $merged->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $merged->useTemplate($template);
            }
        }

        return $merged->Output('S');
    }

    /**
     * The address of several CSNs in one PDF, each once (client, 26 Nov 2026 - Bulk order processing: the CSNs it
     * created, printed together); null when there is none or the merger is not installed.
     *
     * @param  iterable<int>  $csnIds
     */
    public static function csnsUrl(iterable $csnIds): ?string
    {
        $ids = collect($csnIds)->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values();

        if (! static::available() || $ids->isEmpty()) {
            return null;
        }

        return route('filament.admin.order-print-set', ['tenant' => Filament::getTenant(), 'csns' => $ids->implode(',')]);
    }

    /** "Cash Bill ×1 · CSN ×2" for the banner of the order page. */
    public static function summary(array $documents): string
    {
        return collect($documents)
            ->countBy(fn (array $doc) => match (true) {
                $doc['document'] instanceof ConsignmentNote => 'CSN',
                $doc['document'] instanceof ProformaInvoice => 'Proforma Invoice',
                default => $doc['document']->documentLabel(),
            })
            ->map(fn (int $count, string $name) => $name.' ×'.$count)
            ->implode(' · ');
    }

    /**
     * The address of the set of these records; null when there is nothing to print or the merger is not installed.
     *
     * @param  iterable<Quotation>  $records
     */
    public static function url(iterable $records): ?string
    {
        $records = collect($records);

        if (! static::available() || static::documents($records) === []) {
            return null;
        }

        return route('filament.admin.order-print-set', [
            'tenant' => Filament::getTenant(),
            'records' => $records->pluck('id')->sort()->implode(','),
        ]);
    }

    /**
     * The set as one PDF.
     *
     * @param  list<array{label: string, document: Invoice|ProformaInvoice|ConsignmentNote}>  $documents
     */
    public static function pdf(array $documents): string
    {
        static::room();

        $merged = new Fpdi;
        $merged->SetAutoPageBreak(false);
        $rendered = [];

        foreach ($documents as $entry) {
            $document = $entry['document'];
            $key = $document::class.'#'.$document->getKey().'#'.($entry['copy'] ?? '');
            $rendered[$key] ??= static::render($document, $entry['copy'] ?? null);
            // what the last document needed to be drawn is given back before the next one
            gc_collect_cycles();

            $pages = $merged->setSourceFile(StreamReader::createByString($rendered[$key]));

            for ($page = 1; $page <= $pages; $page++) {
                $template = $merged->importPage($page);
                $size = $merged->getTemplateSize($template);
                $merged->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $merged->useTemplate($template);
            }
        }

        return $merged->Output('S');
    }

    /**
     * Many documents in one file take more memory and time than a page of the system (client, 24 Dec 2026: the set of
     * 11 orders stopped at the server's 128 MB): this request may use up to 512 MB and 5 minutes, where the server
     * lets a request ask for more. A limit that is higher already, or none, is left alone.
     */
    private static function room(): void
    {
        $limit = trim((string) ini_get('memory_limit'));
        $bytes = match (true) {
            $limit === '' || $limit === '-1' => null,
            default => (int) $limit * match (strtolower(substr($limit, -1))) {
                'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1,
            },
        };

        if ($bytes !== null && $bytes < 512 * 1024 ** 2) {
            @ini_set('memory_limit', '512M');
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
    }

    private static function render(Invoice|ProformaInvoice|ConsignmentNote $document, ?string $copy = null): string
    {
        $pdf = match (true) {
            $document instanceof ConsignmentNote => ConsignmentNotePdfController::build($document, 'stack', $copy),
            $document instanceof ProformaInvoice => ProformaInvoicePdfController::build($document, $copy),
            default => PdfPageNumbers::stamp(DocumentPdf::invoice($document, $copy)),
        };

        return $pdf->output();
    }
}
