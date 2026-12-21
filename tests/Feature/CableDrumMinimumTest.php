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

    /**
     * The quotation keys the minimum per piece on the drum's price row (client, 21 Dec 2026): empty = the price
     * list's; it prints under the product, is not a drop-off minimum of the location, and is the accepted special
     * price's minimum per drum.
     */
    public function test_a_quotation_keys_the_minimum_per_piece_of_a_drum(): void
    {
        $this->seed();
        \App\Support\Permissions::flush();
        $kl = \App\Domains\MasterData\Models\Branch::query()->where('code', 'KL')->firstOrFail();
        $company = \App\Domains\MasterData\Models\Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $customer = \App\Domains\MasterData\Models\Customer::query()->where('company_id', $company->id)->firstOrFail();
        $to = Location::query()->firstOrCreate(['name' => 'Klang'], ['code' => 'KLANG', 'is_active' => true]);
        $drum = Uom::query()->create([
            'branch_id' => $kl->id, 'code' => 'TD_Q', 'name' => 'Test Drum · L 89–119 cm', 'category' => Uom::ITEM, 'sub_category' => 'Test Cable', 'base_item' => 'Test Drum', 'is_active' => true,
            'min_length' => 89, 'max_length' => 119, 'priced_per_kg' => true, 'priced_per_ton' => true, 'min_charge_per_piece' => true,
        ]);
        UomRateTier::query()->create(['uom_id' => $drum->id, 'location_id' => $to->id, 'min_qty' => 1, 'price' => 190, 'drop_off_min_charge' => 70]);

        $this->actingAs(\App\Models\User::query()->where('is_hq', true)->firstOrFail(), 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        \Filament\Facades\Filament::setTenant($company);

        $item = 'orders.0.pairs.0.items.0';
        $page = \Livewire\Livewire::test(\App\Filament\Pages\CreateQuotation::class)
            ->set('orders.0.form.party', 'customer:'.$customer->id)
            ->set("{$item}.kind", Uom::ITEM)
            ->set("{$item}.sub_category", 'Test Cable')
            ->set("{$item}.catalog_key", 'uom:'.$drum->id)
            ->set('orders.0.pairs.0.to_location_id', (string) $to->id)
            ->set("{$item}.special.range_a_from", '1')
            ->set("{$item}.special.range_a_price", '190')
            // the column is there; empty, the row carries the price list's RM 70
            ->assertSee('Minimum per piece (RM)')
            ->assertSet("{$item}.special.drop_off_min_charge", '70')
            // the location's drop-off minimum is not the drum's
            ->set('orders.0.pairs.0.drop_off_min', '30')
            ->assertSet("{$item}.special.drop_off_min_charge", '70')
            ->set('orders.0.pairs.0.per_piece_min', '100')
            ->assertSet("{$item}.special.drop_off_min_charge", '100')
            ->call('save')
            ->assertHasNoErrors();

        $quote = \App\Domains\Quotation\Models\Quote::query()->latest('id')->firstOrFail();
        $this->assertSame('100', (string) $quote->pairs[0]['items'][0]['special']['drop_off_min_charge']);
        // not a "Minimum drop-off charge" line; a line under the product's prices on the PDF
        $this->assertSame([], \App\Support\QuoteExtraCharges::dropOffMinimums((array) $quote->pairs));
        $tables = (new \ReflectionMethod(\App\Http\Controllers\Admin\QuotePdfController::class, 'rateTables'))->invoke(app(\App\Http\Controllers\Admin\QuotePdfController::class), $quote);
        $rows = collect($tables['groups'][0]['rows'])->pluck('prices', 'label');
        $this->assertSame('RM 100.00', preg_replace('/\s+/', ' ', trim((string) collect($rows['MINIMUM CHARGE PER DRUM'])->first())));

        // accepted: the customer's special price never charges a drum less than RM 100
        app(\App\Domains\Quotation\Actions\AcceptQuote::class)->execute($quote, 'Mr Tan');
        $special = UomRateTier::query()->where('uom_id', $drum->id)->whereNotNull('customer_code')->firstOrFail()->load('uom');
        $this->assertSame(100.0, $special->unitPriceFor(1, 200));
        $this->assertSame(285.0, $special->unitPriceFor(1, 1500));
    }
}
