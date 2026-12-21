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
 * Create quotation, section 2 (client, 1 Dec 2026): the pickups on top, each with its optional extra charges; then a
 * card per drop-off location with its products; a product is chosen first and has its own price rows, one per
 * drop-off type; it has no drop-off location of its own. Dummy names only.
 */
class QuotationPickupCardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_pickups_on_top_and_a_card_per_drop_off_location(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $area = fn (string $name) => Location::query()->firstOrCreate(['name' => $name], ['code' => strtoupper($name), 'is_active' => true])->id;
        [$rawang, $klang, $johor, $ipoh] = [$area('Rawang'), $area('Klang'), $area('Johor Bahru'), $area('Ipoh')];
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();

        Uom::query()->where('category', Uom::LORRY)->delete();
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Test Lorry', 'code' => 'TL-10', 'name' => 'Test Lorry 10 FT']);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);
        $shape = fn ($page) => array_map(fn (array $card) => [count($card['products']), array_map(fn (array $product) => count($product['types']), $card['products'])], $page->instance()->quoteTree($page->get('orders.0.pairs')));

        $page = Livewire::test(CreateQuotation::class)
            ->assertSee('Pickup 1')
            ->assertSee('+ Add pickup location')
            ->assertSee('Extra charges (RM)')
            ->assertSee('Drop off 1')
            ->assertSee('+ Add drop-off location')
            // section 3: the default charges to fill in on top, the result under them with the notes of the PDF
            ->assertSee('Default charges')
            ->assertSee('Pick-up minimum (RM)')
            // no Construction Site drop-off in section 2: no box and no line for it (user, 8 and 10 Dec 2026)
            ->assertDontSee('Construction site minimum (RM)')
            ->assertSee('Minimum charges per pick up RM 250.00')
            ->assertDontSee('Minimum drop-off charge to construction site')
            ->assertSee('ADDITIONAL SURCHARGE WILL BE APPLY')
            ->assertSee('Drop-off minimum (RM)')
            ->set('orders.0.form.party', 'customer:'.$customer->id)
            // the pickups: section 3 lists each with the default pick-up minimum plus its extra charges
            ->set('orders.0.form.pickups.0.location_id', (string) $rawang)
            // chosen by accident: back to "Select" it stays empty (client, 21 Dec 2026)
            ->set('orders.0.form.pickups.0.location_id', '')
            ->assertSet('orders.0.form.pickups.0.location_id', '')
            ->set('orders.0.form.pickups.0.location_id', (string) $rawang)
            ->assertSee('PICK UP POINT RAWANG')
            ->assertSee('250.00')
            ->set('orders.0.form.pickups.0.extra_charge', '100')
            ->assertSee('350.00')
            // the default pick-up minimum is changed at the top of section 3: the result and the note follow; cleared = the default
            ->set('orders.0.form.pickup_min_charge', '300')
            ->assertSee('400.00')
            ->assertSee('Minimum charges per pick up RM 300.00')
            ->set('orders.0.form.pickup_min_charge', '')
            ->assertSee('350.00')
            ->assertSee('Minimum charges per pick up RM 250.00')
            ->set('orders.0.form.construction_min_charge', '120')
            ->call('inOrder', 0, 'addPickup')
            ->assertSee('Pickup 2')
            ->set('orders.0.form.pickups.1.location_id', (string) $klang)
            ->set('orders.0.form.pickups.1.extra_charge', '30')
            ->assertSee('PICK UP POINT KLANG')
            ->assertSee('280.00')
            // every row is picked up at the first pickup; a row carries no extra charges
            ->assertSet('orders.0.pairs.0.from_location_id', (string) $rawang)
            ->assertSet('orders.0.pairs.0.extra_charge', '')
            // the drop-off card: its location, a product, a second price row (drop-off type)
            ->set('orders.0.pairs.0.to_location_id', (string) $johor)
            ->set('orders.0.pairs.0.items.0.kind', Uom::LORRY)
            ->set('orders.0.pairs.0.items.0.catalog_key', 'uom:'.$lorry->id)
            ->call('inOrder', 0, 'addDropOffType', 0)
            ->assertSet('orders.0.pairs.1.items.0.catalog_key', 'uom:'.$lorry->id)
            ->assertSet('orders.0.pairs.1.to_location_id', (string) $johor)
            ->assertSet('orders.0.pairs.1.from_location_id', (string) $rawang)
            ->set('orders.0.pairs.1.drop_off_type', 'hospital')
            ->set('orders.0.pairs.0.items.0.special.range_a_from', '1')
            ->set('orders.0.pairs.0.items.0.special.range_a_price', '800')
            ->set('orders.0.pairs.1.items.0.special.range_a_from', '1')
            ->set('orders.0.pairs.1.items.0.special.range_a_price', '950')
            ->set('orders.0.pairs.1.items.0.special.range_a_fixed', '50')
            // another product in the card: at the card's drop-off location, with one empty price row of its own
            ->call('inOrder', 0, 'addQuoteProduct', 0)
            ->assertCount('orders.0.pairs', 3)
            ->assertSet('orders.0.pairs.2.to_location_id', (string) $johor)
            ->assertSet('orders.0.pairs.2.from_location_id', (string) $rawang)
            ->assertSet('orders.0.pairs.2.drop_off_type', 'default')
            ->assertSet('orders.0.pairs.2.items.0.special.range_a_price', '')
            // its own drop-off types and prices: "Product B, Default is how much, Hospital is how much"
            ->set('orders.0.pairs.2.items.0.special.range_a_from', '1')
            ->set('orders.0.pairs.2.items.0.special.range_a_price', '400')
            ->call('inOrder', 0, 'addDropOffType', 2)
            ->assertCount('orders.0.pairs', 4)
            ->set('orders.0.pairs.3.drop_off_type', 'hospital')
            ->set('orders.0.pairs.3.items.0.special.range_a_from', '1')
            ->set('orders.0.pairs.3.items.0.special.range_a_price', '450')
            // the card's drop-off location changed: every row of the card, the price rows as typed
            ->set('orders.0.pairs.0.to_location_id', (string) $ipoh)
            ->assertSet('orders.0.pairs.1.to_location_id', (string) $ipoh)
            ->assertSet('orders.0.pairs.3.to_location_id', (string) $ipoh)
            ->assertSet('orders.0.pairs.0.items.0.special.range_a_price', '800')
            ->assertSet('orders.0.pairs.1.items.0.special.range_a_price', '950')
            ->assertSet('orders.0.pairs.3.items.0.special.range_a_price', '450')
            // a price row changed on one product stays on that product
            ->set('orders.0.pairs.1.items.0.special.range_a_price', '960')
            ->assertSet('orders.0.pairs.3.items.0.special.range_a_price', '450')
            ->set('orders.0.pairs.1.drop_off_type', 'hotel')
            ->assertSet('orders.0.pairs.3.drop_off_type', 'hospital')
            // each drop-off location has its own minimum, in the box beside the location (client, 6 Dec 2026; one box
            // of section 3 from 1 Dec, a box on each price row before): it is the minimum of every row of that card,
            // and section 3's result lists each drop-off with it
            ->assertSee('Drop-off minimum (RM)')
            ->set('orders.0.pairs.0.drop_off_min', '60')
            ->assertSet('orders.0.pairs.2.drop_off_min', '60')
            // only the Default rows are in the Drop off table (user, 10 Dec 2026); a type is listed in general under it
            ->assertSee('DROP OFF IPOH · DEFAULT')
            ->assertDontSee('DROP OFF IPOH · HOTEL')
            ->assertSet('orders.0.pairs.1.items.0.special.drop_off_min_charge', '60')
            ->assertSet('orders.0.pairs.3.items.0.special.drop_off_min_charge', '60')
            // no minimum per drop-off type in section 3 (user, 6 Dec 2026; a box for each type from 2 Dec): the minimum
            // is the drop-off location's, for every type of the card
            ->assertDontSee('Hotel minimum (RM)')
            ->assertDontSee('Hospital minimum (RM)')
            // section 3 has a site minimum box for each drop-off type chosen in section 2 (user, 8 Dec 2026): Hotel
            // and Hospital are used, Construction Site is not. A type's amount is the minimum of its rows only;
            // cleared = the drop-off location's again
            ->assertSee('Hotel site minimum (RM)')
            ->assertSee('Hospital site minimum (RM)')
            ->assertDontSee('Construction site minimum (RM)')
            ->set('orders.0.form.drop_off_type_min.hotel', '90')
            ->assertSet('orders.0.pairs.1.items.0.special.drop_off_min_charge', '90')
            // only the construction site minimum has a tick (user, 9 Dec 2026): another type's line is printed as
            // soon as it has an amount
            ->assertSee('Minimum drop-off charge to hotel RM 90.00 per trip')
            ->set('orders.0.form.site_min_note.hotel', true)
            ->assertSet('orders.0.pairs.3.items.0.special.drop_off_min_charge', '60')
            ->assertSet('orders.0.pairs.0.items.0.special.drop_off_min_charge', '60')
            ->set('orders.0.form.drop_off_type_min.hotel', '')
            ->assertSet('orders.0.pairs.1.items.0.special.drop_off_min_charge', '60')
            // choosing the second product leaves its price rows as typed
            ->set('orders.0.pairs.2.items.0.kind', Uom::LORRY)
            ->set('orders.0.pairs.2.items.0.catalog_key', 'uom:'.$lorry->id)
            ->assertSet('orders.0.pairs.3.items.0.catalog_key', 'uom:'.$lorry->id)
            ->assertSet('orders.0.pairs.2.items.0.special.range_a_price', '400')
            ->assertSet('orders.0.pairs.3.items.0.special.range_a_price', '450')
            // a third price row is added to the one product; removing it leaves the other product alone
            ->call('inOrder', 0, 'addDropOffType', 0)
            ->assertCount('orders.0.pairs', 5)
            ->call('inOrder', 0, 'removeDropOffType', 2)
            ->assertCount('orders.0.pairs', 4)
            // another drop-off card: picked up at the first pickup too, its location still to choose
            ->call('inOrder', 0, 'addDropOff')
            ->assertSet('orders.0.pairs.4.to_location_id', '')
            ->assertSet('orders.0.pairs.4.from_location_id', (string) $rawang)
            ->assertSee('Drop off 2')
            // a product's fields are bound to its row number, so its key carries it (the fields are bound again when
            // a row above is added or removed)
            ->assertSeeHtml('wire:key="ow-q0-product-'.'2-2"')
            // a change arriving for a row that is no longer there is dropped, not an error (a 500 on 1 Dec 2026)
            ->set('orders.0.pairs.9.items.0.special.range_a_price', '5')
            ->set('orders.0.pairs.9.to_location_id', (string) $johor)
            ->set('orders.0.pairs.0.items.7.kind', Uom::LORRY)
            ->assertCount('orders.0.pairs', 5)
            ->assertCount('orders.0.pairs.0.items', 1)
            // a product row has no drop-off location of its own: one select per card
            ->assertSeeHtml('aria-label="Drop-off location 2"')
            ->assertDontSeeHtml('aria-label="Drop-off location"');

        $this->assertSame([[2, [2, 2]], [1, [1]]], $shape($page));
        $pairs = $page->get('orders.0.pairs');
        $this->assertArrayNotHasKey('hotel', $page->instance()->dropOffTypesFor($pairs, 0));
        $this->assertArrayHasKey('hotel', $page->instance()->dropOffTypesFor($pairs, 1));

        // the first pickup removed: the rows are picked up at the one left; the empty card and product removed
        $page->call('inOrder', 0, 'removePickup', 0)
            ->assertDontSee('Pickup 2')
            ->assertSet('orders.0.form.pickups.0.location_id', (string) $klang)
            ->assertSet('orders.0.pairs.0.from_location_id', (string) $klang)
            ->call('inOrder', 0, 'removeDropOff', 4)
            ->call('inOrder', 0, 'removeQuoteProduct', 2)
            ->assertDontSee('Drop off 2')
            ->call('inOrder', 0, 'addPickup')
            ->set('orders.0.form.pickups.1.location_id', (string) $rawang)
            ->set('orders.0.form.pickups.1.extra_charge', '120')
            ->set('orders.0.form.pickup_min_charge', '310')
            ->call('save')
            ->assertHasNoErrors();

        // kept as one row per product and drop-off type (what Accept by customer and the PDF read), the pickups apart
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->assertCount(2, $quote->pairs);
        $this->assertSame(['default', 'hotel'], array_column($quote->pairs, 'drop_off_type'));
        $this->assertSame([(string) $klang, (string) $klang], array_map('strval', array_column($quote->pairs, 'from_location_id')));
        $this->assertSame([(string) $ipoh, (string) $ipoh], array_map('strval', array_column($quote->pairs, 'to_location_id')));
        $this->assertSame(['800', '960'], array_map(fn (array $pair) => (string) $pair['items'][0]['special']['range_a_price'], $quote->pairs));
        $this->assertSame($quote->pairs[0]['product_group'], $quote->pairs[1]['product_group']);
        $this->assertSame(['60', '60'], array_map(fn (array $pair) => (string) ($pair['items'][0]['special']['drop_off_min_charge'] ?? ''), $quote->pairs));
        $this->assertSame([], $quote->form['drop_off_type_min']);
        // the location's minimum is kept on its rows; the one box of section 3 is gone
        $this->assertSame('', $quote->form['drop_off_min_charge']);
        $this->assertSame(['60', '60'], array_map(fn (array $pair) => (string) ($pair['drop_off_min'] ?? ''), $quote->pairs));
        $this->assertSame([['location_id' => (string) $klang, 'extra_charge' => '30'], ['location_id' => (string) $rawang, 'extra_charge' => '120']], $quote->form['pickups']);
        $this->assertSame('310', $quote->form['pickup_min_charge']);
        $this->assertSame([['label' => 'DROP OFF IPOH · DEFAULT', 'amount' => 60.0], ['label' => 'DROP OFF IPOH · HOTEL', 'amount' => 60.0]], \App\Support\QuoteExtraCharges::dropOffMinimums($quote->pairs));
        // under the PDF they are lines at the bottom, not a row under every product (client, 9 Dec 2026)
        $this->assertSame(['Minimum drop-off charge to IPOH RM 60.00'], \App\Support\QuoteExtraCharges::dropOffNotes($quote->pairs));
        $this->assertSame('120', $quote->form['construction_min_charge']);
        // the notes under the PDF: the highest pick-up minimum, the construction site minimum keyed in
        // the notes under the PDF: the highest pick-up minimum; a site minimum only when its type is used, ticked and
        // has an amount (Hotel is ticked, its amount was cleared; no Construction Site drop-off)
        $this->assertSame(['hotel' => true], $quote->form['site_min_note']);
        $notes = fn (array $pairs, array $form) => \App\Support\QuoteExtraCharges::notes($pairs, $form)['lines'];
        $this->assertSame(['Minimum charges per pick up RM 310.00'], $notes($quote->pairs, $quote->form));
        $this->assertSame(['Minimum charges per pick up RM 310.00', 'Minimum drop-off charge to hotel RM 90.00 per trip'], $notes($quote->pairs, ['drop_off_type_min' => ['hotel' => '90']] + $quote->form));
        $site = [['drop_off_type' => 'construction', 'items' => []]];
        $this->assertSame(['Minimum charges per pick up RM 250.00'], $notes($site, ['site_min_note' => []]));
        $this->assertSame(['Minimum charges per pick up RM 250.00', 'Minimum drop-off charge to construction site RM 80.00 per trip'], $notes($site, ['site_min_note' => ['construction' => true]]));
        $this->assertSame(['Minimum charges per pick up RM 250.00', 'Minimum drop-off charge to construction site RM 120.00 per trip'], $notes($site, ['site_min_note' => ['construction' => true], 'construction_min_charge' => '120']));
        // a quotation saved before the ticks prints the construction site line as it did
        $this->assertSame(['Minimum charges per pick up RM 250.00', 'Minimum drop-off charge to construction site RM 80.00 per trip'], $notes([], []));
        // section 3 and the PDF: a line per pickup - the default pick-up minimum (RM 250, no price list row here) plus its extra charges
        $lines = fn (array $pairs, ?array $pickups = null, $minimum = null) => array_map(fn (array $line) => [$line['label'], $line['minimum'], $line['extra'], $line['amount']], \App\Support\QuoteExtraCharges::lines($pairs, $pickups, $minimum));
        $this->assertSame([['PICK UP POINT KLANG', 310.0, 30.0, 340.0], ['PICK UP POINT RAWANG', 310.0, 120.0, 430.0]], $lines($quote->pairs, $quote->form['pickups'], $quote->form['pickup_min_charge']));
        // a quotation saved before, without the pickups list: read from its rows as before
        $bare = fn (?int $from) => ['pickup_group' => 1, 'from_location_id' => $from, 'extra_charge' => '', 'items' => [['item_name' => 'Lorry A']]];
        $this->assertSame([['PICK UP POINT KLANG', 250.0, 0.0, 250.0]], $lines([$bare($klang)]));
        $this->assertSame([], $lines([$bare(null)]));

        // opened again: two pickups, one card, one product, two price rows
        $again = Livewire::withQueryParams(['quote' => $quote->id])->test(CreateQuotation::class)
            ->assertSee('Pickup 2')
            ->assertSet('orders.0.form.pickups.1.extra_charge', '120');
        $this->assertSame([[1, [2]]], $shape($again));

        // a quotation saved before 1 Dec 2026 (a card per pickup location): its pickup locations and extra charges
        // become the pickups; its products are laid out by drop-off location, each with its own price rows
        $row = fn (int $from, int $to, string $type, string $name, string $price, string $extra = '') => ['pickup_group' => $from, 'product_group' => crc32($from.$to.$name), 'from_location_id' => $from, 'to_location_id' => $to, 'drop_off_type' => $type, 'extra_charge' => $extra,
            'items' => [['item_name' => $name, 'catalog_key' => '', 'kind' => Uom::LORRY, 'special' => ['range_a_from' => '1', 'range_a_price' => $price]]]];
        $old = Quote::query()->create(array_merge($quote->only(['company_id', 'branch_id', 'customer_id', 'quote_date', 'type', 'status', 'created_by', 'total_amount']), [
            'form' => [],
            'pairs' => [$row($rawang, $johor, 'default', 'Lorry A', '500', '80'), $row($rawang, $johor, 'hotel', 'Lorry A', '600', '80'), $row($rawang, $johor, 'default', 'Lorry B', '700', '80'), $row($klang, $ipoh, 'default', 'Lorry A', '550'), $row($klang, $ipoh, 'default', 'Lorry C', '550')],
        ]));
        $legacy = Livewire::withQueryParams(['quote' => $old->id])->test(CreateQuotation::class)
            ->assertSee('Pickup 2')
            ->assertSee('Drop off 2')
            ->assertDontSee('Drop off 3')
            ->assertSet('orders.0.form.pickups.0.location_id', (string) $rawang)
            ->assertSet('orders.0.form.pickups.0.extra_charge', '80')
            ->assertSet('orders.0.form.pickups.1.location_id', (string) $klang)
            ->assertSet('orders.0.pairs.0.extra_charge', '');
        $this->assertSame([[2, [2, 1]], [2, [1, 1]]], $shape($legacy));

        // accepted: the special price of each product, destination and drop-off type names every pickup of the quotation
        app(\App\Domains\Quotation\Actions\AcceptQuote::class)->execute($quote->fresh(), 'Ms Tan');
        $saved = \App\Domains\MasterData\Models\UomRateTier::query()->where('customer_code', $customer->fresh()->code)->where('uom_id', $lorry->id)->where('location_id', $ipoh)->get();
        $this->assertEqualsCanonicalizing(['default', 'hotel'], $saved->pluck('drop_off_type')->unique()->all());
        // saved once per pickup of the quotation, each with its own extra charges
        $this->assertEqualsCanonicalizing([[$klang, 'Klang', 30.0], [$rawang, 'Rawang', 120.0]], $saved->map(fn ($tier) => [(int) $tier->pickup_location_id, $tier->pickup_location, (float) $tier->pickup_extra_charge])->unique()->values()->all());
        // and takes the minimums keyed in on the quotation
        $this->assertEquals([310], $saved->pluck('pickup_min_charge')->unique()->values()->all());
        $this->assertEquals([120], $saved->pluck('construction_min_charge')->unique()->values()->all());
    }
}
