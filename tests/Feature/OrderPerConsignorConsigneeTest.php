<?php

namespace Tests\Feature;

use App\Domains\Billing\Models\Invoice;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Domains\Quotation\Models\Quotation;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Each consignor & consignee of Create order is an order of its own (user, 9 Dec 2026): its own order number and
 * its own Cash Bill, not two records and one Cash Bill under one order number.
 */
class OrderPerConsignorConsigneeTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_consignor_and_consignee_blocks_are_two_orders_with_a_cash_bill_each(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['default_order_type' => 'cash', 'is_credit' => false, 'tax_type' => null, 'charges_sst' => false]);
        $to = Location::query()->firstOrCreate(['name' => 'Klang'], ['code' => 'KLANG', 'is_active' => true]);
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Chartered Lorry', 'code' => 'TL10', 'name' => 'Test 10 FT Lorry']);
        UomRateTier::query()->create(['uom_id' => $lorry->id, 'location_id' => $to->id, 'branch_id' => $kl->id, 'min_qty' => 1, 'price' => 500]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(CreateOrder::class)
            ->set('orders.0.form.customer_id', (string) $customer->id)
            ->set('orders.0.form.salesperson_id', (string) $sales->id)
            ->call('addPair');

        foreach (['ZEBRA HARDWARE', 'ACME INDUSTRIES'] as $i => $consignee) {
            $p = 'orders.0.pairs.'.$i.'.';
            $page->set($p.'service_type', 'pickup')
                ->set($p.'consignee_name', $consignee)
                ->set($p.'drop_off_location', 'Lot '.($i + 5).', Jalan Contoh, 41000 Klang')
                ->set($p.'to_location_id', (string) $to->id)
                ->set($p.'customer_do_number', 'DO-'.($i + 1))
                ->set($p.'items.0.kind', Uom::LORRY)
                ->set($p.'items.0.sub_category', 'Chartered Lorry')
                ->set($p.'items.0.catalog_key', 'uom:'.$lorry->id);
        }

        // the Amount summary has a line per consignor & consignee
        $this->assertSame([500.0, 500.0], array_column($page->instance()->orderSummary()['rows'], 'total'));

        $page->call('saveAndPrint')->assertHasNoErrors();

        $orders = Quotation::query()->latest('id')->limit(2)->get()->reverse()->values();
        $this->assertCount(2, $orders);
        $this->assertNotSame($orders[0]->portal_enquiry_id, $orders[1]->portal_enquiry_id);
        $this->assertNotSame($orders[0]->orderNumber(), $orders[1]->orderNumber());

        $bills = Invoice::query()->where('type', 'cash_bill')->orderBy('id')->get();
        $this->assertCount(2, $bills);
        $this->assertSame(['500.00', '500.00'], $bills->map(fn (Invoice $bill) => (string) $bill->total_amount)->all());
        $this->assertSame([[$orders[0]->id], [$orders[1]->id]], $bills->map(fn (Invoice $bill) => $bill->quotations()->pluck('quotations.id')->all())->all());
    }
}
