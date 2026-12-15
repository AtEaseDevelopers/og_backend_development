<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A duplicated order keeps the prices of the order it was duplicated from (user, 15 Dec 2026): a product priced by
 * hand, with no price list row, came back as 0.
 */
class DuplicateOrderKeepsPricesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_duplicated_order_has_the_prices_of_its_order(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->forceFill(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term', 'charges_sst' => false])->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // an order with a product that has no price list row, priced by hand: 4 x RM 12.50
        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store',
            'items' => [['item_name' => 'Loose cartons', 'uom' => 'Carton', 'line_type' => 'uom', 'quantity' => 4, 'unit_price' => 12.5]]];
        $order = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders']->first();

        $item = 'orders.0.pairs.0.items.0';
        $page = Livewire::withQueryParams(['duplicate' => $order->id])->test(CreateOrder::class)
            ->assertSet("{$item}.item_name", 'Loose cartons')
            ->assertSet("{$item}.manual_price", '12.50')
            ->assertSet("{$item}.line_total", '50.00');
        $this->assertSame(50.0, $page->instance()->pairTotals()['lines'][0][0]);
    }
}
