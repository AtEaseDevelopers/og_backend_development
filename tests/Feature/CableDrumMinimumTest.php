<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Support\MeasurementBand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Question 6 (client, 16 Dec 2026): a cable drum by the weight of each drum, never under the minimum of its diameter. */
class CableDrumMinimumTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_drum_is_priced_by_its_weight_with_the_minimum_of_its_diameter(): void
    {
        $this->seed();
        $location = Location::query()->firstOrFail();
        $drum = fn (string $code, float $from, ?float $to, bool $perPiece = true) => Uom::query()->create([
            'code' => $code, 'name' => 'Test Drum '.$code, 'category' => Uom::ITEM, 'sub_category' => 'Test Cable', 'base_item' => 'Test Drum', 'is_active' => true,
            'min_length' => $from, 'max_length' => $to, 'min_weight' => 1, 'max_weight' => 1000, 'priced_per_kg' => true, 'min_charge_per_piece' => $perPiece,
        ]);
        $tier = fn (Uom $uom, float $minimum) => UomRateTier::query()->create(['uom_id' => $uom->id, 'location_id' => $location->id, 'min_qty' => 1, 'price' => 0.17, 'drop_off_min_charge' => $minimum])->load('uom');

        $small = $drum('TD_75', 0, 75);
        $big = $drum('TD_119', 89, 119);

        // 100 kg × 0.17 = 17: under the RM 50 of a small drum, so RM 50 each; 400 kg = 68, over it
        $this->assertSame(50.0, $tier($small, 50)->unitPriceFor(3, 100));
        $this->assertSame(68.0, $tier($small, 50)->unitPriceFor(1, 400));
        $this->assertSame('100 kg × RM 0.17/kg = RM 17.00 · minimum RM 50.00 a piece applies', $tier($small, 50)->weightWorking(100));
        $this->assertSame('400 kg × RM 0.17/kg', $tier($small, 50)->weightWorking(400));
        // a bigger drum: the minimum of its own diameter
        $this->assertSame(100.0, $tier($big, 100)->unitPriceFor(1, 400));

        // the diameter picks the size; left empty, the smallest size (the lowest minimum)
        $bands = collect([$small, $big]);
        $this->assertSame($big->id, MeasurementBand::pickFromValues(['length' => 100, 'weight' => 400], $bands)?->id);
        $this->assertSame($small->id, MeasurementBand::pickFromValues(['length' => '', 'weight' => 400], $bands)?->id);

        // a product whose minimum is not per piece is as before: the price by weight, the size required
        $other = $drum('TD_OTHER', 0, 75, false);
        $this->assertSame(17.0, $tier($other, 50)->unitPriceFor(1, 100));
        $this->assertNull(MeasurementBand::pickFromValues(['length' => '', 'weight' => 400], collect([$other])));
    }
}
