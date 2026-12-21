<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\RecordCodHandIn;
use App\Domains\Billing\Models\CodHandIn;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentVoucher;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Actions\CompleteDelivery;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Enums\CsnStatus;
use App\Filament\Pages\CodReconciliation;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Filament\Resources\PaymentVoucherResource\Pages\ListPaymentVouchers;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * COD hand-in (client, via user 19 Dec 2026): the CSNs the lorries bring back are scanned, grouped by lorry, and the
 * money of each lorry keyed in; a shortage makes a Payment Voucher, more than the total is refused; one record a
 * lorry with a PDF. A Payment Voucher can also be made by hand.
 */
class CodHandInTest extends TestCase
{
    use RefreshDatabase;

    public function test_csns_are_scanned_by_lorry_and_a_shortage_makes_a_payment_voucher(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $admin->forceFill(['sa_location_id' => $at->id])->save();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $lorries = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->limit(2)->get();
        $this->assertCount(2, $lorries);
        $driver = Driver::query()->firstOrFail();

        $codCsn = function (Lorry $lorry, float $price) use ($customer, $admin, $kl, $company): ConsignmentNote {
            $pair = ['order_type' => 'cod', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Testville', 'service_type' => 'pickup',
                'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => $price]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            ConsignmentNoteResource::runAssignAndSubsheets($csn, ['lorry_id' => $lorry->id], notify: false);

            return $csn->fresh();
        };

        // lorry 1: two CSNs (one the driver marked delivered, one not); lorry 2: one CSN
        $a = $codCsn($lorries[0], 300);
        $b = $codCsn($lorries[0], 200);
        $c = $codCsn($lorries[1], 150);
        app(CompleteDelivery::class)->execute($a->deliveryOrder, $driver, ['cod_amount_collected' => (float) $a->total_amount], $admin);
        $dueOne = round((float) $a->total_amount + (float) $b->total_amount, 2);
        $dueTwo = round((float) $c->total_amount, 2);

        // a CSN that is not COD, or an unknown number, is refused
        try {
            RecordCodHandIn::lookup('NOT-A-CSN', $company->id);
            $this->fail('An unknown number was taken.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not a CSN', $e->getMessage());
        }

        $page = Livewire::test(CodReconciliation::class)
            ->assertOk()
            ->assertSee('Lorry hand-ins')
            ->call('openHandIn');

        foreach ([$a, $b, $c, $a] as $csn) {
            $page->set('scanInput', $csn->number)->call('scanCsn');
        }

        // the same CSN twice is told, and the three are grouped under their two lorries
        $page->assertSet('scanError', $a->number.' is already scanned.');
        $groups = $page->instance()->handInGroups();
        $this->assertCount(2, $groups);
        $this->assertSame($dueOne, $groups['L'.$lorries[0]->id]['due']);
        $this->assertCount(2, $groups['L'.$lorries[0]->id]['rows']);

        // more than the lorry should bring: refused, nothing saved
        $page->set('lorryInput.L'.$lorries[0]->id, ['received' => (string) ($dueOne + 50), 'driver_id' => (string) $driver->id])
            ->set('lorryInput.L'.$lorries[1]->id, ['received' => (string) $dueTwo, 'driver_id' => (string) $driver->id])
            ->call('saveHandIn');
        $this->assertStringContainsString('check the amount', (string) $page->get('scanError'));
        $this->assertSame(0, CodHandIn::query()->withoutGlobalScopes()->count());

        // lorry 1 is RM 100 short, lorry 2 in full: two records, one Payment Voucher of RM 100, the PDF shown
        $page->set('lorryInput.L'.$lorries[0]->id.'.received', (string) ($dueOne - 100))
            ->set('lorryInput.L'.$lorries[1]->id.'.method', 'bank_in')
            ->call('saveHandIn');
        $page->assertSet('scanError', null);
        $this->assertNotNull($page->get('handInPdf'));
        // the PDF opens; each CSN line has its own date, route and consignor / consignee (client, 22 Dec 2026)
        $this->get($page->get('handInPdf'))->assertOk()->assertHeader('content-type', 'application/pdf');

        $records = CodHandIn::query()->withoutGlobalScopes()->orderBy('id')->get();
        $this->assertCount(2, $records);
        $this->assertSame($records[0]->session_code, $records[1]->session_code);
        $this->assertSame([2, $dueOne, round($dueOne - 100, 2), 100.0], [$records[0]->csn_count, (float) $records[0]->expected_amount, (float) $records[0]->received_amount, (float) $records[0]->shortage_amount]);
        $this->assertSame([1, 0.0, null], [$records[1]->csn_count, (float) $records[1]->shortage_amount, $records[1]->payment_voucher_id]);

        $voucher = PaymentVoucher::query()->withoutGlobalScopes()->findOrFail($records[0]->payment_voucher_id);
        $this->assertSame([100.0, $driver->id, $records[0]->id], [(float) $voucher->amount, (int) $voucher->driver_id, (int) $voucher->cod_hand_in_id]);
        $this->assertSame(1, PaymentVoucher::query()->withoutGlobalScopes()->count());

        // Daily COD Closing report (client, 22 Dec 2026): lorry 1 paid cash, lorry 2 banked in
        $this->assertSame(['cash', 'bank_in'], [$records[0]->method, $records[1]->method]);
        $report = Livewire::withQueryParams(['report' => 'cod_closing'])->test(\App\Filament\Pages\ReportDetail::class)
            ->assertOk()->assertSee($records[0]->lorry_no)->assertSee('Bank in');
        $summary = $report->instance()->closingSummary();
        $this->assertSame(
            [['Cash', 1, round($dueOne - 100, 2)], ['Bank in', 1, (float) $records[1]->received_amount], ['Short (Payment Voucher)', 1, 100.0]],
            array_map(fn ($g) => [$g['label'], $g['count'], $g['amount']], $summary['groups']),
        );
        $this->assertSame([2, round($dueOne - 100 + (float) $records[1]->received_amount, 2)], [$summary['count'], $summary['total']]);
        $this->get($report->instance()->closingPdfUrl())->assertOk()->assertHeader('content-type', 'application/pdf');
        $html = view('pdf.cod-closing', \App\Http\Controllers\Admin\CashBillClosingPdfController::codData(null, now()->toDateString(), now()->toDateString()))->render();
        $this->assertStringContainsString('TOTAL BANK IN', $html);
        $this->assertStringContainsString('TOTAL CASH', $html);
        $this->assertStringContainsString($voucher->number, $html);

        // every CSN is delivered, its COD verified in full under its lorry's record
        foreach ([[$a, $records[0]], [$b, $records[0]], [$c, $records[1]]] as [$csn, $record]) {
            $this->assertSame(CsnStatus::Delivered, $csn->fresh()->status);
            $payment = Payment::query()->where('consignment_note_id', $csn->id)->where('method', 'cod')->firstOrFail();
            $this->assertSame(['reconciled', $record->id, (float) $csn->total_amount], [$payment->reconciliation_status, (int) $payment->cod_hand_in_id, (float) $payment->amount]);
        }

        // a CSN already handed in cannot be scanned again
        $page->call('openHandIn')->set('scanInput', $a->number)->call('scanCsn');
        $this->assertStringContainsString('no COD money to hand in', (string) $page->get('scanError'));

        // the list shows the two lorry rows; the PDFs open
        Livewire::test(CodReconciliation::class)->assertSee($lorries[0]->registration_no)->assertSee($voucher->number)->assertSee('Short RM 100.00');
        $this->get(route('filament.admin.cod-hand-ins.pdf', ['tenant' => $company, 'session' => $records[0]->session_code]))->assertOk();
        $this->get(route('filament.admin.payment-vouchers.pdf', ['tenant' => $company, 'paymentVoucher' => $voucher->id]))->assertOk();

        // a Payment Voucher made by hand, with its PDF
        Livewire::test(ListPaymentVouchers::class)
            ->callAction('newVoucher', ['voucher_date' => now()->toDateString(), 'pay_to' => 'Person A', 'amount' => 75.5, 'reason' => 'Toll claim'])
            ->assertHasNoActionErrors();
        $manual = PaymentVoucher::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertSame(['Person A', 75.5, 'Toll claim', null], [$manual->pay_to, (float) $manual->amount, $manual->reason, $manual->driver_id]);
        $this->get(route('filament.admin.payment-vouchers.pdf', ['tenant' => $company, 'paymentVoucher' => $manual->id]))->assertOk();
    }
}
