<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Uom;
use Tests\TestCase;

/**
 * The sizes of a measurement product (client, 7 Dec 2026): under a heading per product, the products and their sizes
 * from the smallest to the biggest, not by the alphabet ("31-50 kg" came before "up to 30 kg", "Big Carton" before
 * "Carton").
 */
class MeasurementSizeOrderTest extends TestCase
{
    public function test_sizes_are_grouped_by_product_from_the_smallest_to_the_biggest(): void
    {
        $size = function (int $id, string $product, string $name, array $limits): Uom {
            $row = new Uom(['name' => $product.' · '.$name, 'base_item' => $product] + $limits);
            $row->id = $id;

            return $row;
        };
        $big = ['min_lwh' => 150, 'max_lwh' => 249, 'max_length' => 90];
        $small = ['min_lwh' => 0, 'max_lwh' => 149, 'max_length' => 60];

        $groups = Uom::groupedSizes([
            $size(1, 'Big Carton', '31–50 kg', $big + ['min_weight' => 31, 'max_weight' => 50]),
            $size(2, 'Big Carton', '51–70 kg', $big + ['min_weight' => 51, 'max_weight' => 70]),
            $size(3, 'Big Carton', 'up to 30 kg', $big + ['min_weight' => 0, 'max_weight' => 30]),
            $size(4, 'Carton', '31–50 kg', $small + ['min_weight' => 31, 'max_weight' => 50]),
            $size(5, 'Carton', 'up to 30 kg', $small + ['min_weight' => 0, 'max_weight' => 30]),
            // no upper limit: the last of its product
            $size(6, 'Carton', 'from 51 kg', ['max_length' => 60, 'min_weight' => 51]),
        ]);

        $this->assertSame(['Carton', 'Big Carton'], array_keys($groups));
        $this->assertSame([5 => 'up to 30 kg', 4 => '31–50 kg', 6 => 'from 51 kg'], $groups['Carton']);
        $this->assertSame([3 => 'up to 30 kg', 1 => '31–50 kg', 2 => '51–70 kg'], $groups['Big Carton']);
    }
}
