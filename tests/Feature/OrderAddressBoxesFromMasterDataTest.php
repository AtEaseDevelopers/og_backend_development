<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\ConsignorConsignee;
use App\Domains\MasterData\Models\Customer;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Postcode and State boxes under every address of Create order show what Master Data keeps (client, 21 Dec 2026):
 * the billing address and the consignor from the customer, a consignor / consignee picked from its own record.
 */
class OrderAddressBoxesFromMasterDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_postcode_and_state_boxes_fill_from_master_data(): void
    {
        $this->seed();
        $company = Company::query()->where('branch_id', Branch::query()->where('code', 'KL')->value('id'))->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->addresses()->delete();
        // a state typed the old way is shown in the list's spelling
        $customer->update(['address' => '8 Jalan Demo', 'postcode' => '50450', 'state' => 'WP Kuala Lumpur']);
        $party = fn (string $name, string $postcode, string $state) => ConsignorConsignee::query()->create(['company_id' => $company->id, 'name' => $name, 'type' => 'both', 'address' => '12 Jalan Besi', 'postcode' => $postcode, 'state' => $state, 'is_active' => true]);
        $from = $party('ACME INDUSTRIES', '81800', 'Johor');
        $to = $party('BETA SUPPLIES', '43000', 'Selangor');
        $third = $party('ZEBRA HARDWARE', '10000', 'Penang');

        $f = 'orders.0.form.';
        $p = 'orders.0.pairs.0.';
        $page = Livewire::test(CreateOrder::class)->set($f.'customer_id', (string) $customer->id)
            // the billing address and the consignor (the customer itself): the customer's postcode and state
            ->assertSet($f.'customer_postcode', '50450')->assertSet($f.'customer_state', 'Kuala Lumpur')
            ->assertSet($p.'pickup_postcode', '50450')->assertSet($p.'pickup_state', 'Kuala Lumpur');

        // a saved consignor / consignee picked: its own
        $page->set($p.'consignor_party_id', (string) $from->id)
            ->assertSet($p.'pickup_postcode', '81800')->assertSet($p.'pickup_state', 'Johor')
            ->set($p.'consignee_party_id', (string) $to->id)
            ->assertSet($p.'drop_off_postcode', '43000')->assertSet($p.'drop_off_state', 'Selangor')
            // Consignee 2 of Multiple consignees too
            ->set($p.'multi_dropoff', true)
            ->set($p.'dropoff_stops.0.party_id', (string) $third->id)
            ->assertSet($p.'dropoff_stops.0.postcode', '10000')->assertSet($p.'dropoff_stops.0.state', 'Pulau Pinang');

        // the address keeps them once only
        $this->assertSame('12 Jalan Besi, 43000 Selangor', $page->get($p.'drop_off_location'));
        $this->assertSame('12 Jalan Besi, 43000 Selangor', CreateOrder::addressWithPostcodeState($page->get($p.'drop_off_location'), '43000', 'Selangor'));
    }
}
