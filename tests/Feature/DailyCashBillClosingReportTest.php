<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\RecordOrderCreationPayment;
use App\Domains\Billing\Models\Invoice;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Filament\Pages\ReportDetail;
use App\Filament\Pages\ReportsHub;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Daily Cash Bill Closing (client, 22 Dec 2026): the Cash Bill payments of the day with the totals of cash, bank in
 * and eWallet. Dummy names only.
 */
class DailyCashBillClosingReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_closing_lists_the_days_cash_bill_payments_and_totals_them_by_cash_bank_in_and_ewallet(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $bills = [];
        foreach ([['cash', 10], ['cash', 20], ['ewallet', 30], ['bank_transfer', 40], ['cheque', 50]] as [$method, $price]) {
            $pair = ['order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'pickup',
                'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => $price]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(RecordOrderCreationPayment::class)->execute($records, ['method' => $method, 'payment_date' => now()->toDateString(), 'reference' => 'REF'.$price], $admin);
            $bills[$price] = Invoice::query()->where('quotation_id', $records->first()->id)->where('type', 'cash_bill')->firstOrFail();
        }

        $this->assertArrayHasKey('cash_bill_closing', ReportsHub::REPORTS);

        $page = Livewire::withQueryParams(['report' => 'cash_bill_closing'])->test(ReportDetail::class)
            ->assertOk()
            ->assertSee('Bank in')
            ->assertSee('eWallet');
        foreach ($bills as $bill) {
            $page->assertSee($bill->number);
        }

        // the eleven columns the accounts team asked for, and no other (user, 25 Dec 2026)
        $wanted = ['Issue Date', 'Issue Time', 'CB No.', 'CSN No.', 'DO No.', 'Payment Method', 'Billing Customer Name', 'Transport Charges', 'SST', 'Rounding', 'Total'];
        $this->assertSame($wanted, array_values(array_map(fn ($column) => $column->getLabel(), $page->instance()->getTable()->getColumns())));
        $row = (fn () => $this->flattenRow(\App\Domains\Billing\Models\Payment::query()->where('reference', 'REF40')->firstOrFail(), 'cash_bill_closing'))->call($page->instance());
        $this->assertSame($wanted, array_keys($row));
        $this->assertSame([$bills[40]->number, now()->format('d/m/Y'), 'Online Transfer', (float) $bills[40]->total_amount], [$row['CB No.'], $row['Issue Date'], $row['Payment Method'], (float) $row['Total']]);
        $this->assertMatchesRegularExpression('/^\d\d:\d\d$/', (string) $row['Issue Time']);
        $this->assertNotSame('', (string) $row['CSN No.']);
        // Issue Date and Issue Time are the day and time the money was received, not the bill's (client, 26 Dec 2026)
        $paid40 = \App\Domains\Billing\Models\Payment::query()->where('reference', 'REF40')->firstOrFail();
        \Illuminate\Support\Facades\DB::table('invoices')->where('id', $bills[40]->id)->update(['invoice_date' => now()->subDays(4)->toDateString(), 'created_at' => now()->subDays(4)->setTime(10, 30)]);
        \Illuminate\Support\Facades\DB::table('payments')->where('id', $paid40->id)->update(['created_at' => now()->setTime(15, 15)]);
        $later = (fn () => $this->flattenRow($paid40->fresh(), 'cash_bill_closing'))->call($page->instance());
        $this->assertSame([now()->format('d/m/Y'), '15:15'], [$later['Issue Date'], $later['Issue Time']]);

        $summary = $page->instance()->closingSummary();
        $amount = fn (int ...$prices) => round(collect($prices)->sum(fn ($p) => (float) $bills[$p]->total_amount), 2);
        $this->assertSame(
            [['Cash', 2, $amount(10, 20)], ['Bank in', 2, $amount(40, 50)], ['eWallet', 1, $amount(30)]],
            array_map(fn ($g) => [$g['label'], $g['count'], $g['amount']], $summary['groups']),
        );
        $this->assertSame([5, $amount(10, 20, 30, 40, 50)], [$summary['count'], $summary['total']]);

        // one branch of Master Data > Branches: the bills whose CSN is of that branch
        $location = \App\Domains\MasterData\Models\SaLocation::query()->create(['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'TV', 'name' => 'Testville Warehouse', 'csn_prefix' => 'TV', 'is_active' => true]);
        \App\Domains\Quotation\Models\Quotation::query()->update(['sa_location_id' => null]);
        \App\Domains\Quotation\Models\Quotation::query()->whereKey($bills[30]->quotation_id)->update(['sa_location_id' => $location->id]);
        $page->set('data.sa_location_id', $location->id);
        $this->assertSame([1, $amount(30)], [$page->instance()->closingSummary()['count'], $page->instance()->closingSummary()['total']]);
        $page->set('data.sa_location_id', null);

        // the PDF of the same day, in a new tab
        $url = $page->instance()->closingPdfUrl();
        $this->assertStringContainsString('/reports/cash-bill-closing/pdf', $url);
        $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $html = view('pdf.cash-bill-closing', \App\Http\Controllers\Admin\CashBillClosingPdfController::data($company, $kl->id, null, now()->toDateString(), now()->toDateString()))->render();
        foreach ($bills as $bill) {
            $this->assertStringContainsString($bill->number, $html);
        }
        foreach ($wanted as $label) {
            $this->assertStringContainsString('>'.$label.'</th>', $html);
        }
        $this->assertSame(count($wanted), substr_count(\Illuminate\Support\Str::between($html, '<thead>', '</thead>'), '<th'));
        $this->assertStringContainsString('Bank in', $html);
        $this->assertStringContainsString(number_format($amount(10, 20, 30, 40, 50), 2), $html);

        // Daily Total Cash Receipt Report (accounts): the Cash Bills by branch, the COD hand-ins, one summary
        \App\Domains\Billing\Models\CodHandIn::query()->create(['session_code' => 'T1', 'company_id' => $company->id, 'source_branch_id' => $kl->id, 'lorry_no' => 'TEST 1', 'csn_count' => 3, 'expected_amount' => 100, 'received_amount' => 90, 'method' => 'cash', 'shortage_amount' => 10]);
        \App\Domains\Billing\Models\CodHandIn::query()->create(['session_code' => 'T1', 'company_id' => $company->id, 'source_branch_id' => $kl->id, 'lorry_no' => 'TEST 2', 'csn_count' => 2, 'expected_amount' => 60, 'received_amount' => 60, 'method' => 'bank_in', 'shortage_amount' => 0]);
        $total = Livewire::withQueryParams(['report' => 'total_cash_receipt'])->test(ReportDetail::class)
            ->assertOk()
            ->assertSee('1. CASH BILLS (by branch)')
            ->assertSee('TV - Testville Warehouse')
            ->assertSee('TEST 2')
            ->assertSee('TOTAL RECEIVED');
        $receipt = $total->instance()->totalReceipt();
        $this->assertSame(['Cash', 'Bank in', 'eWallet'], array_values($receipt['columns']));
        $this->assertSame(['No branch', 'TV - Testville Warehouse'], array_column($receipt['bills'], 'label'));
        $this->assertSame([4, 1], array_column($receipt['bills'], 'count'));
        $this->assertSame([$amount(10, 20), $amount(40, 50), $amount(30), $amount(10, 20, 30, 40, 50)], [$receipt['bills_total']['cash'], $receipt['bills_total']['bank'], $receipt['bills_total']['ewallet'], $receipt['bills_total']['total']]);
        $this->assertSame([5, 90.0, 60.0, 150.0], [$receipt['cod_total']['count'], $receipt['cod_total']['cash'], $receipt['cod_total']['bank'], $receipt['cod_total']['total']]);
        $this->assertSame(
            [round($amount(10, 20) + 90, 2), round($amount(40, 50) + 60, 2), $amount(30), round($amount(10, 20, 30, 40, 50) + 150, 2)],
            [$receipt['grand']['cash'], $receipt['grand']['bank'], $receipt['grand']['ewallet'], $receipt['grand']['total']],
        );
        $this->assertStringContainsString('/reports/total-cash-receipt/pdf', $total->instance()->closingPdfUrl());
        $this->get($total->instance()->closingPdfUrl())->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame('TOTAL RECEIVED', collect(\App\Support\DailyCashReceipt::csvRows($receipt))->last()[0]);

        // another day: nothing
        $page->set('data.period', ['from' => now()->subDays(3)->toDateString(), 'until' => now()->subDays(2)->toDateString()]);
        $this->assertSame(0, $page->instance()->closingSummary()['count']);

        // the other reports have no totals
        $this->assertNull(Livewire::withQueryParams(['report' => 'invoices'])->test(ReportDetail::class)->assertOk()->instance()->closingSummary());
    }
}
