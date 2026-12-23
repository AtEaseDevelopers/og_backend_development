<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\ConsignorConsignee;
use App\Domains\MasterData\Models\Customer;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use App\Support\OrderListingData;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A City beside the Postcode and State (client, 23 Dec 2026): kept on the customer and the consignor / consignee,
 * filled into the City boxes of Create order, written into the address after the postcode, and read back for the
 * City label of the order and CSN pages.
 */
class CityFieldTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_city_fills_the_order_boxes_and_joins_the_address(): void
    {
        $this->seed();
        $company = Company::query()->where('branch_id', Branch::query()->where('code', 'KL')->value('id'))->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->addresses()->delete();
        $customer->update(['address' => '8 Jalan Demo', 'postcode' => '43000', 'city' => 'Kajang', 'state' => 'Selangor']);
        $this->assertSame('Kajang', $customer->fresh()->city, 'a City keyed with the address is kept');
        $to = ConsignorConsignee::query()->create(['company_id' => $company->id, 'name' => 'BETA SUPPLIES', 'type' => 'both', 'address' => '12 Jalan Besi', 'postcode' => '81800', 'city' => 'Ulu Tiram', 'state' => 'Johor', 'is_active' => true]);
        $this->assertSame('12 Jalan Besi, 81800 Ulu Tiram, Johor', $to->fullAddress());

        $f = 'orders.0.form.';
        $p = 'orders.0.pairs.0.';
        Livewire::test(CreateOrder::class)->set($f.'customer_id', (string) $customer->id)
            ->assertSee('placeholder="City"', false)
            ->assertSet($f.'customer_city', 'Kajang')
            // the street in the address box, the rest in the boxes (AddressBoxesRoundTripTest)
            ->assertSet($f.'customer_address', '8 Jalan Demo')->assertSet($f.'customer_postcode', '43000')->assertSet($f.'customer_state', 'Selangor')
            ->assertSet($p.'pickup_city', 'Kajang')
            ->set($p.'consignee_party_id', (string) $to->id)
            ->assertSet($p.'drop_off_city', 'Ulu Tiram')
            ->assertSet($p.'drop_off_location', '12 Jalan Besi')->assertSet($p.'drop_off_postcode', '81800')->assertSet($p.'drop_off_state', 'Johor');

        // the address line: the city after the postcode, nothing written twice, no city = as before
        $this->assertSame('12 Jalan Besi, 81800 Ulu Tiram, Johor', CreateOrder::addressWithPostcodeState('12 Jalan Besi, 81800 Ulu Tiram, Johor', '81800', 'Johor', 'Ulu Tiram'));
        $this->assertSame('Lot 5, Kajang, 43000, Selangor', CreateOrder::addressWithPostcodeState('Lot 5, Kajang', '43000', 'Selangor', 'Kajang'));
        $this->assertSame('12 Jalan Besi, 43000 Selangor', CreateOrder::addressWithPostcodeState('12 Jalan Besi', '43000', 'Selangor'));

        // the City label reads the town after the postcode; a state there, or no postcode, gives no label
        $this->assertSame('Ulu Tiram', OrderListingData::cityLabel('BETA · 12 Jalan Besi, 81800 Ulu Tiram, Johor'));
        $this->assertSame('Kuala Lumpur', OrderListingData::cityLabel('15 Jalan Ampang, 50450 Kuala Lumpur'));
        $this->assertNull(OrderListingData::cityLabel('12 Jalan Besi, 43000 Selangor'));
        $this->assertNull(OrderListingData::cityLabel('12 Jalan Besi'));
    }
}
