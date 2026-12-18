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
