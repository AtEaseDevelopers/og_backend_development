<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\Models\EmployeeLoan;
use App\Domains\Billing\Models\PaymentVoucher;
use App\Http\Controllers\Controller;
use App\Support\CurrentCompany;
use App\Support\Permissions;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Payment Voucher PDF (a COD shortage: the order should have brought RM 1,000, the driver handed over RM 900, the
 * RM 100 is the voucher) and the Employee Loans list as Excel (user, 10 Dec 2026).
 */
class PaymentVoucherController extends Controller
{
    public function pdf(string $tenant, int|string $paymentVoucher): Response
    {
        $voucher = PaymentVoucher::query()
            ->with(['driver', 'sourceBranch', 'company.branch', 'payment.quotation.portalEnquiry', 'payment.consignmentNote', 'payment.customer', 'employeeLoan', 'codHandIn.payments.consignmentNote' => fn ($q) => $q->withoutGlobalScopes()])
            ->findOrFail($paymentVoucher);
        $this->authorise($voucher->company_id);

        return Pdf::loadView('pdf.payment-voucher', [
            'voucher' => $voucher,
            'letterhead' => GoodsReturnPdfController::letterhead($voucher),
        ])->setPaper('a4')->stream($voucher->number.'.pdf');
    }

    /** The loans of the open company, every row, with column widths that fit the values. */
    public function loansExcel(string $tenant): Response
    {
        $this->authorise(null);

        $loans = EmployeeLoan::query()
            ->with(['paymentVoucher:id,number', 'creator:id,name'])
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->orderBy('loan_date')->orderBy('id')
            ->get();

        $headers = ['Date', 'Driver', 'Reason', 'Payment voucher', 'Loan (RM)', 'Paid back (RM)', 'Balance (RM)', 'Remarks', 'Recorded by'];
        $rows = $loans->map(fn (EmployeeLoan $loan) => [
            $loan->loan_date?->format('d/m/Y') ?? '',
            (string) $loan->employee_name,
            (string) ($loan->reason ?? ''),
            (string) ($loan->paymentVoucher?->number ?? ''),
            (float) $loan->amount,
            (float) $loan->repaid_amount,
            $loan->balance(),
            (string) ($loan->remarks ?? ''),
            (string) ($loan->creator?->name ?? ''),
        ])->all();
        $rows[] = ['', 'TOTAL', '', '', round((float) $loans->sum('amount'), 2), round((float) $loans->sum('repaid_amount'), 2), round((float) $loans->sum(fn (EmployeeLoan $loan) => $loan->balance()), 2), '', ''];

        return $this->excel('Subcon Loans', $headers, $rows);
    }

    /** The Advance list of the open company as Excel (user, 12 Dec 2026). */
    public function advancesExcel(string $tenant): Response
    {
        $this->authorise(null);

        $advances = \App\Domains\Billing\Models\DriverAdvance::query()
            ->with(['creator:id,name'])
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->orderBy('advance_date')->orderBy('id')
            ->get();

        $headers = ['Date', 'Driver', 'Reason', 'Paid by', 'Reference no.', 'Advance (RM)', 'Paid back (RM)', 'Balance (RM)', 'Remarks', 'Recorded by'];
        $rows = $advances->map(fn ($advance) => [
            $advance->advance_date?->format('d/m/Y') ?? '',
            (string) $advance->driver_name,
            (string) ($advance->reason ?? ''),
            (string) (\App\Domains\Billing\Models\DriverAdvance::PAID_BY[$advance->paid_by] ?? ($advance->paid_by ?? '')),
            (string) ($advance->reference ?? ''),
            (float) $advance->amount,
            (float) $advance->repaid_amount,
            $advance->balance(),
            (string) ($advance->remarks ?? ''),
            (string) ($advance->creator?->name ?? ''),
        ])->all();
        $rows[] = ['', 'TOTAL', '', '', '', round((float) $advances->sum('amount'), 2), round((float) $advances->sum('repaid_amount'), 2), round((float) $advances->sum(fn ($advance) => $advance->balance()), 2), '', ''];

        return $this->excel('Advance', $headers, $rows);
    }

    /** Rows as an Excel file: bold headers and last (total) row, money as 0.00, columns as wide as their values. */
    private function excel(string $name, array $headers, array $rows): Response
    {
        // each column as wide as its longest value (between 10 and 60 characters)
        $options = new Options();

        foreach ($headers as $i => $header) {
            $longest = max(mb_strlen($header), ...array_map(fn (array $row) => mb_strlen(is_float($row[$i]) ? number_format($row[$i], 2) : (string) $row[$i]), $rows));
            $options->setColumnWidth(min(60, max(10, $longest + 3)), $i + 1);
        }

        $path = tempnam(sys_get_temp_dir(), 'og-loans-').'.xlsx';
        $writer = new Writer($options);
        $writer->openToFile($path);
        $bold = (new Style())->setFontBold();
        $money = (new Style())->setFormat('#,##0.00');
        $writer->addRow(Row::fromValues($headers, $bold));

        foreach ($rows as $n => $row) {
            $last = $n === count($rows) - 1;
            $cells = array_map(fn ($value) => is_float($value)
                ? \OpenSpout\Common\Entity\Cell::fromValue($value, $last ? (new Style())->setFormat('#,##0.00')->setFontBold() : $money)
                : \OpenSpout\Common\Entity\Cell::fromValue($value, $last ? $bold : null), $row);
            $writer->addRow(new Row($cells));
        }

        $writer->close();

        return response()->download($path, $name.' - '.now()->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /** Signed in, may see billing, and the record is of the company being worked in. */
    private function authorise(?int $companyId): void
    {
        abort_unless(Filament::auth()->user(), 403);
        abort_unless(Permissions::allows('billing.view'), 403);

        $tenant = Filament::getTenant() ?? CurrentCompany::get();
        abort_if($tenant && $companyId && (int) $companyId !== (int) $tenant->getKey(), 404);
    }
}
