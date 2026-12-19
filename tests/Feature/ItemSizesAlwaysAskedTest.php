<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Question 3 (client, 19 Dec 2026): every Item asks L, W, H and weight on Create order, optional. The sizes its bands
 * use still pick the price; the others are kept as information.
 */
class ItemSizesAlwaysAskedTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_item_without_size_limits_still_asks_its_sizes(): void
    {
        $this->seed();
        $company = Company::query()->where('branch_id', Branch::query()->where('code', 'KL')->value('id'))->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $location = Location::query()->firstOrFail();
        $item = fn (string $code, string $base, array $limits = []) => tap(Uom::query()->create([
            'code' => $code, 'name' => $base.' '.$code, 'category' => Uom::ITEM, 'sub_category' => 'Test Metal', 'base_item' => $base, 'is_active' => true,
        ] + $limits), fn (Uom $uom) => UomRateTier::query()->create(['uom_id' => $uom->id, 'location_id' => $location->id, 'min_qty' => 1, 'price' => 20]));

        $plain = $item('TM_PIECE', 'Test Pieces');
        $small = $item('TM_S', 'Test Bar', ['min_length' => 0, 'max_length' => 75, 'min_weight' => 1, 'max_weight' => 1000]);
        $big = $item('TM_B', 'Test Bar', ['min_length' => 76, 'max_length' => 150, 'min_weight' => 1, 'max_weight' => 1000]);
        $row = 'orders.0.pairs.0.items.0.';

        // no limits in Master Data: the four boxes show, the product is itself, sizes typed change nothing
        $page = Livewire::test(CreateOrder::class)
            ->set($row.'kind', Uom::ITEM)->set($row.'sub_category', 'Test Metal')->set($row.'base_item', 'Test Pieces')
            ->assertSeeHtml('aria-label="L (cm)"')->assertSeeHtml('aria-label="W (cm)"')->assertSeeHtml('aria-label="H (cm)"')->assertSee('Weight (kg)')
            ->assertSet($row.'catalog_key', 'uom:'.$plain->id)
            ->set($row.'width', '40')->set($row.'weight', '12')
            ->assertSet($row.'catalog_key', 'uom:'.$plain->id);

        // limits on L and weight: W and H show too, and typing them does not disturb the band its L and weight fit
        $page->set($row.'base_item', 'Test Bar')
            ->assertSeeHtml('aria-label="W (cm)"')->assertSeeHtml('aria-label="H (cm)"')
            ->set($row.'length', '100')->set($row.'weight', '400')
            ->assertSet($row.'catalog_key', 'uom:'.$big->id)
            ->set($row.'width', '999')->set($row.'height', '999')
            ->assertSet($row.'catalog_key', 'uom:'.$big->id)
            ->set($row.'length', '50')
            ->assertSet($row.'catalog_key', 'uom:'.$small->id);
    }
}
