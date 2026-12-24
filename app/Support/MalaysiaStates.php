<?php

namespace App\Support;

/**
 * The states and federal territories of Malaysia, for a State drop-down (user, 19 Dec 2026: the portal order form's
 * State was a text box). name() turns an older typed value ("Penang", "KL", "JOHOR") into the list's spelling.
 */
class MalaysiaStates
{
    public const ALL = [
        'Johor', 'Kedah', 'Kelantan', 'Kuala Lumpur', 'Labuan', 'Melaka', 'Negeri Sembilan', 'Pahang', 'Perak', 'Perlis',
        'Pulau Pinang', 'Putrajaya', 'Sabah', 'Sarawak', 'Selangor', 'Terengganu',
    ];

    public const ALIASES = [
        'penang' => 'Pulau Pinang', 'p. pinang' => 'Pulau Pinang', 'malacca' => 'Melaka', 'kl' => 'Kuala Lumpur',
        'wp kuala lumpur' => 'Kuala Lumpur', 'w.p. kuala lumpur' => 'Kuala Lumpur', 'wilayah persekutuan kuala lumpur' => 'Kuala Lumpur',
        'wp labuan' => 'Labuan', 'w.p. labuan' => 'Labuan', 'wp putrajaya' => 'Putrajaya', 'w.p. putrajaya' => 'Putrajaya',
        'n. sembilan' => 'Negeri Sembilan', 'n9' => 'Negeri Sembilan', 'trengganu' => 'Terengganu',
    ];

    /**
     * The first two digits of a postcode and the state they belong to (Pos Malaysia's ranges), with the few places
     * that sit inside another state's range. Used only to put back a state that an address lost (og:fill-lost-states),
     * never to fill a State box on its own.
     */
    private const POSTCODE_RANGES = [
        'Perlis' => [[1, 2]], 'Kedah' => [[5, 9]], 'Pulau Pinang' => [[10, 14]], 'Kelantan' => [[15, 18]],
        'Terengganu' => [[20, 24]], 'Pahang' => [[25, 28], [39, 39], [49, 49], [69, 69]], 'Perak' => [[30, 36]],
        'Selangor' => [[40, 48], [63, 64], [68, 68]], 'Kuala Lumpur' => [[50, 60]], 'Putrajaya' => [[62, 62]],
        'Negeri Sembilan' => [[70, 73]], 'Melaka' => [[75, 78]], 'Johor' => [[79, 86]], 'Labuan' => [[87, 87]],
        'Sabah' => [[88, 91]], 'Sarawak' => [[93, 98]],
    ];

    /** The state of a 5-digit postcode ("81100" - Johor); null when the number is no postcode of a state. */
    public static function ofPostcode(?string $postcode): ?string
    {
        $postcode = trim((string) $postcode);

        if (! preg_match('/^\d{5}$/', $postcode)) {
            return null;
        }

        $first = (int) substr($postcode, 0, 2);

        foreach (self::POSTCODE_RANGES as $state => $ranges) {
            foreach ($ranges as [$from, $to]) {
                if ($first >= $from && $first <= $to) {
                    return $state;
                }
            }
        }

        return null;
    }

    /** The list's spelling of a typed state; a value not known is kept as typed. */
    public static function name(?string $typed): ?string
    {
        $key = mb_strtolower(trim((string) $typed));

        if ($key === '') {
            return null;
        }

        foreach (self::ALL as $state) {
            if (mb_strtolower($state) === $key) {
                return $state;
            }
        }

        return self::ALIASES[$key] ?? trim((string) $typed);
    }
}
