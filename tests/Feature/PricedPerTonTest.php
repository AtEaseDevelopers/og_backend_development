<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A pallet from 1 ton up is priced per ton (client, 16 Dec 2026): the rate is keyed in per ton, price = weight × rate. */
class PricedPerTonTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_heavy_pallet_is_priced_by_its_weight_at_a_rate_per_ton(): void
    {
        $this->seed();
        $location = Location::query()->firstOrFail();
        $tier = fn (Uom $uom, float $price) => UomRateTier::query()->create(['uom_id' => $uom->id, 'location_id' => $location->id, 'min_qty' => 1, 'price' => $price])->load('uom');

        $perTon = Uom::query()->create(['code' => 'T_TON', 'name' => 'Test Pallet · from 1001 kg', 'category' => Uom::MEASUREMENT, 'is_active' => true, 'min_weight' => 1001, 'priced_per_kg' => true, 'priced_per_ton' => true]);
        $perKg = Uom::query()->create(['code' => 'T_KG', 'name' => 'Test Pallet · from 301 kg', 'category' => Uom::MEASUREMENT, 'is_active' => true, 'min_weight' => 301, 'priced_per_kg' => true]);

        // RM 130 / ton: 1,500 kg = RM 195, 1,250 kg = RM 162.50 (no rounding up to whole tons); no weight, no price
        $this->assertSame(195.0, $tier($perTon, 130)->unitPriceFor(1, 1500));
        $this->assertSame(162.5, $tier($perTon, 130)->unitPriceFor(1, 1250));
        $this->assertNull($tier($perTon, 130)->unitPriceFor(1, null));
        $this->assertSame('RM 130.00 per ton', $tier($perTon, 130)->priceText());
        $this->assertSame('1,500 kg × RM 130.00/ton', $tier($perTon, 130)->weightWorking(1500));

        // a per kg product is as before
        $this->assertSame(56.0, $tier($perKg, 0.14)->unitPriceFor(1, 400));
        $this->assertSame('400 kg × RM 0.14/kg', $tier($perKg, 0.14)->weightWorking(400));

        // the change-over: a band from 1 ton up kept per kg becomes per ton - 0.13 / kg is 130 / ton; a rate already
        // keyed in per ton (140) stays; a lighter band is not touched
        $old = Uom::query()->create(['code' => 'T_OLD', 'name' => 'Old Pallet · from 1001 kg (per kg)', 'category' => Uom::MEASUREMENT, 'is_active' => true, 'min_weight' => 1001, 'priced_per_kg' => true]);
        $a = $tier($old, 0.13);
        $b = $tier($old, 140);
        $light = $tier($perKg, 0.15);
        \Illuminate\Support\Facades\Schema::table('uoms', fn ($table) => $table->dropColumn('priced_per_ton'));
        (require database_path('migrations/2026_12_16_130000_uom_priced_per_ton.php'))->up();
        $this->assertTrue((bool) DB::table('uoms')->where('id', $old->id)->value('priced_per_ton'));
        $this->assertFalse((bool) DB::table('uoms')->where('id', $perKg->id)->value('priced_per_ton'));
        $this->assertSame([130.0, 140.0, 0.15], array_map(fn ($t) => (float) $t->fresh()->price, [$a, $b, $light]));
    }
}
