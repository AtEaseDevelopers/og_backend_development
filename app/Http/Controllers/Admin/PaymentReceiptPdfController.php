<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\Models\PaymentSubmission;
use App\Enums\PaymentSubmissionStatus;
use App\Http\Controllers\Controller;
use App\Support\AmountInWords;
use App\Support\CurrentCompany;
use App\Support\InvoiceDocumentData;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;

/**
 * The Official Receipt of one payment (user, 10 Dec 2026: an "order receive" PDF to print from Payment review; no
 * format was given, so it is the invoice's layout): every order paid with the payment on a line - its CSN, D/O,
 * from / to, consignee, goods and the amount received for it - and the total received.
 */
class PaymentReceiptPdfController extends Controller
{
    public function __invoke(string $tenant, int $paymentSubmission)
    {
        $user = Filament::auth()->user();
        abort_unless($user, 403);

        $record = PaymentSubmission::query()->findOrFail($paymentSubmission);

        $currentTenant = Filament::getTenant() ?? CurrentCompany::get();
        if ($currentTenant && (int) $record->company_id !== (int) $currentTenant->getKey()) {
            abort(404);
        }

        if (method_exists($user, 'canAccessTenant') && $record->company) {
            abort_unless($user->canAccessTenant($record->company), 403);
        }

        // what was received: the approved records of the payment
        $paid = $record->groupMembers()->filter(fn (PaymentSubmission $one) => $one->status === PaymentSubmissionStatus::Approved)->values();
        abort_if($paid->isEmpty(), 404, 'This payment is not approved yet.');

        $data = app(InvoiceDocumentData::class);
        $company = $record->company;
        $branch = $record->branch ?: $company?->branch;
        $customer = $record->customer;
        $first = $paid->first();
        $lines = [];
        $total = 0.0;
        $tax = 0.0;

        foreach ($paid as $one) {
            $order = $one->quotation;
            $amount = (float) $one->amount;
            $share = $order ? InvoiceDocumentData::taxShare((float) $order->tax_amount, (float) $order->total_amount, $amount) : 0.0;
            // the payment of an invoice: the invoice's own lines and its tax
            if ($invoice = $one->invoice) {
                $share = InvoiceDocumentData::taxShare((float) $invoice->tax_amount, (float) $invoice->total_amount, $amount);
            }

            $rows = $invoice ? $data->fromInvoice($invoice)['lines'] : ($one->proformaInvoice ? $data->fromProforma($one->proformaInvoice)['lines'] : []);
            $rows = $rows ?: [['date' => $one->payment_date?->format('d/m/Y') ?? '—', 'csn_number' => (string) ($one->payment?->consignmentNote?->number ?? '—'), 'your_ref' => [(string) ($one->documentNumber() ?? '—')], 'from' => '—', 'to' => '—', 'consignee' => '—', 'items' => []]];

            // the amount received for the order (before its tax) on its first line
            foreach (array_values($rows) as $n => $row) {
                $lines[] = [...$row, 'amount' => $n === 0 ? number_format(round($amount - $share, 2), 2) : ''];
            }

            $total += $amount;
            $tax += $share;
        }

        $numbers = $paid->map(fn (PaymentSubmission $one) => $one->payment?->receipt?->number)->filter()->unique()->values();
        $number = $numbers->first() ?: 'PAYMENT-'.$record->id;

        $document = [
            'letterhead' => [
                'logo_src' => null,
                'company_name' => $company?->name ?: $branch?->company_name ?: 'O&G Transport',
                'reg_no' => $company?->brn ?: $branch?->company_no,
                'address' => $company?->address ?: $branch?->address,
                'phone' => $company?->phone ?: $branch?->phone,
                'email' => $company?->email ?: $branch?->email,
                'sst_no' => ($company?->tin ?: $branch?->sst_no) ?? null,
                'website' => config('app.url'),
            ],
            'meta' => [
                'number' => $number,
                'invoice_date' => $first->payment_date?->format('d/m/Y') ?? now()->format('d/m/Y'),
                'account_no' => $customer?->code ?: '—',
                'order_no' => $paid->map(fn (PaymentSubmission $one) => $one->documentNumber())->filter()->unique()->implode(', '),
                'type' => 'Receipt',
                'title' => 'OFFICIAL RECEIPT',
                // how it was paid, at the right of the title
                'payment_label' => mb_strtoupper((string) ($first->method()?->getLabel() ?? 'PAID')),
                'salesperson' => $first->quotation?->salesperson?->name,
            ],
            'bill_to' => [
                'name' => $customer?->company_name ?: '—',
                'reg_no' => $customer?->brn,
                'address' => $customer?->fullAddress() ?: '—',
                'attention' => $first->quotation?->attention ?: $customer?->attention,
                'phone' => $first->quotation?->customer_pic_phone ?: $customer?->phone,
                'email' => $customer?->email,
            ],
            'lines' => $lines,
            'totals' => $data->totals(round($total, 2), round($tax, 2), round($total - $tax, 2)),
            'amount_in_words' => AmountInWords::ringgit(round($total, 2)),
            'bank_accounts' => config('og.invoice.bank_accounts', []),
            'einvoice_qr' => null,
        ];

        $pdf = Pdf::loadView('pdf.invoice', ['document' => $document, 'meta' => $document['meta']])->setPaper('a4');
        \App\Support\PdfPageNumbers::stamp($pdf);

        return $pdf->stream($number.' Official Receipt.pdf');
    }
}
