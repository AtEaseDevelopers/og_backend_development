<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Domains\Quotation\Actions\AcceptQuote;
use App\Domains\Quotation\Models\Quote;
use App\Models\User;
use App\Support\OrderMinimumCharge;
use App\Support\Permissions;
use App\Support\PriceListRates;
use App\Support\UomPriceRows;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A special price made from a quotation is kept per pickup (client, 1 Dec 2026): the same price from each pickup the
 * quotation lists, each with its own minimum (pick-up minimum + that pickup's extra charges); an order picked up
 * anywhere else gets the normal price. Dummy names only.
 */
class SpecialPricePerPickupTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        PriceListRates::$pickupLocationId = null;

        parent::tearDown();
    }

    public function test_an_order_gets_the_special_price_only_from_a_quoted_pickup_with_that_pickups_minimum(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $area = fn (string $name) => Location::query()->firstOrCreate(['name' => $name], ['code' => strtoupper($name), 'is_active' => true])->id;
        [$airHitam, $rawang, $klang, $genting] = [$area('Air Hitam'), $area('Rawang'), $area('Klang'), $area('Genting Highland')];
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $bundle = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::ITEM, 'sub_category' => 'Test Bundle', 'code' => 'TBD', 'name' => 'Test Bundle']);
        // the normal price: RM 50 a bundle to Genting Highland
        UomPriceRows::create($bundle->id, ['location_id' => $genting, 'range_a_from' => '1', 'range_a_price' => '50', 'source' => 'test'], null);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // the quotation: RM 20 a bundle to Genting Highland; pickups Air Hitam (extra RM 200) and Rawang (extra RM 100)
        $quote = Quote::query()->create([
            'company_id' => $company->id, 'branch_id' => $kl->id, 'customer_id' => $customer->id, 'type' => Quote::TYPE_CUSTOMER, 'status' => Quote::PENDING,
            'quote_date' => today(), 'total_amount' => 0,
            'form' => ['pickups' => [['location_id' => (string) $airHitam, 'extra_charge' => '200'], ['location_id' => (string) $rawang, 'extra_charge' => '100']]],
            'pairs' => [['pickup_group' => 1, 'product_group' => 1, 'from_location_id' => (string) $airHitam, 'to_location_id' => (string) $genting, 'drop_off_type' => 'default',
                'items' => [['kind' => Uom::ITEM, 'catalog_key' => 'uom:'.$bundle->id, 'item_name' => $bundle->name, 'special' => ['range_a_from' => '1', 'range_a_price' => '20']]]]],
        ]);
        app(AcceptQuote::class)->execute($quote, 'Ms Tan');

        $rates = app(PriceListRates::class);
        $price = function (string $service, ?int $from) use ($rates, $bundle, $genting, $customer): array {
            PriceListRates::pricingFrom($service, $from);
            $picked = $rates->uomTiers($bundle, $genting, $customer->id);

            return [(float) $picked['tiers']->first()->price, $picked['special']];
        };

        // the same price from each quoted pickup; the normal price from any other
        $this->assertSame([20.0, true], $price('pickup', $airHitam));
        $this->assertSame([20.0, true], $price('pickup', $rawang));
        $this->assertSame([50.0, false], $price('pickup', $klang));
        // a Customer Drop Off has no pickup to check
        $this->assertSame([20.0, true], $price('store', null));

        // an order of 5 bundles (RM 100): topped up to that pickup's minimum - 250 + 200 from Air Hitam, 250 + 100 from Rawang
        $minimum = function (int $from) use ($customer): array {
            PriceListRates::pricingFrom('pickup', $from);
            $result = app(OrderMinimumCharge::class)->forDestination($customer->id, 'Genting Highland', null, 'pickup', [['item_name' => 'Test Bundle', 'quantity' => 5, 'line_total' => 100.0, 'priced' => true]]);

            return [$result['minimum'], $result['top_up']];
        };
        $this->assertSame([450.0, 350.0], $minimum($airHitam));
        $this->assertSame([350.0, 250.0], $minimum($rawang));

        // a special price without a pickup of its own (every one before 1 Dec 2026) still applies from any pickup
        UomRateTier::query()->where('customer_code', $customer->code)->update(['pickup_location_id' => null, 'pickup_extra_charge' => null]);
        $this->assertSame([20.0, true], $price('pickup', $klang));
    }
}
