<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\DropOffMinCharge;
use App\Domains\MasterData\Models\Location;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\UpdateOrderRecords;
use App\Filament\Pages\EditOrder;
use App\Models\User;
use App\Support\OrderMinimumCharge;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Extra charges on an order (client, 21 Dec 2026): forklift, manpower ... a name and an amount keyed on the order,
 * added on top and never counted towards the minimum charge. The client's example: a carton of RM 40 to a jetty
 * (minimum RM 80) with a forklift of RM 50 = 40 + 40 top-up + 50 = RM 130.
 */
class OrderExtraChargesTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_extra_charge_is_added_on_top_and_does_not_count_towards_the_minimum(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        DropOffMinCharge::query()->create(['branch_id' => $kl->id, 'name' => 'Jetty', 'minimum_charge' => 80, 'is_active' => true]);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $order = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [[
            'order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'drop_off_location' => 'Testville', 'service_type' => 'pickup',
            'to_location_id' => Location::query()->firstOrFail()->id, 'drop_off_type' => 'jetty',
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 40]],
            // a row left empty on the page is dropped
            'extra_charges' => [['name' => 'Forklift', 'amount' => 50], ['name' => '', 'amount' => null]],
        ]]], $admin, $kl, $company)['orders']->first()->fresh();

        $line = fn (string $name) => $order->lines()->where('item_name', $name)->first();

        $this->assertSame(40.0, (float) $line(OrderMinimumCharge::LINE)?->line_total, 'the delivery reaches the minimum by itself');
        $this->assertSame(50.0, (float) $line('Forklift')?->line_total);
        $this->assertSame('extra', $line('Forklift')->charge_type);
        $this->assertSame(130.0, (float) $order->subtotal);
        $this->assertSame(['Test Carton'], UpdateOrderRecords::productLines($order)->pluck('item_name')->all(), 'a charge is not a product');

        // Edit order shows it, and a second charge is added there
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->assertOk()
            ->assertSee('Extra charges')
            ->assertSet('orders.0.pairs.0.extra_charges.0.name', 'Forklift')
            ->call('inOrder', 0, 'addExtraCharge', 0)
            ->set('orders.0.pairs.0.extra_charges.1.name', 'Manpower')
            ->set('orders.0.pairs.0.extra_charges.1.amount', 30)
            ->call('save')
            ->assertHasNoErrors();

        $order->refresh();
        $this->assertSame(40.0, (float) $line(OrderMinimumCharge::LINE)?->line_total);
        $this->assertSame(30.0, (float) $line('Manpower')?->line_total);
        $this->assertSame(160.0, (float) $order->subtotal);
    }
}
