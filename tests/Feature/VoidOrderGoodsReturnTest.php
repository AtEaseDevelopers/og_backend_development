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
        // one Reason for the void and its slip (end user via user, 24 Dec 2026): the slip's list, no second reason
        $names = collect(VoidOrder::formSchema($order))->map(fn ($field) => $field->getName())->all();
        $this->assertContains('reason', $names);
        $this->assertContains('reason_other', $names);
        $this->assertNotContains('return_reason', $names);
        $window = ['goods_return' => true, 'reason' => 'customer_request', 'return_collected_by' => 'Person A'];
        $return = VoidOrder::goodsReturnOf($window);
        $this->assertSame('customer_request', $return['reason']);
        $this->assertSame('Customer asked for the goods back', VoidOrder::reasonOf($window));
        // Other: the reason is what was typed, for the void and for the slip
        $other = ['goods_return' => true, 'reason' => 'other', 'reason_other' => ' Keyed twice by mistake '];
        $this->assertSame('Keyed twice by mistake', VoidOrder::reasonOf($other));
        $this->assertSame('Keyed twice by mistake', VoidOrder::goodsReturnOf($other)['reason']);
        $this->assertSame('Keyed twice by mistake', GoodsReturnSlip::reasonText('Keyed twice by mistake'));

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

        // a COD order is as a term order (end user via user, 25 Dec 2026): no "Create refund note?", and a Goods
        // Return Slip made on its CSN asks no void questions; a Cash order keeps both
        foreach (['cod' => false, 'cash' => true] as $type => $asked) {
            $made = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [['order_type' => $type] + $pair]], $admin, $kl, $company)['orders'];
            $type === 'cash'
                ? app(RecordOrderCreationPayment::class)->execute($made, ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin)
                : app(\App\Domains\Quotation\Actions\ExpressCounterOrder::class)->execute($made, $admin);
            $other = $made->first()->fresh();
            $otherFields = collect(VoidOrder::formSchema($other))->mapWithKeys(fn ($field) => [$field->getName() => $field]);
            $this->assertSame($asked, $otherFields['refund_note']->isVisible(), $type);
            $this->assertTrue($otherFields['charge']->isVisible(), $type);
            if ($type === 'cod') {
                $this->assertTrue($otherFields['goods_return']->isVisible());
                $this->assertSame([], \App\Filament\Resources\ConsignmentNoteResource\Pages\ViewConsignmentNote::voidQuestions(ConsignmentNote::query()->where('quotation_id', $other->id)->firstOrFail()));
            }
        }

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

    /**
     * Billing > Refund Notes, New refund note (end user via user, 24 Dec 2026): two sections, each on its own or both -
     * the goods returned of a CSN (a Goods Return Slip) and the money paid back (a Refund Note).
     */
    public function test_the_refund_notes_window_makes_a_slip_a_refund_note_or_both(): void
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
        $csn = ConsignmentNote::query()->where('quotation_id', $order->id)->firstOrFail();
        $line = $csn->lines()->firstOrFail();
        // half of the line now, the other half later
        $half = round((float) $line->quantity / 2, 3);
        $make = fn (array $data, bool $return, bool $refund) => \App\Filament\Resources\RefundNoteResource\Pages\ListRefundNotes::createReturnAndRefund(
            ['customer_id' => $customer->id, 'consignment_note_id' => $csn->id, ...$data], $return, $refund, $admin, $kl);

        // the goods only: half of the goods, a reason from the list - a slip, no refund note, the order is not voided
        [$slip, $note] = $make(['items' => [$line->id => $half], 'reason' => 'damaged', 'collected_by' => 'Person A', 'return_remarks' => 'Box torn'], true, false);
        $this->assertNull($note);
        $this->assertSame('Goods damaged', $slip->reasonLabel());
        $this->assertSame('Person A', $slip->collected_by);
        $this->assertSame($half, (float) $slip->items[0]['quantity']);
        $this->assertFalse((bool) $slip->is_full);
        $this->assertSame(0, RefundNote::query()->count());
        $this->assertNull($order->fresh()->voided_at);

        // the money only: a draft refund note of the CSN's order, no new slip
        [$none, $note] = $make(['amount' => 50, 'remarks' => 'Goodwill'], false, true);
        $this->assertNull($none);
        $this->assertSame(50.0, (float) $note->amount);
        $this->assertSame($order->id, (int) $note->quotation_id);
        $this->assertSame(1, GoodsReturnSlip::query()->count());
        // the note shows the goods returned of its order
        $this->assertSame([$slip->number], $note->goodsReturnSlips()->pluck('number')->all());

        // both, the reason typed (Other): the rest of the goods and RM 200
        [$second, $both] = $make(['items' => [$line->id => $half], 'reason' => 'other', 'reason_other' => 'Customer closed for the day', 'amount' => 200, 'remarks' => 'Returned'], true, true);
        $this->assertSame('Customer closed for the day', $second->reasonLabel());
        $this->assertTrue((bool) $second->is_full);
        $this->assertSame(200.0, (float) $both->amount);
        $this->assertSame($order->id, (int) $both->quotation_id);

        // nothing left to return: no half-made pair - the refund note is not made either
        try {
            $make(['items' => [$line->id => $half], 'reason' => 'damaged', 'amount' => 10, 'remarks' => 'x'], true, true);
            $this->fail('A return of more than is left went through.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(2, RefundNote::query()->count());
        }

        // goods without a CSN are refused; a CSN of another customer too
        try {
            \App\Filament\Resources\RefundNoteResource\Pages\ListRefundNotes::createReturnAndRefund(['customer_id' => $customer->id, 'reason' => 'damaged'], true, false, $admin, $kl);
            $this->fail('A goods return without a CSN went through.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Choose the CSN', $e->getMessage());
        }

        // the window itself, on a second order: choosing the CSN fills the customer and the quantities left
        $order2 = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders']->first();
        app(RecordOrderCreationPayment::class)->execute(collect([$order2]), ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
        $csn2 = ConsignmentNote::query()->where('quotation_id', $order2->id)->firstOrFail();
        $line2 = $csn2->lines()->firstOrFail();
        $page = \App\Filament\Resources\RefundNoteResource\Pages\ListRefundNotes::class;

        // neither section chosen: nothing is made
        \Livewire\Livewire::test($page)
            ->assertSuccessful()
            ->mountAction('newRefundNote')
            ->assertSee('Return goods?')
            ->assertSee('Refund money?')
            ->setActionData(['customer_id' => $customer->id])
            ->callMountedAction();
        $this->assertSame(2, GoodsReturnSlip::query()->count());
        $this->assertSame(2, RefundNote::query()->count());

        // Return goods + Refund money in one go
        \Livewire\Livewire::test($page)
            ->mountAction('newRefundNote')
            ->setActionData(['consignment_note_id' => $csn2->id])
            ->assertActionDataSet(['customer_id' => $customer->id])
            ->assertSet('mountedActionsData.0.items.'.$line2->id, fn ($left): bool => (float) $left === (float) $line2->quantity)
            ->setActionData(['goods_return' => true, 'reason' => 'refused', 'collected_by' => 'Person A', 'refund' => true, 'amount' => 30, 'remarks' => 'Refused at the door'])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $slip2 = GoodsReturnSlip::query()->where('consignment_note_id', $csn2->id)->firstOrFail();
        $this->assertSame('Consignee refused the goods', $slip2->reasonLabel());
        $this->assertTrue((bool) $slip2->is_full);
        $this->assertSame(30.0, (float) RefundNote::query()->where('quotation_id', $order2->id)->firstOrFail()->amount);

        // Return goods without a reason is not accepted
        \Livewire\Livewire::test($page)
            ->mountAction('newRefundNote')
            ->setActionData(['customer_id' => $customer->id, 'goods_return' => true])
            ->callMountedAction()
            ->assertHasActionErrors(['consignment_note_id', 'reason']);
    }
}
