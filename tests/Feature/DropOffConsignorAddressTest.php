<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Enums\ServiceType;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Create order: the customer picked fills the consignor's address and contact number on a Customer Drop Off block
 * too, not on a Pickup only (user, 2 Dec 2026: the page opens on Customer Drop Off and the address stayed empty).
 */
class DropOffConsignorAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_customer_fills_the_consignor_address_on_a_customer_drop_off(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->addresses()->delete();
        $customer->pics()->delete();
        $customer->update(['company_name' => 'ACME INDUSTRIES', 'address' => '1 Jalan Contoh, 50000 Kuala Lumpur', 'attention' => 'Ali', 'phone' => '0300000000']);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $pair = 'orders.0.pairs.0';

        Livewire::test(CreateOrder::class)
            ->set("{$pair}.service_type", ServiceType::Store->value)
            ->set('orders.0.form.customer_id', (string) $customer->id)
            ->assertSet("{$pair}.service_type", ServiceType::Store->value)
            ->assertSet("{$pair}.consignor_name", 'ACME INDUSTRIES')
            ->assertSet("{$pair}.pickup_location", '1 Jalan Contoh, 50000 Kuala Lumpur')
            ->assertSet("{$pair}.consignor_pic_name", 'Ali')
            ->assertSet("{$pair}.consignor_pic_phone", '0300000000')
            // a switch to Pickup keeps them
            ->set("{$pair}.service_type", ServiceType::Pickup->value)
            // on Pickup the postcode and state show in their boxes (AddressBoxesRoundTripTest)
            ->assertSet("{$pair}.pickup_location", '1 Jalan Contoh')->assertSet("{$pair}.pickup_postcode", '50000')->assertSet("{$pair}.pickup_state", 'Kuala Lumpur')
            ->assertSet("{$pair}.consignor_pic_phone", '0300000000');
    }
}
