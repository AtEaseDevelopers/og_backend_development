<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Filament\Pages\CreateQuotation;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Create quotation: Duplicate is on the drop-off card and copies the whole card - its products and prices - to a
 * drop-off location chosen in a window (user, 1 Dec 2026; it was on each product). No Fixed charge column.
 */
class QuotationDuplicateDropOffTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_drop_off_card_is_duplicated_to_another_location(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $area = fn (string $name) => Location::query()->firstOrCreate(['name' => $name], ['code' => strtoupper($name), 'is_active' => true])->id;
        [$johor, $klang] = [$area('Johor Bahru'), $area('Klang')];

        Uom::query()->where('category', Uom::LORRY)->delete();
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Test Lorry', 'code' => 'TL-10', 'name' => 'Test Lorry 10 FT']);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(CreateQuotation::class)
            ->assertDontSee('Fixed charge (RM)')
            // one drop-off card: Johor Bahru, a lorry at RM 800 (Default) and RM 950 (Hospital)
            ->set('orders.0.pairs.0.to_location_id', (string) $johor)
            ->set('orders.0.pairs.0.items.0.kind', Uom::LORRY)
            ->set('orders.0.pairs.0.items.0.catalog_key', 'uom:'.$lorry->id)
            ->set('orders.0.pairs.0.items.0.special.range_a_from', '1')
            ->set('orders.0.pairs.0.items.0.special.range_a_price', '800')
            ->call('inOrder', 0, 'addDropOffType', 0)
            ->set('orders.0.pairs.1.drop_off_type', 'hospital')
            ->set('orders.0.pairs.1.items.0.special.range_a_from', '1')
            ->set('orders.0.pairs.1.items.0.special.range_a_price', '950');

        $this->assertCount(2, $page->get('orders.0.pairs'));

        // Duplicate asks for the drop-off location of the copy; a location that has a card is not offered
        $page->mountAction('duplicateDropOff', ['order' => 0, 'pair' => 0])
            ->setActionData(['to_location_id' => (string) $klang])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $pairs = $page->get('orders.0.pairs');
        $this->assertCount(4, $pairs);
        // the copy: another card, the same product with both drop-off types and their prices, for Klang
        $this->assertSame([(string) $johor, (string) $johor, (string) $klang, (string) $klang], array_map(fn (array $pair) => (string) $pair['to_location_id'], $pairs));
        $this->assertSame(['default', 'hospital', 'default', 'hospital'], array_column($pairs, 'drop_off_type'));
        $this->assertSame(['800', '950', '800', '950'], array_map(fn (array $pair) => (string) $pair['items'][0]['special']['range_a_price'], $pairs));
        $this->assertNotSame($pairs[0]['pickup_group'], $pairs[2]['pickup_group']);
        $this->assertSame($pairs[2]['pickup_group'], $pairs[3]['pickup_group']);
        $this->assertSame($pairs[2]['product_group'], $pairs[3]['product_group']);
        $this->assertNotSame($pairs[0]['product_group'], $pairs[2]['product_group']);
        $this->assertCount(2, $page->instance()->quoteTree($pairs));

        // a price changed on the copy stays its own
        $page->set('orders.0.pairs.2.items.0.special.range_a_price', '880')
            ->assertSet('orders.0.pairs.0.items.0.special.range_a_price', '800')
            ->assertSee('Drop off 2');

        // each drop-off location has its own minimum, in the box beside the location (client, 6 Dec 2026): Johor Bahru
        // RM 30, Klang RM 50 - every row of a card has its card's, the other card keeps its own
        $page->set('orders.0.pairs.0.drop_off_min', '30')
            ->assertSet('orders.0.pairs.0.items.0.special.drop_off_min_charge', '30')
            ->assertSet('orders.0.pairs.1.items.0.special.drop_off_min_charge', '30')
            ->assertSet('orders.0.pairs.2.items.0.special.drop_off_min_charge', '')
            ->set('orders.0.pairs.2.drop_off_min', '50')
            ->assertSet('orders.0.pairs.3.items.0.special.drop_off_min_charge', '50')
            ->assertSet('orders.0.pairs.1.items.0.special.drop_off_min_charge', '30')
            // a product added to the Klang card takes Klang's minimum
            ->call('inOrder', 0, 'addQuoteProduct', 2);
        $last = count($page->get('orders.0.pairs')) - 1;
        $page->assertSet("orders.0.pairs.{$last}.to_location_id", (string) $klang)
            ->assertSet("orders.0.pairs.{$last}.items.0.special.drop_off_min_charge", '50')
            // cleared: no minimum for that location, the other still has its own
            ->set('orders.0.pairs.2.drop_off_min', '')
            ->assertSet('orders.0.pairs.3.items.0.special.drop_off_min_charge', '')
            ->assertSet('orders.0.pairs.0.items.0.special.drop_off_min_charge', '30');
    }

    /** A box per drop-off type with its quantity rows; Duplicate on a box copies its rows to the next type (user, 2 Dec 2026). */
    public function test_a_drop_off_type_box_has_rows_and_is_duplicated(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $johor = Location::query()->firstOrCreate(['name' => 'Johor Bahru'], ['code' => 'JOHOR BAHRU', 'is_active' => true])->id;
        Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::MEASUREMENT, 'sub_category' => 'Test Crate', 'code' => 'TC-S', 'name' => 'Test Crate · small', 'max_lwh' => 180, 'max_weight' => 300]);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $special = 'orders.0.pairs.0.items.0.special';
        $page = Livewire::test(CreateQuotation::class)
            ->set('orders.0.pairs.0.to_location_id', (string) $johor)
            ->set('orders.0.pairs.0.items.0.kind', Uom::MEASUREMENT)
            ->set('orders.0.pairs.0.items.0.sub_category', 'Test Crate')
            ->assertSee('+ Add row')
            // Default: 1 to 5 = 10, 6 to 10 = 20, 11 to 15 = 25
            ->set("{$special}.range_a_from", '1')->set("{$special}.range_a_to", '5')->set("{$special}.range_a_price", '10')
            ->call('inOrder', 0, 'showRange', 0)
            ->set("{$special}.range_b_from", '6')->set("{$special}.range_b_to", '10')->set("{$special}.range_b_price", '20')
            ->call('inOrder', 0, 'showRange', 0)
            ->set("{$special}.range_c_from", '11')->set("{$special}.range_c_to", '15')->set("{$special}.range_c_price", '25')
            // Duplicate: the same rows for the next drop-off type
            ->call('inOrder', 0, 'duplicateDropOffType', 0);

        $pairs = $page->get('orders.0.pairs');
        $this->assertCount(2, $pairs);
        $this->assertNotSame($pairs[0]['drop_off_type'], $pairs[1]['drop_off_type']);
        $this->assertSame($pairs[0]['product_group'], $pairs[1]['product_group']);
        $rows = fn (array $pair) => array_map(fn (string $l) => [(string) $pair['items'][0]['special']["range_{$l}_from"], (string) $pair['items'][0]['special']["range_{$l}_to"], (string) $pair['items'][0]['special']["range_{$l}_price"]], ['a', 'b', 'c']);
        $this->assertSame([['1', '5', '10'], ['6', '10', '20'], ['11', '15', '25']], $rows($pairs[1]));

        // the copy is its own: its type and prices change, the first box stays; its last row can be taken off
        $page->set('orders.0.pairs.1.drop_off_type', 'supermarket')
            ->set('orders.0.pairs.1.items.0.special.range_a_price', '12')
            ->assertSet("{$special}.range_a_price", '10')
            ->assertSet('orders.0.pairs.1.items.0.special.range_c_price', '25')
            ->call('inOrder', 0, 'removeRange', 1)
            ->assertSet('orders.0.pairs.1.items.0.special.range_c_price', '')
            ->assertSet('orders.0.pairs.1.items.0.special.range_b_price', '20')
            ->assertSet("{$special}.range_c_price", '25');
    }
}
