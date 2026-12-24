<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\CustomerAddress;
use App\Domains\Quotation\Actions\CreateOrderFromEnquiry;
use App\Filament\Pages\CreateOrder;
use App\Support\AddressLines;
use App\Support\AddressNames;
use App\Support\CsnDocumentData;
use App\Support\ItemLabel;
use App\Support\MalaysiaStates;
use App\Support\OrderFormOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One rule for every text that is put together from parts (client, 24 Dec 2026 - a full scan after three reports of the
 * same kind: the State box empty after a save, an item's size shown twice, the area written behind a CSN address):
 *
 *   - a part is written ONCE: not again when the text names it already,
 *   - a part is never LEFT OUT because its name stands inside another name ("Taman Johor Jaya" is not the state Johor),
 *   - joining a second time changes nothing (a save, then another save).
 *
 * Every way the system joins an address with its postcode, city and state goes through the same addresses here, so
 * a new joiner - or a change to one - that breaks the rule fails this test. Dummy names only.
 */
class EachPartOnceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Street, postcode, city, state: each one hard in its own way.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private function addresses(): array
    {
        return [
            // the state's name inside the street and inside the city
            ['8 Jalan Contoh, Taman Johor Jaya', '81100', 'Johor Bahru', 'Johor'],
            // the city's name inside the street
            ['12 Jalan Kajang Utama', '43000', 'Kajang', 'Selangor'],
            // the state's name inside the street and the city
            ['Lot 5, Jalan Kuala Selangor', '45000', 'Kuala Selangor', 'Selangor'],
            // a plain one, and one in capitals
            ['12 Jalan Besi', '41000', 'Klang', 'Selangor'],
            ['LOT 6, JALAN CONTOH', '41000', 'Klang', 'Selangor'],
            // a number in the street that is no postcode, a street with a comma at its end
            ['Lot 12345 Jalan Besi', '43000', 'Kajang', 'Selangor'],
            ['12 Jalan Demo,', '10050', 'George Town', 'Pulau Pinang'],
            // a town whose name ends with its state, and one that is its state
            ['7 Jalan Demo', '20000', 'Kuala Terengganu', 'Terengganu'],
            ['7 Jalan Demo', '75000', 'Melaka', 'Melaka'],
        ];
    }

    /**
     * Every joiner of the system, by its name: street, postcode, city, state in, one text out.
     *
     * @return array<string, callable(string, string, string, string): string>
     */
    private function joiners(): array
    {
        $csn = new \ReflectionMethod(CsnDocumentData::class, 'addressBlock');

        return [
            'order form (CreateOrder::addressWithPostcodeState)' => fn ($a, $p, $c, $s) => CreateOrder::addressWithPostcodeState($a, $p, $s, $c),
            'customer (Customer::addressLine)' => fn ($a, $p, $c, $s) => Customer::addressLine($a, $p, $c, $s),
            'shared line (AddressNames::line)' => fn ($a, $p, $c, $s) => AddressNames::line($a, $p, $c, $s),
            'saved customer address (OrderFormOptions::formatAddress)' => fn ($a, $p, $c, $s) => OrderFormOptions::formatAddress(new CustomerAddress(['address' => $a, 'postcode' => $p, 'city' => $c, 'state' => $s])),
            'portal drop-off (CreateOrderFromEnquiry::dropOffLocationFor)' => fn ($a, $p, $c, $s) => (string) CreateOrderFromEnquiry::dropOffLocationFor(['address' => $a, 'postcode' => $p, 'city' => $c, 'state' => $s]),
            'CSN print (CsnDocumentData::addressBlock)' => fn ($a, $p, $c, $s) => (string) $csn->invoke(app(CsnDocumentData::class), $a, $p, $c, $s, 'ACME INDUSTRIES'),
        ];
    }

    /** The pieces of an address: between commas and line breaks, a postcode in front taken off as a piece of its own. */
    private function pieces(string $address): array
    {
        $pieces = [];

        foreach (preg_split('/[,\n]+/u', $address) ?: [] as $piece) {
            $piece = trim((string) preg_replace('/\s+/u', ' ', $piece));

            if (preg_match('/^(\d{5})\s+(.+)$/u', $piece, $m)) {
                array_push($pieces, $m[1], $m[2]);
            } elseif ($piece !== '') {
                $pieces[] = $piece;
            }
        }

        return array_map('mb_strtolower', $pieces);
    }

    private function assertEachPartOnce(string $joined, string $street, string $postcode, string $city, string $state, string $what): void
    {
        $tail = array_slice($this->pieces($joined), count($this->pieces($street)));
        $count = fn (string $part) => count(array_keys($tail, mb_strtolower($part), true));

        $this->assertStringStartsWith(mb_strtolower(trim($street, ' ,')), mb_strtolower($joined), $what.': the street is kept');
        $this->assertSame(1, $count($postcode), "{$what}: the postcode once in [{$joined}]");
        // a town named as its state: "Melaka, Melaka" on a form (the City and the State box), "Melaka" once on a print
        if (mb_strtolower($city) === mb_strtolower($state)) {
            $this->assertContains($count($city), [1, 2], "{$what}: the town / state in [{$joined}]");
            $this->assertContains(count($tail), [2, 3], "{$what}: nothing else behind the street in [{$joined}]");

            return;
        }

        $this->assertSame(1, $count($city), "{$what}: the city once in [{$joined}]");
        $this->assertSame(1, $count($state), "{$what}: the state once in [{$joined}]");
        $this->assertCount(3, $tail, "{$what}: nothing else behind the street in [{$joined}]");
    }

    public function test_every_joiner_writes_each_part_once_and_leaves_none_out(): void
    {
        foreach ($this->joiners() as $name => $join) {
            foreach ($this->addresses() as [$street, $postcode, $city, $state]) {
                $joined = $join($street, $postcode, $city, $state);
                $this->assertEachPartOnce($joined, $street, $postcode, $city, $state, $name);

                // joined a second time - the address now holds its parts, its record keeps them in their columns too
                // (a CSN, a saved customer address) - nothing is added
                $this->assertSame(
                    $this->pieces($joined),
                    $this->pieces($join($joined, $postcode, $city, $state)),
                    "{$name}: joined twice [{$joined}]",
                );

                // only what is missing is added: the address with its postcode and town, the state in its column.
                // (Not for a town named as its state: "75000 Melaka" alone reads as the state, as "50450 Kuala Lumpur".)
                if (mb_strtolower($city) === mb_strtolower($state)) {
                    continue;
                }

                $partly = AddressNames::line($street, $postcode, $city, null);
                $this->assertSame($this->pieces($joined), $this->pieces($join($partly, $postcode, $city, $state)), "{$name}: the state added to [{$partly}]");
            }
        }
    }

    public function test_an_address_with_its_town_gets_no_area_behind_it(): void
    {
        // the city kept beside an order's address is the area of the price list (client, 24 Dec 2026: the CSN read
        // "..., 81100 JOHOR BAHRU, Johor, Mount Austin")
        $address = 'NO.31, JALAN CONTOH 5/10, TAMAN TEST AUSTIN, 81100 JOHOR BAHRU, Johor';

        foreach ($this->joiners() as $name => $join) {
            if (str_contains($name, 'order form') || str_contains($name, 'customer (')) {
                continue; // the boxes of a form: what is keyed in the City box is the user's own
            }

            $this->assertSame($this->pieces($address), $this->pieces($join($address, '81100', 'Test Austin', 'Johor')), $name);
        }

        $this->assertTrue(AddressNames::hasTown('12 Jalan Besi, 81100 Johor Bahru'));
        $this->assertTrue(AddressNames::hasTown('12 Jalan Besi, 81750, Masai'));
        $this->assertFalse(AddressNames::hasTown('12 Jalan Besi, 43000 Selangor'));
        $this->assertFalse(AddressNames::hasTown('Lot 12345 Jalan Besi'));
        $this->assertFalse(AddressNames::hasTown('12 Jalan Besi'));
    }

    public function test_an_address_in_capitals_is_in_capitals_to_its_end(): void
    {
        // the state comes from the State list in its own spelling (client, 24 Dec 2026: "47000 SUNGAI BULOH, Selangor")
        foreach ($this->joiners() as $name => $join) {
            $joined = $join('LOT 6, JALAN CONTOH', '47000', 'Sungai Buloh', 'Selangor');
            $this->assertSame(mb_strtoupper($joined), $joined, $name);

            // an address not in capitals keeps the list's spelling
            $this->assertStringContainsString('Selangor', $join('12 Jalan Besi', '47000', 'Sungai Buloh', 'Selangor'), $name);
        }

        // the State box still reads the list's spelling back
        $this->assertSame(['LOT 6, JALAN CONTOH', '47000', 'SUNGAI BULOH', 'Selangor'], CreateOrder::addressApart('LOT 6, JALAN CONTOH, 47000 SUNGAI BULOH, SELANGOR'));

        // an address saved before: every PDF prints its addresses through AddressLines::three
        $this->assertSame('LOT 6, JALAN CONTOH, 47000 SUNGAI BULOH, SELANGOR', trim(implode(' ', AddressLines::three('LOT 6, JALAN CONTOH, 47000 SUNGAI BULOH, Selangor', 90))));
        $this->assertSame('12 Jalan Besi, 47000 Sungai Buloh, Selangor', trim(implode(' ', AddressLines::three('12 Jalan Besi, 47000 Sungai Buloh, Selangor', 90))));
        $this->assertFalse(AddressNames::isCapitals('Lot 6, JALAN CONTOH'));
        $this->assertFalse(AddressNames::isCapitals('43000 Kajang'));
    }

    public function test_an_item_shows_its_size_and_weight_once(): void
    {
        $size = 'L 396.24 × W 91.44 × H 60.96 cm';
        $once = fn (string $text, string $part) => substr_count(preg_replace('/\s+/u', '', $text), preg_replace('/\s+/u', '', $part));

        foreach ([
            // named by its size already (a size that fits no band), named plainly, named with another size
            ['Pallet · '.$size.' · 265 kg', $size, 265],
            ['Test Carton', $size, 265],
            ['Test Carton', 'L 40 × W 30 × H 20 cm', 12],
            ['Pallet · L 100 – 150 × W 100 × H 20 cm · 100 kg', 'L 100–150 × W 100 × H 20 cm', 100],
        ] as [$name, $dimensions, $kg]) {
            $label = ItemLabel::name($name, '', $dimensions, $kg);
            $this->assertSame(1, $once($label, $dimensions), $label);
            $this->assertSame(1, $once($label, $kg.' kg'), $label);
            // shown again from what was shown: still once
            $this->assertSame($label, ItemLabel::name($label, '', $dimensions, $kg));
        }

        $this->assertTrue(ItemLabel::holds('Pallet · L 1 × W 2 × H 3 cm', 'l 1 × w 2 × h 3 CM'));
        $this->assertFalse(ItemLabel::holds('Pallet', ''));
    }

    public function test_the_states_of_the_list_are_known_by_their_postcodes(): void
    {
        // every state of the list has postcodes of its own (og:fill-lost-states reads the state from them)
        $found = [];

        for ($first = 0; $first <= 99; $first++) {
            $found[] = MalaysiaStates::ofPostcode(sprintf('%02d000', $first));
        }

        $this->assertEqualsCanonicalizing(MalaysiaStates::ALL, array_values(array_unique(array_filter($found))));
    }
}
