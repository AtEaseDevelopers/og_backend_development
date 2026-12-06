<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Uom;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use App\Support\Permissions;
use App\Support\QuotationMatrix;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A line total keyed in is kept as keyed (client, 6 Dec 2026): 9 cartons for RM 100 became RM 99.99, the unit price
 * (11.11, 2 decimals) x 9. The total still sums up by itself; one keyed in is accepted until the quantity or the unit
 * price is changed.
 */
class KeyedLineTotalTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_line_total_keyed_in_is_kept(): void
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
        // no SST here: the totals below are the lines'
        $customer->forceFill(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term', 'charges_sst' => false])->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // the page: 9 of a product, the total keyed in as 100 - the unit price shows 11.11, the total stays 100.00
        $item = 'orders.0.pairs.0.items.0';
        $page = Livewire::test(CreateOrder::class)
            ->set('orders.0.form.customer_id', (string) $customer->id)
            ->set("{$item}.kind", Uom::MEASUREMENT)
            ->set("{$item}.sub_category", CreateOrder::OTHER_PRODUCT)
            ->set("{$item}.item_name", 'Loose cartons')
            ->set("{$item}.quantity", 9)
            ->set("{$item}.line_total", '100')
            ->assertSet("{$item}.manual_price", '11.11')
            ->assertSet("{$item}.line_total", '100.00')
            ->assertSet("{$item}.fixed_total", '100.00');
        $this->assertSame(100.0, $page->instance()->pairTotals()['lines'][0][0]);

        // the quantity changed afterwards: it sums up by itself again, 10 x 11.11
        $page->set("{$item}.quantity", 10)
            ->assertSet("{$item}.line_total", '111.10')
            ->assertSet("{$item}.fixed_total", '');
        // and a unit price keyed in sums up too
        $page->set("{$item}.quantity", 9)->set("{$item}.manual_price", '12')
            ->assertSet("{$item}.line_total", '108.00')
            ->assertSet("{$item}.fixed_total", '');

        // saved: the order's line is RM 100.00, and so are the order, its CSN and the CSN's line
        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store',
            'items' => [['item_name' => 'Loose cartons', 'uom' => 'Carton', 'line_type' => 'uom', 'quantity' => 9, 'unit_price' => 11.11, 'fixed_total' => 100.0]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        $order = $records->first()->fresh();
        $line = $order->lines()->where('item_name', 'Loose cartons')->firstOrFail();
        $this->assertSame(['11.11', '100.00', '100.00'], [(string) $line->unit_price, (string) $line->line_total, (string) $line->fixed_total]);
        $this->assertSame('100.00', (string) $order->subtotal);

        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->firstOrFail();
        $this->assertSame('100.00', (string) $csn->lines()->where('item_name', 'Loose cartons')->firstOrFail()->line_total);
        $this->assertSame(100.0, $csn->amountBeforeTax());

        // the lines written again by a page that does not send the total (the order page's pricing table): kept while
        // the product, quantity and unit price are the same
        $columns = $order->destinations()->orderBy('sequence')->pluck('consignee_name')->all();
        $row = fn (float $qty, float $price) => [['item_name' => 'Loose cartons', 'line_type' => 'uom', 'quantity' => $qty, 'prices' => [$columns[0] => $price]]];
        app(QuotationMatrix::class)->sync($order, $columns, $row(9, 11.11));
        $this->assertSame('100.00', (string) $order->lines()->where('item_name', 'Loose cartons')->firstOrFail()->line_total);
        // the quantity changed there: the unit price x the quantity again, and the keyed total is gone
        app(QuotationMatrix::class)->sync($order, $columns, $row(8, 11.11));
        $line = $order->lines()->where('item_name', 'Loose cartons')->firstOrFail();
        $this->assertSame(['88.88', null], [(string) $line->line_total, $line->fixed_total]);

        // a total that divides evenly needs nothing special: 9 for RM 99 is 11.00 x 9
        $this->assertTrue(QuotationMatrix::fixedTotalFits(99.0, 9, 11.0));
        $this->assertFalse(QuotationMatrix::fixedTotalFits(100.0, 9, 12.0));
    }
}
