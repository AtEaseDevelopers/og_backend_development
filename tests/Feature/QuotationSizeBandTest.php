<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Uom;
use App\Filament\Pages\CreateQuotation;
use App\Models\User;
use App\Support\MeasurementBand;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Create quotation: a size chosen from the product's sizes fills the L, W, H ranges and the weight (user, 25 Nov 2026). */
class QuotationSizeBandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_size_chosen_fills_the_ranges_and_they_stay_editable(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $band = fn (array $limits) => Uom::query()->create($limits + ['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::MEASUREMENT, 'sub_category' => 'Test Crate']);
        $small = $band(['code' => 'TC-S', 'name' => 'Test Crate · small', 'max_lwh' => 180, 'max_length' => 120, 'max_width' => 120, 'max_height' => 120, 'max_weight' => 300]);
        $large = $band(['code' => 'TC-L', 'name' => 'Test Crate · large', 'min_lwh' => 181, 'max_lwh' => 210, 'max_length' => 120, 'max_width' => 120, 'max_height' => 120, 'max_weight' => 400]);
        $long = $band(['code' => 'TC-X', 'name' => 'Test Crate · long', 'min_length' => 200, 'max_length' => 300, 'max_width' => 50, 'max_weight' => 100]);

        // each side takes its limit; together they stay inside the band's L+W+H, so the band chosen is the one that fits
        $this->assertSame(['length' => '0', 'length_max' => '60', 'width' => '0', 'width_max' => '60', 'height' => '0', 'height_max' => '60', 'weight' => '300'], MeasurementBand::sampleSize($small));
        $fits = function (Uom $uom): ?int {
            $size = MeasurementBand::sampleSize($uom);
            $range = fn (string $dim) => is_numeric($size[$dim]) && is_numeric($size[$dim.'_max']) ? [(float) $size[$dim], (float) $size[$dim.'_max']] : null;

            return MeasurementBand::pick(['l' => $range('length'), 'w' => $range('width'), 'h' => $range('height'), 'kg' => (float) $size['weight']], Uom::query()->where('sub_category', 'Test Crate')->get())?->id;
        };
        $this->assertSame($small->id, $fits($small));
        $this->assertSame($large->id, $fits($large));
        // a side the band has no limit for is left to key in
        $this->assertSame(['200', '300', '0', '50', '', ''], array_values(array_slice(MeasurementBand::sampleSize($long), 0, 6)));

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $item = 'orders.0.pairs.0.items.0';
        $page = Livewire::test(CreateQuotation::class)
            ->set("{$item}.kind", Uom::MEASUREMENT)
            ->set("{$item}.sub_category", 'Test Crate')
            ->assertSee('Choose a size (3)')
            ->set("{$item}.size_band", (string) $large->id)
            ->assertSet("{$item}.length", '60.34')
            ->assertSet("{$item}.length_max", '70')
            ->assertSet("{$item}.weight", '400')
            ->assertSet("{$item}.catalog_key", 'uom:'.$large->id)
            // the choice is not kept: the row is the sizes now
            ->assertSet("{$item}.size_band", '');

        // edited afterwards: the row follows what is typed
        $page->set("{$item}.length", '0')->set("{$item}.width", '0')->set("{$item}.height", '0')
            ->set("{$item}.length_max", '60')->set("{$item}.width_max", '60')->set("{$item}.height_max", '60')->set("{$item}.weight", '300')
            ->assertSet("{$item}.catalog_key", 'uom:'.$small->id);

        // Create order keys one value a side: the largest the size allows, and the size is the row's product
        Livewire::test(\App\Filament\Pages\CreateOrder::class)
            ->set("{$item}.kind", Uom::MEASUREMENT)
            ->set("{$item}.sub_category", 'Test Crate')
            ->assertSee('Choose a size (3)')
            ->set("{$item}.size_band", (string) $large->id)
            ->assertSet("{$item}.length", '70')
            ->assertSet("{$item}.width", '70')
            ->assertSet("{$item}.height", '70')
            ->assertSet("{$item}.weight", '400')
            ->assertSet("{$item}.catalog_key", 'uom:'.$large->id);
    }

    /** Extra charges, the Additional charges summary and Duplicate on a product (user, 25 Nov 2026). */
    public function test_extra_charges_add_to_the_pickup_minimum_and_a_product_is_duplicated(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $area = fn (string $name) => \App\Domains\MasterData\Models\Location::query()->firstOrCreate(['name' => $name], ['code' => strtoupper($name), 'is_active' => true])->id;
        [$rawang, $klang] = [$area('Rawang'), $area('Klang')];

        Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::ITEM, 'sub_category' => 'Test Bag', 'code' => 'TB-25', 'name' => 'Test Bag 25kg']);
        $product = fn (?int $from, $minimum, $extra, string $name = 'Carton') => ['from_location_id' => $from, 'extra_charge' => $extra, 'items' => [['item_name' => $name, 'special' => ['pickup_min_charge' => $minimum]]]];

        // the pick-up minimum plus the extra charges, by pickup point; the same point and amount share a line
        $lines = \App\Support\QuoteExtraCharges::lines([$product($rawang, 100, 250), $product($rawang, 100, 250, 'Pallet'), $product($klang, 80, ''), $product(null, 100, ''), $product(null, 100, 30, 'Drum')]);
        $this->assertSame([['PICK UP POINT RAWANG', 350.0], ['PICK UP POINT KLANG', 80.0], ['DRUM', 30.0]], array_map(fn (array $line) => [$line['label'], $line['amount']], $lines));
        // one point with two amounts: each line names its product
        $this->assertSame(['PICK UP POINT RAWANG (CARTON)', 'PICK UP POINT RAWANG (PALLET)'], array_column(\App\Support\QuoteExtraCharges::lines([$product($rawang, 100, 250), $product($rawang, 100, 0, 'Pallet')]), 'label'));

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(CreateQuotation::class)
            ->assertSee('3. Additional charges')
            ->set('orders.0.pairs.0.from_location_id', (string) $rawang)
            ->set('orders.0.pairs.0.items.0.kind', Uom::MEASUREMENT)
            ->assertSee('Extra charges (RM)')
            ->set('orders.0.pairs.0.items.0.special.pickup_min_charge', '100')
            ->set('orders.0.pairs.0.extra_charge', '250')
            ->assertSee('PICK UP POINT RAWANG')
            ->assertSee('350.00')
            // an Item row lists the items of its sub-category (it listed none: the option's value was a number)
            ->set('orders.0.pairs.0.items.0.kind', Uom::ITEM)
            ->assertSeeHtml('<option value="Test Bag">Test Bag</option>')
            ->set('orders.0.pairs.0.items.0.sub_category', 'Test Bag')
            ->assertSee('Test Bag 25kg')
            // Duplicate: the same product again under it
            ->call('inOrder', 0, 'duplicatePair', 0)
            ->assertSet('orders.0.pairs.1.extra_charge', '250')
            ->assertSet('orders.0.pairs.1.from_location_id', (string) $rawang)
            ->assertSee('Product 2');
        $this->assertCount(2, $page->get('orders.0.pairs'));
    }
}
