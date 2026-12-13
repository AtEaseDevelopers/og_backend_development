<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Domains\Quotation\Actions\AmendOrder;
use App\Domains\Quotation\Models\Quotation;
use App\Filament\Pages\CreateOrder;
use App\Filament\Pages\EditOrder;
use App\Filament\Pages\OrderDetail;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Amend a confirmed order (client, 26 Nov 2026): the CSN follows; a Cash order that costs more bills the balance. */
class AmendOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_amended_cash_order_updates_its_csn_and_bills_the_balance(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['default_order_type' => 'cash', 'is_credit' => false, 'tax_type' => null]);
        $to = Location::query()->firstOrCreate(['name' => 'Klang'], ['code' => 'KLANG', 'is_active' => true]);
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Chartered Lorry', 'code' => 'TL10', 'name' => 'Test 10 FT Lorry']);
        UomRateTier::query()->create(['uom_id' => $lorry->id, 'location_id' => $to->id, 'branch_id' => $kl->id, 'min_qty' => 1, 'price' => 500]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // a Cash order confirmed, paid and its CSN created at the counter
        $p = 'orders.0.pairs.0.';
        Livewire::test(CreateOrder::class)
            ->set('orders.0.form.customer_id', (string) $customer->id)
            ->set('orders.0.form.salesperson_id', (string) $sales->id)
            ->set($p.'service_type', 'pickup')
            ->set($p.'consignee_name', 'ZEBRA HARDWARE')
            ->set($p.'drop_off_location', 'Lot 5, Jalan Contoh, 41000 Klang')
            ->set($p.'to_location_id', (string) $to->id)
            ->set($p.'customer_do_number', 'DO-1')
            ->set($p.'items.0.kind', Uom::LORRY)
            ->set($p.'items.0.sub_category', 'Chartered Lorry')
            ->set($p.'items.0.catalog_key', 'uom:'.$lorry->id)
            ->call('saveAndPrint')
            ->assertHasNoErrors();

        $order = Quotation::query()->latest('id')->firstOrFail();
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->firstOrFail();
        $this->assertSame('500.00', (string) $csn->total_amount);
        $this->assertNull(AmendOrder::cashBalance($order));
        $this->assertTrue(AmendOrder::amendable($order));

        // amended: 2 lorries and another consignee - the CSN follows, the balance is RM 500
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->set($p.'items.0.quantity', 2)
            ->set($p.'consignee_name', 'ZEBRA HARDWARE (NEW SITE)')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirectContains('balance=1');

        $csn->refresh();
        $this->assertSame('1000.00', (string) $csn->total_amount);
        $this->assertSame('ZEBRA HARDWARE (NEW SITE)', $csn->consignee_name);
        $this->assertSame(1, ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->count());
        $due = AmendOrder::cashBalance($order->fresh());
        $this->assertSame(500.0, $due['balance']);

        // the order page asks at once; the balance Cash Bill refers to the first one
        $page = Livewire::withQueryParams(['balance' => '1'])->test(OrderDetail::class, ['type' => 'order', 'id' => $order->id])
            ->assertSee('Balance to bill: RM 500.00')
            ->assertSet('defaultAction', 'issueBalanceBill')
            ->callAction('issueBalanceBill')
            ->assertHasNoActionErrors();

        $bills = $order->fresh()->invoices()->where('type', 'cash_bill')->orderBy('id')->get();
        $this->assertCount(2, $bills);
        $this->assertSame('500.00', (string) $bills[1]->total_amount);
        $this->assertStringContainsString('refer to Cash Bill '.$bills[0]->number, $bills[1]->lines()->value('description'));
        $this->assertNull(AmendOrder::cashBalance($order->fresh()));

        // a lower total with the bills within their 3 days (client, via user 14 Dec 2026): no Credit Note, the newest
        // bill is cancelled itself
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->set($p.'items.0.quantity', 1)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(OrderDetail::urlFor('order', $order->id));
        $this->assertSame('500.00', (string) $csn->fresh()->total_amount);
        $this->assertSame(0, \App\Domains\Billing\Models\CreditNote::query()->whereIn('invoice_id', $bills->pluck('id'))->count());
        $this->assertSame('cancelled', $bills[1]->fresh()->status);
        $this->assertSame('500.00', (string) $bills[0]->fresh()->total_amount);

        // the total up again and its balance billed; then the bills older than 3 days and "Create credit note" ticked:
        // a Credit Note for the difference against the newest bill
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])->set($p.'items.0.quantity', 2)->call('save')->assertHasNoErrors();
        Livewire::test(OrderDetail::class, ['type' => 'order', 'id' => $order->id])->callAction('issueBalanceBill')->assertHasNoActionErrors();
        $bills = $order->fresh()->invoices()->where('type', 'cash_bill')->where('status', '!=', 'cancelled')->orderBy('id')->get();
        $this->assertCount(2, $bills);
        \App\Domains\Billing\Models\Invoice::query()->whereIn('id', $bills->pluck('id'))->update(['created_at' => now()->subDays(5)]);

        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->set($p.'items.0.quantity', 1)
            ->set('amendCreditNote', true)
            ->call('save')
            ->assertHasNoErrors();

        $note = \App\Domains\Billing\Models\CreditNote::query()->where('invoice_id', $bills[1]->id)->sole();
        $this->assertSame('500.00', (string) $note->total_amount);
        $this->assertStringContainsString('amended', $note->reason);
        // the order page lists it under Linked records
        Livewire::test(OrderDetail::class, ['type' => 'order', 'id' => $order->id])->assertSee($note->number);
        $this->assertSame(0, \App\Domains\Billing\Models\CreditNote::query()->where('invoice_id', $bills[0]->id)->count());
    }
}
