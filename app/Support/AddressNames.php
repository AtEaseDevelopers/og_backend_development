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

    /**
     * An address saved while the state was looked for anywhere in the line (before 24 Dec 2026), with its state put
     * back: "8 Jalan Contoh, Taman Johor Jaya, 81100 Johor Bahru" - "..., 81100 Johor Bahru, Johor". Null when the
     * address lost nothing. Only what that rule could have dropped is put back:
     *
     *   - the address ends with its postcode (and city) and names no state, and
     *   - the street holds the name of the postcode's own state inside another name (that is why it was left out).
     *
     * An address whose state was never keyed in, or whose street names another state than its postcode's, is left.
     */
    public static function withLostState(?string $address): ?string
    {
        $address = trim((string) $address);
        $parts = \App\Filament\Pages\CreateOrder::addressApart($address);

        if ($parts === null || $parts[3] !== '') {
            return null;
        }

        [$street, $postcode, $city] = $parts;
        $state = MalaysiaStates::ofPostcode($postcode);

        if ($state === null || mb_stripos($street, $state) === false) {
            return null;
        }

        $fixed = \App\Filament\Pages\CreateOrder::addressWithPostcodeState($street, $postcode, $state, $city);

        return $fixed !== $address && (\App\Filament\Pages\CreateOrder::addressApart($fixed)[3] ?? '') === $state ? $fixed : null;
    }
}
