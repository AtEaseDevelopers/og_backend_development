<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\UpdateOrderRecords;
use App\Filament\Pages\CreateQuotation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A customer's address follows Master Data everywhere (client, 24 Dec 2026): a form or document that falls back on
 * the customer's address shows it with the Postcode, City and State of Master Data, never the bare address line.
 */
class CustomerFullAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_customers_address_carries_its_postcode_city_and_state(): void
    {
        $this->seed();
        $company = Company::query()->where('branch_id', Branch::query()->where('code', 'KL')->value('id'))->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['address' => '8 Jalan Demo', 'postcode' => '43000', 'city' => 'Kajang', 'state' => 'Selangor']);
        $this->assertSame('8 Jalan Demo, 43000 Kajang, Selangor', $customer->fullAddress());

        // an address that names them already is not given them twice
        $customer->update(['address' => '8 Jalan Demo, 43000 Kajang, Selangor']);
        $this->assertSame('8 Jalan Demo, 43000 Kajang, Selangor', $customer->fresh()->fullAddress());
        $customer->update(['address' => '8 Jalan Demo', 'postcode' => '43000', 'city' => 'Kajang', 'state' => 'Selangor']);

        // the customer's own consignor / consignee record takes the whole address when the customer's changes
        $own = \App\Domains\MasterData\Models\ConsignorConsignee::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame('8 Jalan Demo, 43000 Kajang, Selangor', $own->fullAddress());
        $customer->update(['address' => '9 Jalan Baru', 'postcode' => '81800', 'city' => 'Ulu Tiram', 'state' => 'Johor']);
        $this->assertSame('9 Jalan Baru, 81800 Ulu Tiram, Johor', $own->fresh()->fullAddress());
        // an address of its own, keyed on the record, stays when the customer is saved for something else
        $own->refresh()->update(['address' => '1 Jalan Gudang', 'postcode' => '40000', 'city' => 'Shah Alam', 'state' => 'Selangor']);
        $customer->update(['phone' => '03-2222 3333']);
        $this->assertSame('1 Jalan Gudang, 40000 Shah Alam, Selangor', $own->fresh()->fullAddress());
        $customer->update(['address' => '8 Jalan Demo', 'postcode' => '43000', 'city' => 'Kajang', 'state' => 'Selangor']);
        $this->assertSame('8 Jalan Demo, 43000 Kajang, Selangor', $own->fresh()->fullAddress());

        // Edit order of an order saved without a billing address
        $this->assertSame('8 Jalan Demo, 43000 Kajang, Selangor', UpdateOrderRecords::billingAddressFor(null, collect([new \App\Domains\Quotation\Models\Quotation(['customer_id' => $customer->id])])));

        // a quotation made from the customer's special prices: the street in the address box, the rest in the boxes
        Livewire::withQueryParams(['from_customer' => $customer->id])->test(CreateQuotation::class)
            ->assertSet('orders.0.form.customer_address', '8 Jalan Demo')
            ->assertSet('orders.0.form.customer_postcode', '43000')
            ->assertSet('orders.0.form.customer_city', 'Kajang')
            ->assertSet('orders.0.form.customer_state', 'Selangor');
    }
}
