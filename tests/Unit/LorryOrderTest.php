<?php

namespace Tests\Unit;

use App\Domains\MasterData\Models\Uom;
use PHPUnit\Framework\TestCase;

/** The chartered lorries in a dropdown: 3 Ton first, then by the feet (user, 2 Dec 2026). */
class LorryOrderTest extends TestCase
{
    public function test_ton_lorries_come_first_then_by_feet(): void
    {
        $names = ['10 FT Lorry', '15 FT Lorry', '20 FT Lorry', '24 FT Lorry', '3 Ton Lorry', '30 FT Lorry', '40 FT Lorry', 'Trailer', '1 Ton Lorry'];
        usort($names, fn (string $a, string $b) => Uom::lorryOrder($a) <=> Uom::lorryOrder($b));

        $this->assertSame(['1 Ton Lorry', '3 Ton Lorry', '10 FT Lorry', '15 FT Lorry', '20 FT Lorry', '24 FT Lorry', '30 FT Lorry', '40 FT Lorry', 'Trailer'], $names);
    }
}
