<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Location;
use App\Domains\Quotation\Models\Quote;
use App\Http\Controllers\Admin\QuotePdfController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Quotation PDF (client, 17 Dec 2026): a Construction Site row is not a block of the price table; its minimum prints
 * at the bottom, as the pick-up minimum does. Any other drop-off type keeps its block. Dummy names only.
 */
class QuotationPdfConstructionSiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_construction_site_row_is_not_in_the_price_table(): void
    {
        $location = Location::query()->create(['name' => 'Testville', 'code' => 'TESTVILLE', 'is_active' => true]);
        $row = fn (string $type, float $price) => [
            'to_location_id' => (string) $location->id,
            'drop_off_type' => $type,
            'items' => [['item_name' => 'Test Carton', 'catalog_key' => '', 'special' => ['range_a_from' => '1', 'range_a_price' => (string) $price]]],
        ];
        $quote = new Quote(['pairs' => [$row('default', 11), $row('supermarket', 12), $row('construction', 13)]]);

        $method = new \ReflectionMethod(QuotePdfController::class, 'rateTables');
        $method->setAccessible(true);
        $tables = json_encode($method->invoke(app(QuotePdfController::class), $quote));

        $this->assertStringContainsString('TEST CARTON', $tables);
        $this->assertStringContainsString('TEST CARTON (SHOPPING CENTRE)', $tables);
        $this->assertStringNotContainsString('CONSTRUCTION', $tables);
        $this->assertStringNotContainsString('13', $tables);
    }
}
