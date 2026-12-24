<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\ConsignorConsignee;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Domains\Quotation\Models\Quotation;
use App\Domains\Quotation\Models\Quote;
use App\Filament\Pages\CreateOrder;
use App\Filament\Pages\CreateQuotation;
use App\Filament\Pages\EditOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The address boxes of the order and quotation pages (client, 23 Dec 2026): Edit order opened with the Postcode, City
 * and State boxes empty and the whole address in the address box; a quotation did not keep the boxes. Now an address
 * always shows its street in the address box and its postcode, city and state in the boxes - on Create, on Edit, after
 * a refused save - and a save that changes nothing writes the same address back.
 */
class AddressBoxesRoundTripTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_address_is_taken_apart_and_joined_back_to_the_same_text(): void
    {
        $cases = [
            '12 Jalan Besi, 81800 Ulu Tiram, Johor' => ['12 Jalan Besi', '81800', 'Ulu Tiram', 'Johor'],
            // capitals and an old spelling of the state: the State box shows the list's spelling
            'LOT 5, JALAN CONTOH, 41000 KLANG, SELANGOR' => ['LOT 5, JALAN CONTOH', '41000', 'KLANG', 'Selangor'],
            '3 Jalan Demo, 10000 George Town, Penang' => ['3 Jalan Demo', '10000', 'George Town', 'Pulau Pinang'],
            // no state written
            'Lot 7, Jalan Contoh, 41000 Klang' => ['Lot 7, Jalan Contoh', '41000', 'Klang', ''],
            // no city written: the word after the postcode is the state
            '12 Jalan Besi, 43000 Selangor' => ['12 Jalan Besi', '43000', '', 'Selangor'],
            '15 Jalan Ampang, 50450 Kuala Lumpur' => ['15 Jalan Ampang', '50450', '', 'Kuala Lumpur'],
            // the state's or the city's name inside another name of the street (client, 24 Dec 2026: the State box
            // went empty after a save - "Taman Johor Jaya" was taken as naming the state Johor, which was left out)
            '8 Jalan Contoh, Taman Johor Jaya, 81100 Johor Bahru, Johor' => ['8 Jalan Contoh, Taman Johor Jaya', '81100', 'Johor Bahru', 'Johor'],
            '12 Jalan Kajang Utama, 43000 Kajang, Selangor' => ['12 Jalan Kajang Utama', '43000', 'Kajang', 'Selangor'],
            'Lot 5, Jalan Kuala Selangor, 45000 Kuala Selangor, Selangor' => ['Lot 5, Jalan Kuala Selangor', '45000', 'Kuala Selangor', 'Selangor'],
            // a street named after its town: it stayed whole before, now it is taken apart like any other
            'Lot 5, Jalan Kajang, 43000 Kajang, Selangor' => ['Lot 5, Jalan Kajang', '43000', 'Kajang', 'Selangor'],
        ];

        // the city is in the address, the state is not: the state is added ("Johor Bahru" does not name Johor)
        $this->assertSame('12 Jalan Demo, 81100 Johor Bahru, Johor', CreateOrder::addressWithPostcodeState('12 Jalan Demo, 81100 Johor Bahru', '81100', 'Johor', 'Johor Bahru'));
        // an address that names all three is left as it is, also with the state's older spelling
        $this->assertSame('12 Jalan Besi, 43000 Kajang, Selangor', CreateOrder::addressWithPostcodeState('12 Jalan Besi, 43000 Kajang, Selangor', '43000', 'Selangor', 'Kajang'));
        $this->assertSame('3 Jalan Demo, 10000 George Town, Penang', CreateOrder::addressWithPostcodeState('3 Jalan Demo, 10000 George Town, Penang', '10000', 'Pulau Pinang', 'George Town'));
        $this->assertSame('12 Jalan Demo, 43000 Kajang Selangor', CreateOrder::addressWithPostcodeState('12 Jalan Demo, 43000 Kajang Selangor', '43000', 'Selangor', 'Kajang'));
        // the customer's one-line address of the portal's Company profile follows the same rule
        $this->assertSame('8 Jalan Contoh, Taman Johor Jaya, 81100 Johor Bahru, Johor', Customer::addressLine('8 Jalan Contoh, Taman Johor Jaya', '81100', 'Johor Bahru', 'Johor'));

        // a comma too many, or a line break before the postcode: still taken apart
        $this->assertSame(['12 Jalan Demo', '50450', 'KL', 'Kuala Lumpur'], CreateOrder::addressApart('12 Jalan Demo,, 50450 KL, Kuala Lumpur'));
        $this->assertSame(['12 Jalan Demo', '50450', '', 'Kuala Lumpur'], CreateOrder::addressApart("12 Jalan Demo,\n50450 Kuala Lumpur"));
        $this->assertSame(['Lot 5, Kajang', '43000', '', 'Selangor'], CreateOrder::addressApart('Lot 5, Kajang, 43000, Selangor'));
        // a saved address of the customer is written with a comma after the postcode
        $this->assertSame(['HQ, 12 Jalan Demo', '50450', 'Cheras', 'Kuala Lumpur'], CreateOrder::addressApart('HQ, 12 Jalan Demo, 50450, Cheras, Kuala Lumpur'));

        foreach ($cases as $address => $parts) {
            $this->assertSame($parts, CreateOrder::addressApart($address), $address);
            // joined again: the same address (capitals and the state's old spelling aside)
            $this->assertSame(mb_strtolower(str_replace('Penang', 'Pulau Pinang', $address)), mb_strtolower(CreateOrder::addressWithPostcodeState($parts[0], $parts[1], $parts[3], $parts[2])), $address);
        }

        // left as it is: no postcode at the end, a number that is not a postcode of its own, nothing left as street,
        // a last word that is no state, a street that names the city already
        foreach ([
            '12 Jalan Besi', '12 Jalan Besi, Selangor', 'Lot 12345 Jalan Besi', '43000 Kajang, Selangor',
            '12 Jalan Besi, 43000 Kajang, Somewhere', '', null,
        ] as $address) {
            $this->assertNull(CreateOrder::addressApart($address), (string) $address);
        }
    }

    public function test_order_address_boxes_are_kept_from_create_to_edit(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->addresses()->delete();
        $customer->update(['default_order_type' => 'cash', 'is_credit' => false, 'tax_type' => null, 'charges_sst' => false, 'address' => '8 Jalan Demo', 'postcode' => '43000', 'city' => 'Kajang', 'state' => 'Selangor']);
        $to = Location::query()->firstOrCreate(['name' => 'Klang'], ['code' => 'KLANG', 'is_active' => true]);
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Chartered Lorry', 'code' => 'TL10', 'name' => 'Test 10 FT Lorry']);
        UomRateTier::query()->create(['uom_id' => $lorry->id, 'location_id' => $to->id, 'branch_id' => $kl->id, 'min_qty' => 1, 'price' => 500]);
        $consignee = ConsignorConsignee::query()->create(['company_id' => $company->id, 'name' => 'BETA SUPPLIES', 'type' => 'both', 'address' => '12 Jalan Besi', 'postcode' => '41000', 'city' => 'Klang', 'state' => 'Selangor', 'pic_name' => 'Person A', 'phone' => '03-1111 1111', 'is_active' => true]);
        // a consignee whose address has the postcode and town written in it, and nothing in the boxes of Master Data
        $second = ConsignorConsignee::query()->create(['company_id' => $company->id, 'name' => 'ACME INDUSTRIES', 'type' => 'both', 'address' => 'LOT 6, JALAN CONTOH, 41000 KLANG, SELANGOR', 'pic_name' => 'Person A', 'phone' => '03-1111 1111', 'is_active' => true]);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $f = 'orders.0.form.';
        $p = 'orders.0.pairs.0.';
        $boxes = fn ($page, string $base, string $address = 'location') => [$page->get($base.$address), $page->get($base.'postcode'), $page->get($base.'city'), $page->get($base.'state')];
        $page = Livewire::test(CreateOrder::class)
            ->set($f.'customer_id', (string) $customer->id)
            ->set($f.'salesperson_id', (string) $sales->id)
            ->set($p.'service_type', 'pickup');

        // Create: the street in the address box, the rest in the boxes - billing address and consignor
        $this->assertSame(['8 Jalan Demo', '43000', 'Kajang', 'Selangor'], [$page->get($f.'customer_address'), $page->get($f.'customer_postcode'), $page->get($f.'customer_city'), $page->get($f.'customer_state')]);
        $this->assertSame(['8 Jalan Demo', '43000', 'Kajang', 'Selangor'], [$page->get($p.'pickup_location'), $page->get($p.'pickup_postcode'), $page->get($p.'pickup_city'), $page->get($p.'pickup_state')]);

        $page->set($p.'consignee_party_id', (string) $consignee->id)
            ->set($p.'to_location_id', (string) $to->id)
            ->set($p.'items.0.kind', Uom::LORRY)
            ->set($p.'items.0.sub_category', 'Chartered Lorry')
            ->set($p.'items.0.catalog_key', 'uom:'.$lorry->id)
            ->set($p.'items.0.quantity', 1)
            ->set($p.'multi_dropoff', true)
            ->set($p.'dropoff_stops.0.party_id', (string) $second->id)->set($p.'dropoff_stops.0.do_number', 'DO-2');
        $this->assertSame(['12 Jalan Besi', '41000', 'Klang', 'Selangor'], [$page->get($p.'drop_off_location'), $page->get($p.'drop_off_postcode'), $page->get($p.'drop_off_city'), $page->get($p.'drop_off_state')]);
        // written in the address only: shown in the boxes all the same
        $this->assertSame(['LOT 6, JALAN CONTOH', '41000', 'KLANG', 'Selangor'], $boxes($page, $p.'dropoff_stops.0.'));

        // a save that is refused (Consignee 2 without its DO number): the boxes are still filled
        $page->set($p.'customer_do_number', 'DO-1')->set($p.'dropoff_stops.0.do_number', '')->call('saveAndPrint')->assertHasErrors();
        $this->assertSame(['12 Jalan Besi', '41000', 'Klang', 'Selangor'], [$page->get($p.'drop_off_location'), $page->get($p.'drop_off_postcode'), $page->get($p.'drop_off_city'), $page->get($p.'drop_off_state')]);
        $this->assertSame(['8 Jalan Demo', '43000', 'Kajang', 'Selangor'], [$page->get($f.'customer_address'), $page->get($f.'customer_postcode'), $page->get($f.'customer_city'), $page->get($f.'customer_state')]);
        $this->assertSame(['LOT 6, JALAN CONTOH', '41000', 'KLANG', 'Selangor'], $boxes($page, $p.'dropoff_stops.0.'));

        $page->set($p.'dropoff_stops.0.do_number', 'DO-2')->call('saveAndPrint')->assertHasNoErrors();

        // saved: each address whole, each part once; the address written in capitals is kept letter for letter
        $order = Quotation::query()->latest('id')->firstOrFail();
        $saved = fn (Quotation $o) => [$o->customer_address, $o->pickup_location, $o->drop_off_location, collect($o->stops)->where('type', 'dropoff')->values()[1]['location'] ?? null];
        $whole = ['8 Jalan Demo, 43000 Kajang, Selangor', '8 Jalan Demo, 43000 Kajang, Selangor', '12 Jalan Besi, 41000 Klang, Selangor', 'LOT 6, JALAN CONTOH, 41000 KLANG, SELANGOR'];
        $this->assertSame($whole, $saved($order));

        // Edit order: the boxes are filled again, the street in the address box (they were empty, the address whole)
        $edit = Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])->assertOk();
        $this->assertSame(['8 Jalan Demo', '43000', 'Kajang', 'Selangor'], [$edit->get($f.'customer_address'), $edit->get($f.'customer_postcode'), $edit->get($f.'customer_city'), $edit->get($f.'customer_state')]);
        $this->assertSame(['8 Jalan Demo', '43000', 'Kajang', 'Selangor'], [$edit->get($p.'pickup_location'), $edit->get($p.'pickup_postcode'), $edit->get($p.'pickup_city'), $edit->get($p.'pickup_state')]);
        $this->assertSame(['12 Jalan Besi', '41000', 'Klang', 'Selangor'], [$edit->get($p.'drop_off_location'), $edit->get($p.'drop_off_postcode'), $edit->get($p.'drop_off_city'), $edit->get($p.'drop_off_state')]);
        $this->assertSame(['LOT 6, JALAN CONTOH', '41000', 'KLANG', 'Selangor'], $boxes($edit, $p.'dropoff_stops.0.'));

        // saved with nothing changed: the same addresses, nothing written twice
        $edit->call('save')->assertHasNoErrors();
        $this->assertSame($whole, $saved($order->fresh()));

        // a postcode and city changed in the boxes on Edit: changed in the address, not added behind the old ones
        $edit = Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->set($p.'drop_off_postcode', '42000')->set($p.'drop_off_city', 'Port Klang')
            ->set($f.'customer_postcode', '43100');
        $edit->call('save')->assertHasNoErrors();
        $after = $saved($order->fresh());
        $this->assertSame('8 Jalan Demo, 43100 Kajang, Selangor', $after[0]);
        $this->assertSame('12 Jalan Besi, 42000 Port Klang, Selangor', $after[2]);
        $this->assertSame($whole[3], $after[3]);

        // an order saved while the state was looked for anywhere in the address (before 24 Dec 2026): the state was
        // left out. og:fill-lost-states puts it back - on the order, inside its stops and on its CSN (client, 24 Dec
        // 2026: "run a command to fill back the state, so the user opens the record and the state is there")
        $lost = '8 Jalan Contoh, Taman Johor Jaya, 81100 Johor Bahru';
        $stops = collect($order->fresh()->stops)->map(fn (array $stop) => ($stop['type'] ?? '') === 'dropoff' ? ['location' => $lost] + $stop : $stop)->all();
        \Illuminate\Support\Facades\DB::table('quotations')->where('id', $order->id)->update(['drop_off_location' => $lost, 'stops' => json_encode($stops)]);
        \Illuminate\Support\Facades\DB::table('consignment_notes')->where('quotation_id', $order->id)->update(['delivery_address' => $lost]);
        $this->assertGreaterThan(0, \Illuminate\Support\Facades\DB::table('consignment_notes')->where('quotation_id', $order->id)->count());

        // without --apply: listed only
        $this->artisan('og:fill-lost-states')->expectsOutputToContain('Nothing was changed')->assertSuccessful();
        $this->assertSame($lost, $order->fresh()->drop_off_location);

        $this->artisan('og:fill-lost-states', ['--apply' => true])->expectsOutputToContain('Filled')->assertSuccessful();
        $this->assertSame($lost.', Johor', $order->fresh()->drop_off_location);
        $this->assertSame([$lost.', Johor'], collect($order->fresh()->stops)->where('type', 'dropoff')->pluck('location')->unique()->values()->all());
        $this->assertSame([$lost.', Johor'], \Illuminate\Support\Facades\DB::table('consignment_notes')->where('quotation_id', $order->id)->pluck('delivery_address')->unique()->values()->all());
        // the addresses that lost nothing are as they were
        $this->assertSame('8 Jalan Demo, 43100 Kajang, Selangor', $order->fresh()->customer_address);

        // Edit order opens with the State box filled
        $edit = Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])->assertOk();
        $this->assertSame(['8 Jalan Contoh, Taman Johor Jaya', '81100', 'Johor Bahru', 'Johor'], [$edit->get($p.'drop_off_location'), $edit->get($p.'drop_off_postcode'), $edit->get($p.'drop_off_city'), $edit->get($p.'drop_off_state')]);

        // a second run finds nothing more
        $this->artisan('og:fill-lost-states', ['--apply' => true])->expectsOutputToContain('Nothing to fill')->assertSuccessful();
    }

    public function test_only_a_state_the_old_rule_dropped_is_put_back(): void
    {
        $back = fn (string $address) => \App\Support\AddressNames::withLostState($address);

        // the street holds the name of the postcode's own state inside another name: that state was left out
        $this->assertSame('8 Jalan Contoh, Taman Johor Jaya, 81100 Johor Bahru, Johor', $back('8 Jalan Contoh, Taman Johor Jaya, 81100 Johor Bahru'));
        $this->assertSame('Lot 5, Jalan Kuala Selangor, 45000 Kuala Selangor, Selangor', $back('Lot 5, Jalan Kuala Selangor, 45000 Kuala Selangor'));
        $this->assertSame('8 Jalan Johor Bahru, 81100 Johor', $back('8 Jalan Johor Bahru, 81100'));

        foreach ([
            '8 Jalan Contoh, Taman Johor Jaya, 81100 Johor Bahru, Johor', // the state is there
            '12 Jalan Besi, 81100 Johor Bahru',                           // no state was keyed in: nothing was dropped
            '12 Jalan Johor, 43000 Kajang',                               // the street names another state than the postcode's
            '12 Jalan Perak, 81100 Johor Bahru',
            '12 Jalan Kuala Lumpur, 50450 Kuala Lumpur',                  // read as the state already
            'Taman Johor Jaya', '',                                       // no postcode
        ] as $address) {
            $this->assertNull($back($address), $address);
        }

        $states = ['81100' => 'Johor', '43000' => 'Selangor', '50450' => 'Kuala Lumpur', '10000' => 'Pulau Pinang', '75000' => 'Melaka', '88000' => 'Sabah', '93000' => 'Sarawak', '69000' => 'Pahang', '19000' => null, 'abc' => null];
        foreach ($states as $postcode => $state) {
            $this->assertSame($state, \App\Support\MalaysiaStates::ofPostcode((string) $postcode), (string) $postcode);
        }

        // the CSN print had the same loose rule: the state is printed when the street only holds its name in another name
        $block = new \ReflectionMethod(\App\Support\CsnDocumentData::class, 'addressBlock');
        $print = fn (...$parts) => $block->invoke(app(\App\Support\CsnDocumentData::class), ...$parts);
        $this->assertSame("8 Jalan Contoh, Taman Johor Jaya\n81100, Johor Bahru, Johor", $print('8 Jalan Contoh, Taman Johor Jaya', '81100', 'Johor Bahru', 'Johor', 'ACME INDUSTRIES'));
        // and nothing is printed twice when the address names its parts
        $this->assertSame('12 Jalan Besi, 43000 Kajang, Selangor', $print('12 Jalan Besi, 43000 Kajang, Selangor', '43000', 'Kajang', 'Selangor', 'ACME INDUSTRIES'));
    }

    public function test_a_quotation_keeps_its_billing_address_boxes(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->whereNotNull('code')->where('code', '!=', '')->firstOrFail();
        $customer->update(['address' => '8 Jalan Demo', 'postcode' => '43000', 'city' => 'Kajang', 'state' => 'Selangor']);
        $johor = Location::query()->firstOrCreate(['name' => 'Johor'], ['type' => 'delivery', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();

        // a quotation saved without a billing address
        $quote = Quote::query()->create([
            'company_id' => $company->id, 'branch_id' => $kl->id, 'customer_id' => $customer->id,
            'quote_date' => now()->toDateString(), 'status' => Quote::PENDING, 'type' => Quote::TYPE_CUSTOMER,
            'form' => ['customer_address' => ''], 'total_amount' => 45,
            'pairs' => [[
                'to_location_id' => $johor->id, 'drop_off_type' => 'default',
                'items' => [['item_name' => 'Steel Drum', 'quantity' => 1, 'manual_price' => '45', 'special' => ['range_a_from' => '1', 'range_a_price' => '45']]],
            ]],
        ]);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $f = 'orders.0.form.';
        $shown = fn ($page) => [$page->get($f.'customer_address'), $page->get($f.'customer_postcode'), $page->get($f.'customer_city'), $page->get($f.'customer_state')];

        // it opens with the customer's own address from Master Data, street and boxes
        $page = Livewire::withQueryParams(['quote' => $quote->id])->test(CreateQuotation::class)->assertOk();
        $this->assertSame(['8 Jalan Demo', '43000', 'Kajang', 'Selangor'], $shown($page));

        // a box changed and saved: kept on the quotation, in its billing address
        $page->set($f.'customer_postcode', '43100')->call('save')->assertHasNoErrors();
        $this->assertSame('8 Jalan Demo, 43100 Kajang, Selangor', $quote->fresh()->form['customer_address']);

        // opened again: the boxes are filled (they were empty)
        $page = Livewire::withQueryParams(['quote' => $quote->id])->test(CreateQuotation::class)->assertOk();
        $this->assertSame(['8 Jalan Demo', '43100', 'Kajang', 'Selangor'], $shown($page));

        // saved with nothing changed: the same address
        $page->call('save')->assertHasNoErrors();
        $this->assertSame('8 Jalan Demo, 43100 Kajang, Selangor', $quote->fresh()->form['customer_address']);

        // a new quotation: the customer picked fills the street and the boxes
        $new = Livewire::test(CreateQuotation::class)->set($f.'party', 'customer:'.$customer->id);
        $this->assertSame(['8 Jalan Demo', '43000', 'Kajang', 'Selangor'], $shown($new));
    }

    /** "+ New customer" on the order page has the Postcode, City and State boxes of Master Data (client, 24 Dec 2026). */
    public function test_a_new_customer_made_on_the_order_page_keeps_postcode_city_and_state(): void
    {
        $this->seed();
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(CreateOrder::class)
            ->callAction('createCustomer', data: [
                'company_name' => 'ACME INDUSTRIES', 'customer_type' => 'cod', 'address' => '12 Jalan Demo',
                'postcode' => '50450', 'city' => 'Testville', 'state' => 'Kuala Lumpur',
            ], arguments: ['order' => 0])
            ->assertHasNoActionErrors();

        $customer = Customer::query()->where('company_name', 'ACME INDUSTRIES')->latest('id')->firstOrFail();
        $this->assertSame(['12 Jalan Demo', '50450', 'Testville', 'Kuala Lumpur'], [$customer->address, $customer->postcode, $customer->city, $customer->state]);

        // picked for the order: the billing address boxes follow
        $page->assertSet('orders.0.form.customer_id', (string) $customer->id)
            ->assertSet('orders.0.form.customer_address', '12 Jalan Demo')
            ->assertSet('orders.0.form.customer_postcode', '50450')
            ->assertSet('orders.0.form.customer_city', 'Testville')
            ->assertSet('orders.0.form.customer_state', 'Kuala Lumpur');
    }
}
