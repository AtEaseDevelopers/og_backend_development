<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Uom;
use App\Filament\Pages\CreateOrder;
use App\Filament\Pages\CreateQuotation;
use App\Models\User;
use App\Support\MeasurementBand;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Create order: a size chosen from a Measurement product's sizes fills L, W, H and the weight (user, 25 Nov 2026;
 * taken off on 26 Nov, back on Create order on 30 Nov 2026 - not on Create quotation).
 */
class OrderSizePickerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_size_chosen_on_create_order_fills_the_measurement(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $band = fn (array $limits) => Uom::query()->create($limits + ['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::MEASUREMENT, 'sub_category' => 'Test Crate']);
        $small = $band(['code' => 'TC-S', 'name' => 'Test Crate · small', 'max_lwh' => 180, 'max_length' => 120, 'max_width' => 120, 'max_height' => 120, 'max_weight' => 300]);
        $large = $band(['code' => 'TC-L', 'name' => 'Test Crate · large', 'min_lwh' => 181, 'max_lwh' => 210, 'max_length' => 120, 'max_width' => 120, 'max_height' => 120, 'max_weight' => 400]);

        // each side takes its limit; together they stay inside the band's L+W+H
        $this->assertSame(['length' => '0', 'length_max' => '60', 'width' => '0', 'width_max' => '60', 'height' => '0', 'height_max' => '60', 'weight' => '300'], MeasurementBand::sampleSize($small));

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $item = 'orders.0.pairs.0.items.0';

        // one value a side: the largest the size allows; the size is the row's product; the fields stay editable
        Livewire::test(CreateOrder::class)
            ->set("{$item}.kind", Uom::MEASUREMENT)
            ->set("{$item}.sub_category", 'Test Crate')
            ->assertSee('Choose a size (2)')
            ->set("{$item}.size_band", (string) $large->id)
            ->assertSet("{$item}.length", '70')
            ->assertSet("{$item}.width", '70')
            ->assertSet("{$item}.height", '70')
            ->assertSet("{$item}.weight", '400')
            ->assertSet("{$item}.catalog_key", 'uom:'.$large->id)
            // the choice is not kept: the row is the sizes now
            ->assertSet("{$item}.size_band", '')
            ->set("{$item}.length", '60')->set("{$item}.width", '60')->set("{$item}.height", '60')->set("{$item}.weight", '300')
            ->assertSet("{$item}.catalog_key", 'uom:'.$small->id);

        // Create quotation has the size dropdown too (client, 1 Dec 2026)
        Livewire::test(CreateQuotation::class)
            ->set("{$item}.kind", Uom::MEASUREMENT)
            ->set("{$item}.sub_category", 'Test Crate')
            ->assertSee('Choose a size');
    }
}
