<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Domains\Quotation\Models\Quote;
use App\Filament\Pages\CreateQuotation;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Create quotation, section 2 (user, 30 Nov 2026): a card per pickup location with its optional extra charges, its
 * price rows (one per drop-off type) and under them its products, all quoted at those rows. Dummy names only.
 */
class QuotationPickupCardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_pickup_card_has_price_rows_and_products_quoted_at_them(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $area = fn (string $name) => Location::query()->firstOrCreate(['name' => $name], ['code' => strtoupper($name), 'is_active' => true])->id;
        [$rawang, $klang, $johor] = [$area('Rawang'), $area('Klang'), $area('Johor Bahru')];
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();

        Uom::query()->where('category', Uom::LORRY)->delete();
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Test Lorry', 'code' => 'TL-10', 'name' => 'Test Lorry 10 FT']);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(CreateQuotation::class)
            ->assertSee('Pickup 1')
            ->assertSee('+ Add pickup location')
            ->assertSee('Extra charges (RM)')
            // the pick-up and construction site minimum boxes are gone; the drop-off minimum is on each price row
            ->assertDontSee('Construction site minimum (RM)')
            ->assertSee('Drop-off minimum (RM)')
            ->set('orders.0.form.party', 'customer:'.$customer->id)
            ->set('orders.0.pairs.0.from_location_id', (string) $rawang)
            // section 3 lists the pickup location at once, with the default pick-up minimum
            ->assertSee('PICK UP POINT RAWANG')
            ->assertSee('250.00')
            ->set('orders.0.pairs.0.extra_charge', '100')
            ->assertSee('350.00')
            ->set('orders.0.pairs.0.items.0.kind', Uom::LORRY)
            ->set('orders.0.pairs.0.items.0.catalog_key', 'uom:'.$lorry->id)
            ->set('orders.0.pairs.0.to_location_id', (string) $johor)
            // a second price row (drop-off type) on the card: kept as a row of the product, with its locations
            ->call('inOrder', 0, 'addDropOffType', 0)
            ->assertSet('orders.0.pairs.1.items.0.catalog_key', 'uom:'.$lorry->id)
            ->assertSet('orders.0.pairs.1.to_location_id', (string) $johor)
            ->assertSet('orders.0.pairs.1.from_location_id', (string) $rawang)
            ->assertSet('orders.0.pairs.1.extra_charge', '100')
            ->set('orders.0.pairs.1.drop_off_type', 'hospital')
            // what is changed on the product or the card goes to its other row
            ->set('orders.0.pairs.0.to_location_id', (string) $klang)
            ->assertSet('orders.0.pairs.1.to_location_id', (string) $klang)
            // each price row has its own quantity range and price
            ->set('orders.0.pairs.0.items.0.special.range_a_from', '1')
            ->set('orders.0.pairs.0.items.0.special.range_a_price', '800')
            ->set('orders.0.pairs.1.items.0.special.range_a_from', '1')
            ->set('orders.0.pairs.1.items.0.special.range_a_price', '950')
            ->set('orders.0.pairs.1.items.0.special.range_a_fixed', '50')
            ->set('orders.0.pairs.0.extra_charge', '120')
            ->assertSet('orders.0.pairs.1.extra_charge', '120')
            ->assertSet('orders.0.pairs.0.items.0.special.range_a_price', '800')
            ->assertSet('orders.0.pairs.1.items.0.special.range_a_price', '950')
            // another product in the card: quoted at the card's two price rows
            ->call('inOrder', 0, 'addQuoteProduct', 0)
            ->assertSet('orders.0.pairs.2.from_location_id', (string) $rawang)
            ->assertSet('orders.0.pairs.2.extra_charge', '120')
            ->assertSet('orders.0.pairs.2.drop_off_type', 'default')
            ->assertSet('orders.0.pairs.2.items.0.special.range_a_price', '800')
            ->assertSet('orders.0.pairs.3.drop_off_type', 'hospital')
            ->assertSet('orders.0.pairs.3.items.0.special.range_a_price', '950')
            ->assertSet('orders.0.pairs.3.items.0.special.range_a_fixed', '50')
            // a price row changed on the card changes it for every product of the card
            ->set('orders.0.pairs.1.items.0.special.range_a_price', '960')
            ->assertSet('orders.0.pairs.3.items.0.special.range_a_price', '960')
            ->set('orders.0.pairs.1.drop_off_type', 'hotel')
            ->assertSet('orders.0.pairs.3.drop_off_type', 'hotel')
            // the row's drop-off minimum too
            ->set('orders.0.pairs.1.items.0.special.drop_off_min_charge', '60')
            ->assertSet('orders.0.pairs.3.items.0.special.drop_off_min_charge', '60')
            ->assertSet('orders.0.pairs.1.items.0.special.range_a_price', '960')
            // choosing the second product leaves the price rows as typed
            ->set('orders.0.pairs.2.items.0.kind', Uom::LORRY)
            ->set('orders.0.pairs.2.items.0.catalog_key', 'uom:'.$lorry->id)
            ->assertSet('orders.0.pairs.3.items.0.catalog_key', 'uom:'.$lorry->id)
            ->assertSet('orders.0.pairs.2.items.0.special.range_a_price', '800')
            ->assertSet('orders.0.pairs.3.items.0.special.range_a_price', '960')
            // a third price row is added to both products; removing it takes it off both
            ->call('inOrder', 0, 'addDropOffType', 0)
            ->assertCount('orders.0.pairs', 6)
            ->call('inOrder', 0, 'removeDropOffType', 2)
            ->assertCount('orders.0.pairs', 4)
            // another card
            ->call('inOrder', 0, 'addPickup')
            ->assertSet('orders.0.pairs.4.from_location_id', '')
            ->assertSee('Pickup 2');

        $pairs = $page->get('orders.0.pairs');
        $tree = $page->instance()->quoteTree($pairs);
        $this->assertSame([[2, [2, 2]], [1, [1]]], array_map(fn (array $card) => [count($card['products']), array_map(fn (array $product) => count($product['types']), $card['products'])], $tree));
        // a type already used by a price row is not offered to the card's other row
        $this->assertArrayNotHasKey('hotel', $page->instance()->dropOffTypesFor($pairs, 0));
        $this->assertArrayHasKey('hotel', $page->instance()->dropOffTypesFor($pairs, 1));

        // the empty product and the empty card are removed; a product keeps one type, the quotation one product
        $page->call('inOrder', 0, 'removePickup', 4)
            ->call('inOrder', 0, 'removeQuoteProduct', 2)
            ->assertDontSee('Pickup 2')
            ->call('save')
            ->assertHasNoErrors();

        // kept as one row per product and drop-off type (what Accept by customer and the PDF read)
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->assertCount(2, $quote->pairs);
        $this->assertSame(['default', 'hotel'], array_column($quote->pairs, 'drop_off_type'));
        $this->assertSame([(string) $rawang, (string) $rawang], array_map('strval', array_column($quote->pairs, 'from_location_id')));
        $this->assertSame(['800', '960'], array_map(fn (array $pair) => (string) $pair['items'][0]['special']['range_a_price'], $quote->pairs));
        $this->assertSame($quote->pairs[0]['product_group'], $quote->pairs[1]['product_group']);
        $this->assertSame(['', '60'], array_map(fn (array $pair) => (string) ($pair['items'][0]['special']['drop_off_min_charge'] ?? ''), $quote->pairs));
        // section 3: the card is one line - the default pick-up minimum (RM 250, no price list row here) plus its extra charges
        $this->assertSame([['PICK UP POINT RAWANG', 250.0, 120.0, 370.0]], array_map(fn (array $line) => [$line['label'], $line['minimum'], $line['extra'], $line['amount']], \App\Support\QuoteExtraCharges::lines($quote->pairs)));
        // a pickup location without extra charges is listed too, with the default alone; no pickup location, no line
        $bare = fn (?int $from) => ['pickup_group' => 1, 'from_location_id' => $from, 'extra_charge' => '', 'items' => [['item_name' => 'Lorry A']]];
        $this->assertSame([['PICK UP POINT KLANG', 250.0]], array_map(fn (array $line) => [$line['label'], $line['amount']], \App\Support\QuoteExtraCharges::lines([$bare($klang)])));
        $this->assertSame([], \App\Support\QuoteExtraCharges::lines([$bare(null)]));

        // opened again: one card, one product, two price rows
        $again = Livewire::withQueryParams(['quote' => $quote->id])->test(CreateQuotation::class);
        $this->assertSame([[1, [2]]], array_map(fn (array $card) => [count($card['products']), array_map(fn (array $product) => count($product['types']), $card['products'])], $again->instance()->quoteTree($again->get('orders.0.pairs'))));

        // a quotation saved before the cards: a product's rows are its drop-off types; products of one pickup location
        // make a card when they are quoted at the same price rows, else each has its own card
        $row = fn (int $from, string $type, string $name, string $price) => ['from_location_id' => $from, 'to_location_id' => $johor, 'drop_off_type' => $type, 'extra_charge' => '',
            'items' => [['item_name' => $name, 'catalog_key' => '', 'kind' => Uom::LORRY, 'special' => ['range_a_from' => '1', 'range_a_price' => $price]]]];
        $old = Quote::query()->create(array_merge($quote->only(['company_id', 'branch_id', 'customer_id', 'quote_date', 'type', 'form', 'status', 'created_by', 'total_amount']), [
            'pairs' => [$row($rawang, 'default', 'Lorry A', '500'), $row($rawang, 'hotel', 'Lorry A', '600'), $row($rawang, 'default', 'Lorry B', '700'), $row($klang, 'default', 'Lorry A', '550'), $row($klang, 'default', 'Lorry C', '550')],
        ]));
        $legacy = Livewire::withQueryParams(['quote' => $old->id])->test(CreateQuotation::class)->assertSee('Pickup 3');
        $this->assertSame([[1, [2]], [1, [1]], [2, [1, 1]]], array_map(fn (array $card) => [count($card['products']), array_map(fn (array $product) => count($product['types']), $card['products'])], $legacy->instance()->quoteTree($legacy->get('orders.0.pairs'))));
    }
}
