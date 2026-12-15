<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\RecordOrderCreationPayment;
use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\CustomerCredit;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\OtherInvoice;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\VoidOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Void order (client, 16 Dec 2026): the user chooses a Credit Note or not, and a cancellation fee or not. Bill RM 300
 * paid, fee RM 50: with a Credit Note the bill stays RM 300 and the note is RM 250; without, the bill becomes RM 50
 * "Cancellation Fee". Either way RM 250 is the customer's (refund or extra money). No fee: a Credit Note for all of
 * it, or the bill voided.
 */
class VoidOrderCancellationFeeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_fee_stays_on_the_bill_with_or_without_a_credit_note(): void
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

        // an order of RM 300, paid: its Cash Bill and CSN
        $paid = function () use ($customer, $admin, $kl, $company) {
            $pair = ['order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'pickup',
                'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 300]]];
            $order = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders']->first();
            app(RecordOrderCreationPayment::class)->execute(collect([$order]), ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
            $this->assertSame('300.00', (string) Invoice::query()->where('quotation_id', $order->id)->where('type', 'cash_bill')->firstOrFail()->total_amount);

            return $order->fresh();
        };
        $bill = fn ($order) => Invoice::query()->where('quotation_id', $order->id)->where('type', 'cash_bill')->firstOrFail();
        $extra = fn ($order) => (float) CustomerCredit::query()->where('quotation_id', $order->id)->sum('amount');

        // 1. with a Credit Note, fee RM 50: the bill stays RM 300, the note is RM 250 and names the fee
        $order = $paid();
        app(VoidOrder::class)->execute($order, $admin, 'customer cancelled', 50.0, true, false);
        $this->assertSame('300.00', (string) $bill($order)->total_amount);
        $note = CreditNote::query()->where('invoice_id', $bill($order)->id)->firstOrFail();
        $this->assertSame('250.00', (string) $note->total_amount);
        $this->assertStringContainsString('Cancellation fee RM 50.00', (string) $note->reason);
        $this->assertSame(250.0, $extra($order));

        // 2. without a Credit Note, fee RM 50: the bill becomes RM 50, its only item the Cancellation Fee
        $order = $paid();
        app(VoidOrder::class)->execute($order, $admin, 'customer cancelled', 50.0, false, false);
        $this->assertSame('50.00', (string) $bill($order)->total_amount);
        $this->assertSame(['Cancellation Fee'], $bill($order)->lines()->pluck('description')->all());
        $this->assertSame('paid', (string) $bill($order)->status);
        $this->assertSame(0, CreditNote::query()->where('invoice_id', $bill($order)->id)->count());
        $this->assertSame(250.0, $extra($order));

        // 3. no fee, with a Credit Note: all of it
        $order = $paid();
        app(VoidOrder::class)->execute($order, $admin, 'customer cancelled', null, true, false);
        $this->assertSame('300.00', (string) CreditNote::query()->where('invoice_id', $bill($order)->id)->firstOrFail()->total_amount);
        $this->assertSame(300.0, $extra($order));

        // 4. no fee, no Credit Note: the bill is voided
        $order = $paid();
        app(VoidOrder::class)->execute($order, $admin, 'customer cancelled', null, false, false);
        $this->assertSame('cancelled', (string) $bill($order)->status);
        $this->assertSame(300.0, $extra($order));

        // the fee is on the bill: no separate invoice for it
        $this->assertSame(0, OtherInvoice::query()->withoutGlobalScopes()->count());
    }
}
