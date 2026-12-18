<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\RecordOrderCreationPayment;
use App\Domains\Billing\Models\GoodsReturnSlip;
use App\Domains\Billing\Models\RefundNote;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\VoidOrder;
use App\Filament\Resources\ConsignmentNoteResource\Pages\ViewConsignmentNote;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Void order (user, 19 Dec 2026): "Create goods return slip?" on a Cash or COD order makes the slip of each CSN; it goes
 * with the order's Refund Note - on its page and its PDF, which also shows the CSN no. The CSN page has no Goods Return
 * Slip button for such an order.
 */
class VoidOrderGoodsReturnTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_slip_made_on_void_goes_with_the_refund_note(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->forceFill(['charges_sst' => false, 'tax_type' => null])->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $pair = ['order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Testville', 'service_type' => 'pickup',
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 3, 'unit_price' => 100]]];
        $order = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders']->first();
        app(RecordOrderCreationPayment::class)->execute(collect([$order]), ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
        $order = $order->fresh();
        $csn = ConsignmentNote::query()->where('quotation_id', $order->id)->firstOrFail();

        // the Void window offers the slip on a cash order
        $this->assertCount(1, VoidOrder::returnableCsns($order));

        // the reason of the return is asked for
        $this->assertNull(VoidOrder::goodsReturnOf(['goods_return' => false]));
        $return = VoidOrder::goodsReturnOf(['goods_return' => true, 'return_reason' => 'customer_request', 'return_collected_by' => 'Person A']);

        $done = app(VoidOrder::class)->execute($order, $admin, 'customer cancelled', null, true, true, $return);

        $slip = GoodsReturnSlip::query()->where('consignment_note_id', $csn->id)->firstOrFail();
        $this->assertSame([$slip->number], $done['return_slips']);
        $this->assertTrue((bool) $slip->is_full);
        $this->assertSame('Person A', $slip->collected_by);
        $this->assertSame((float) $csn->lines()->firstOrFail()->quantity, (float) $slip->items[0]['quantity']);

        // the Refund Note of the order carries the slip and the CSN no., on its PDF too
        $refund = RefundNote::query()->where('quotation_id', $order->id)->firstOrFail();
        $this->assertSame([$slip->number], $refund->goodsReturnSlips()->pluck('number')->all());
        $this->assertSame([$csn->number], $refund->consignmentNotes()->pluck('number')->all());

        $html = view('pdf.refund-note', ['note' => $refund, 'letterhead' => ['company_name' => 'X', 'reg_no' => null, 'address' => null, 'phone' => null, 'sst_no' => null]])->render();
        $this->assertStringContainsString('CSN no.', $html);
        $this->assertStringContainsString($csn->number, $html);
        $this->assertStringContainsString('Goods returned', $html);
        $this->assertStringContainsString($slip->number, $html);
        // the goods are under the money and above the signing box
        $this->assertTrue(strpos($html, 'Total refund') < strpos($html, 'Goods returned') && strpos($html, 'Goods returned') < strpos($html, 'Please Chop'));
    }

    /** Client's list no. 14: the slip made on a Cash CSN asks Credit Note / Refund Note / cancellation charge; any of them voids the order. */
    public function test_a_cash_slip_on_the_csn_page_asks_and_voids_the_order(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->forceFill(['charges_sst' => false, 'tax_type' => null])->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $make = function () use ($customer, $admin, $kl, $company) {
            $pair = ['order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Testville', 'service_type' => 'pickup',
                'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 300]]];
            $order = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders']->first();
            app(RecordOrderCreationPayment::class)->execute(collect([$order]), ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);

            return ConsignmentNote::query()->where('quotation_id', $order->id)->firstOrFail();
        };

        // nothing chosen: the slip only, the order carries on
        $csn = $make();
        $line = $csn->lines()->firstOrFail();
        Livewire::test(ViewConsignmentNote::class, ['record' => $csn->getRouteKey()])
            ->callAction('goodsReturnSlip', data: ['items' => [$line->id => (float) $line->quantity], 'return_date' => now()->toDateString(), 'reason' => 'damaged'])
            ->assertHasNoActionErrors();
        $this->assertSame(1, GoodsReturnSlip::query()->where('consignment_note_id', $csn->id)->count());
        $this->assertNull($csn->quotation->fresh()->voided_at);

        // a Refund Note and a cancellation charge of RM 50: the order is voided, the note carries the slip
        $csn = $make();
        $line = $csn->lines()->firstOrFail();
        Livewire::test(ViewConsignmentNote::class, ['record' => $csn->getRouteKey()])
            ->callAction('goodsReturnSlip', data: ['items' => [$line->id => (float) $line->quantity], 'return_date' => now()->toDateString(), 'reason' => 'customer_request', 'refund_note' => true, 'charge' => true, 'charge_amount' => 50])
            ->assertHasNoActionErrors();
        $order = $csn->quotation->fresh();
        $this->assertNotNull($order->voided_at);
        $this->assertSame(1, GoodsReturnSlip::query()->where('consignment_note_id', $csn->id)->count());
        $refund = RefundNote::query()->where('quotation_id', $order->id)->firstOrFail();
        $this->assertSame('250.00', (string) $refund->amount);
        $this->assertCount(1, $refund->goodsReturnSlips());

        // Billing > Refund Notes: the note names its slip, and the slips' own table under it has both slips; the one with a Refund Note shows its amount
        Livewire::test(\App\Filament\Resources\RefundNoteResource\Pages\ListRefundNotes::class)->assertOk()->assertSee($refund->goodsReturnSlips()->first()->number);
        Livewire::test(\App\Filament\Widgets\GoodsReturnSlipsTable::class)
            ->assertOk()
            ->assertCountTableRecords(2)
            ->assertSee($refund->number)
            ->assertSee('RM 250.00');

        // a Cash Bill older than 3 days: the Credit Note is compulsory
        $csn = $make();
        $order = $csn->quotation->fresh();
        $this->assertFalse(VoidOrder::creditNoteCompulsory($order));
        \App\Domains\Billing\Models\Invoice::query()->where('quotation_id', $order->id)->update(['created_at' => now()->subDays(4)]);
        $this->assertTrue(VoidOrder::creditNoteCompulsory($order));
        $done = app(VoidOrder::class)->execute($order, $admin, 'customer cancelled', null, false, false);
        $this->assertNotSame([], $done['credit_notes']);
    }

    public function test_a_credit_term_order_is_offered_the_slip_and_the_fee_but_no_refund_note(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->forceFill(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term'])->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Testville', 'service_type' => 'store',
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 3, 'unit_price' => 100]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(\App\Domains\Quotation\Actions\ExpressCounterOrder::class)->execute($records, $admin);

        $order = $records->first()->fresh();
        $csn = ConsignmentNote::query()->where('quotation_id', $order->id)->firstOrFail();
        $this->assertCount(1, VoidOrder::returnableCsns($order));

        // the window: the slip and the cancellation fee, no "Create refund note?"
        $fields = collect(VoidOrder::formSchema($order))->mapWithKeys(fn ($field) => [$field->getName() => $field]);
        $this->assertTrue($fields['goods_return']->isVisible());
        $this->assertTrue($fields['charge']->isVisible());
        $this->assertFalse($fields['refund_note']->isVisible());

        $done = app(VoidOrder::class)->execute($order, $admin, 'customer cancelled', 30.0, false, false, ['reason' => 'customer_request', 'collected_by' => null]);

        // the CSN records the slip; the fee is billed
        $this->assertCount(1, $done['return_slips']);
        $this->assertSame('Returned to customer', \App\Domains\Billing\Actions\CreateGoodsReturnSlip::statusOf($csn));
        $this->assertSame([], $done['refund_notes']);

        // the cancellation charge waits for the month-end invoice: no Other Invoice now
        $this->assertNull($done['charge_invoice']);
        $this->assertSame(30.0, $done['fee_at_month_end']);
        $this->assertSame(0, \App\Domains\Billing\Models\OtherInvoice::query()->count());
        $this->assertSame(30.0, (float) $order->fresh()->void_fee_pending);

        $invoices = app(\App\Domains\Billing\Actions\ConsolidateTermInvoices::class)->execute(now()->format('Y-m'), null, [$order->customer_id]);
        $line = $invoices->flatMap->lines->firstWhere('quotation_id', $order->id);
        $this->assertNotNull($line);
        $this->assertSame(30.0, (float) $line->amount);
        $this->assertStringContainsString('Cancellation charge', $line->description);
        $this->assertNull($order->fresh()->void_fee_pending);

        // billed once only
        $this->assertNull(app(\App\Domains\Billing\Actions\ConsolidateTermInvoices::class)->execute(now()->format('Y-m'), null, [$order->customer_id])->flatMap->lines->firstWhere('quotation_id', $order->id));
    }
}
