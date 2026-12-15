<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\RecordOrderCreationPayment;
use App\Domains\Billing\Actions\RelinkExtraMoneyPayments;
use App\Domains\Billing\Models\CustomerCredit;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Billing\Models\Receipt;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Filament\Resources\PaymentSubmissionResource;
use App\Models\User;
use App\Support\OrderStage;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Extra money of a voided order used on a new order (user, 15 Dec 2026, from the client's video): one Cash Bill for
 * the full amount; the money paid now is a payment with its own number; the extra money is no payment of its own -
 * it keeps the payment it came from, whose line of Payment Records lists the new order too.
 */
class ExtraMoneyPaymentRecordTest extends TestCase
{
    use RefreshDatabase;

    public function test_extra_money_is_of_the_payment_it_came_from(): void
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

        $order = function (float $price) use ($customer, $admin, $kl, $company) {
            $pair = ['order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'pickup',
                'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => $price]]];

            return app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        };
        $credit = fn ($first, float $amount) => CustomerCredit::query()->create(['company_id' => $company->id, 'source_branch_id' => $kl->id, 'customer_id' => $customer->id,
            'quotation_id' => $first->id, 'amount' => $amount, 'used_amount' => 0, 'status' => CustomerCredit::OPEN, 'created_by' => $admin->id]);

        // the first order, paid by cash; RM 40 of it is the customer's extra money (as after a void)
        $first = $order(100)->first();
        app(RecordOrderCreationPayment::class)->execute(collect([$first]), ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
        $source = Payment::query()->where('quotation_id', $first->id)->firstOrFail();
        $credit($first, 40);

        // a new order, paid with the RM 40 and the rest by eWallet
        $second = $order(100)->first()->fresh();
        $total = (float) $second->total_amount;
        app(RecordOrderCreationPayment::class)->execute(collect([$second]), ['method' => 'ewallet', 'payment_date' => now()->toDateString(), 'credit' => 40, 'payment_group' => 'g1'], $admin);
        $second->refresh();
        $this->assertTrue($second->isFullyPaid());

        // one Cash Bill, for the full amount
        $bills = Invoice::query()->where('quotation_id', $second->id)->where('type', 'cash_bill')->get();
        $this->assertCount(1, $bills);
        $this->assertSame(number_format($total, 2, '.', ''), (string) $bills->first()->total_amount);

        // the extra money: of the first order's payment, no payment number of its own, out of Payment Records
        $used = PaymentSubmission::query()->where('quotation_id', $second->id)->where('method', 'customer_credit')->firstOrFail();
        $paidNow = PaymentSubmission::query()->where('quotation_id', $second->id)->where('method', 'ewallet')->firstOrFail();
        $this->assertSame($source->id, (int) $used->source_payment_id);
        $this->assertNull($used->payment->receipt);
        $this->assertNotNull($paidNow->payment->receipt?->number);
        $listed = PaymentSubmissionResource::onePerPayment(PaymentSubmission::query())->pluck('id')->all();
        $this->assertNotContains($used->id, $listed);
        $this->assertContains($paidNow->id, $listed);

        // the money paid now: its own line, its own amount
        $this->assertSame(round($total - 40, 2), (float) $paidNow->groupMembers()->sum('amount'));

        // the first payment's line lists the new order too; its total stays its own
        $firstRecord = PaymentSubmission::query()->where('payment_id', $source->id)->firstOrFail();
        $rows = PaymentSubmissionResource::orderRows($firstRecord);
        $this->assertSame([$first->orderNumber(), $second->orderNumber()], array_column($rows, 'order'));
        $this->assertSame((float) $source->amount, (float) collect($rows)->sum('amount'));

        // Order Management: the methods the money was paid with
        $this->assertSame('Cash / eWallet', OrderStage::paymentForOrder($second->fresh(), [])['method']);

        // a record made the old way (its own payment number, Cash Bill and group) is put right
        $third = $order(100)->first()->fresh();
        $credit($first, 30);
        app(RecordOrderCreationPayment::class)->execute(collect([$third]), ['method' => 'cash', 'payment_date' => now()->toDateString(), 'credit' => 30, 'payment_group' => 'g2'], $admin);
        $old = PaymentSubmission::query()->where('quotation_id', $third->id)->where('method', 'customer_credit')->firstOrFail();
        $bill = Invoice::query()->where('quotation_id', $third->id)->where('type', 'cash_bill')->firstOrFail();
        $part = (float) $old->amount;
        // back to the old shape: two bills, a receipt, one group
        $bill->forceFill(['total_amount' => round((float) $bill->total_amount - $part, 2), 'subtotal' => round((float) $bill->subtotal - $part, 2)])->saveQuietly();
        $bill->lines()->first()->forceFill(['amount' => round((float) $bill->total_amount, 2)])->saveQuietly();
        $own = Invoice::query()->create([...$bill->only(['company_id', 'source_branch_id', 'customer_id', 'quotation_id', 'type', 'billing_month', 'status', 'invoice_date', 'due_date']),
            'number' => 'CB-OLD', 'payment_id' => $old->payment_id, 'subtotal' => $part, 'tax_amount' => 0, 'rounding_amount' => 0, 'total_amount' => $part]);
        $own->lines()->create(['quotation_id' => $third->id, 'description' => 'old', 'amount' => $part]);
        $old->payment->forceFill(['invoice_id' => $own->id])->saveQuietly();
        Receipt::query()->create(['number' => 'OR-OLD', 'source_branch_id' => $kl->id, 'payment_id' => $old->payment_id, 'customer_id' => $customer->id, 'amount' => $part, 'type' => 'official']);
        $old->forceFill(['source_payment_id' => null, 'payment_group' => 'g2-'.$customer->id])->saveQuietly();

        $this->assertSame(1, app(RelinkExtraMoneyPayments::class)->execute());
        $this->assertSame($source->id, (int) $old->fresh()->source_payment_id);
        $this->assertNull($old->fresh()->payment_group);
        $this->assertNull(Receipt::query()->where('payment_id', $old->payment_id)->first());
        $bills = Invoice::query()->where('quotation_id', $third->id)->where('type', 'cash_bill')->get();
        $this->assertCount(1, $bills);
        $this->assertSame(number_format((float) $third->total_amount, 2, '.', ''), (string) $bills->first()->total_amount);
        $this->assertSame(0, app(RelinkExtraMoneyPayments::class)->execute());
    }
}
