<?php

namespace App\Support;

/**
 * Whether an address line already says the postcode, the city or the state of its boxes, so that the part is not
 * written a second time when the boxes are put behind the line ("..., 43000 Kajang, Selangor").
 *
 * The part must stand as a piece of its own (client, 24 Dec 2026): the State box went empty after a save when the
 * street only held the state's name inside another name - "Taman Johor Jaya" is not the state Johor, "Johor Bahru"
 * is the city and not the state, "Jalan Kajang Utama" is not the city Kajang. It was looked for anywhere in the line.
 *
 *   postcode  the same number somewhere in the line, not part of a longer number
 *   city      a piece between commas that is the city, or the words right behind a postcode ("43000 Kajang Selangor")
 *   state     a piece between commas that is the state (an older spelling too: "Penang"), or the last words behind
 *             a postcode
 */
class AddressNames
{
    public const POSTCODE = 'postcode';

    public const CITY = 'city';

    public const STATE = 'state';

    public static function has(?string $address, ?string $part, string $kind): bool
    {
        $plain = fn (?string $text) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r,"));
        $address = trim((string) $address);
        $part = $plain($part);

        if ($address === '' || $part === '') {
            return false;
        }

        if ($kind === self::POSTCODE) {
            return (bool) preg_match('/(?<!\d)'.preg_quote($part, '/').'(?!\d)/u', $address);
        }

        $same = fn (string $piece) => $piece === $part
            || ($kind === self::STATE && mb_strtolower((string) MalaysiaStates::name($piece)) === mb_strtolower((string) MalaysiaStates::name($part)));

        foreach (preg_split('/[,\n]+/u', $address) ?: [] as $piece) {
            $piece = $plain($piece);

            if ($piece === '') {
                continue;
            }

            if ($same($piece)) {
                return true;
            }

            // the words behind a postcode: the city first, the state last ("43000 Kajang Selangor")
            if (preg_match('/^\d{5}\s+(.+)$/u', $piece, $m)) {
                $behind = $m[1];

                if ($same($behind)
                    || ($kind === self::CITY && str_starts_with($behind, $part.' '))
                    || ($kind === self::STATE && str_ends_with($behind, ' '.$part))) {
                    return true;
                }
            }
        }

        return false;
    }
}
