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

    /** A word that, in front of a state's name, makes the name of a town: "Kuala Selangor", "Hulu Terengganu". */
    private const TOWN_WORDS = ['kuala', 'hulu', 'ulu', 'kota', 'bandar', 'pekan', 'sungai', 'sg', 'pulau', 'tanjung', 'tg', 'bukit', 'bkt', 'teluk', 'kampung', 'kg', 'taman', 'tmn', 'jalan', 'jln', 'lorong', 'seri', 'sri', 'alor', 'batu', 'ayer', 'air', 'pasir', 'parit', 'simpang', 'pantai', 'padang', 'gunung', 'new', 'old', 'north', 'south', 'east', 'west', 'utara', 'selatan', 'timur', 'barat', 'baru', 'lama'];

    /** Whether a text is the name of a state (an older spelling too). */
    public static function isState(?string $text): bool
    {
        return in_array(MalaysiaStates::name($text), MalaysiaStates::ALL, true);
    }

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

                if ($same($behind)) {
                    return true;
                }

                // the city: what follows it is a state ("Kajang Selangor"), not the rest of another town's name
                if ($kind === self::CITY && str_starts_with($behind, $part.' ') && static::isState(mb_substr($behind, mb_strlen($part) + 1))) {
                    return true;
                }

                // the state: not when it is the end of the town's own name (full scan, 24 Dec 2026: "20000 Kuala
                // Terengganu" names the town, not the state - the state was left out)
                if ($kind === self::STATE && str_ends_with($behind, ' '.$part)) {
                    $before = explode(' ', trim(mb_substr($behind, 0, mb_strlen($behind) - mb_strlen($part))));

                    if (! in_array(end($before), self::TOWN_WORDS, true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The postcode, city and state an address does not name yet; a part it names already, or an empty one, is null.
     *
     * @return array{postcode: ?string, city: ?string, state: ?string}
     */
    public static function fresh(?string $address, mixed $postcode, mixed $city, mixed $state): array
    {
        $parts = [self::POSTCODE => $postcode, self::CITY => $city, self::STATE => $state];

        foreach ($parts as $kind => $part) {
            $part = trim(is_scalar($part) ? (string) $part : '', " \t\n\r,");
            $parts[$kind] = $part !== '' && ! static::has($address, $part, $kind) ? static::inCaseOf($address, $part) : null;
        }

        // an address that has its town behind its postcode is complete: the city kept beside it is the area of the
        // price list then ("Mount Austin" for "..., 81100 JOHOR BAHRU"), not a second town to write behind it
        // (client, 24 Dec 2026: CSN - "..., 81100 JOHOR BAHRU, Johor, Mount Austin")
        if (static::hasTown($address)) {
            $parts[self::CITY] = null;
        }

        return $parts;
    }

    /** Whether the address names a town behind its postcode: "81100 Johor Bahru", "81750, Masai" (not "43000 Selangor"). */
    public static function hasTown(?string $address): bool
    {
        $state = fn (string $text) => in_array(MalaysiaStates::name($text), MalaysiaStates::ALL, true);
        $pieces = array_values(array_filter(array_map(fn ($piece) => trim((string) preg_replace('/\s+/u', ' ', $piece)), preg_split('/[,\n]+/u', (string) $address) ?: []), fn ($piece) => $piece !== ''));

        foreach ($pieces as $n => $piece) {
            if (preg_match('/^\d{5}\s+(.+)$/u', $piece, $m) && ! $state($m[1])) {
                return true;
            }

            if (preg_match('/^\d{5}$/', $piece) && isset($pieces[$n + 1]) && ! $state($pieces[$n + 1]) && ! preg_match('/\d/', $pieces[$n + 1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the address is written in capitals: its street (what stands before the postcode, a state at its end
     * aside) has letters and none of them small.
     */
    public static function isCapitals(?string $address): bool
    {
        $street = preg_split('/(?<!\d)\d{5}(?!\d)/u', (string) $address, 2)[0] ?? '';
        $pieces = array_filter(preg_split('/[,\n]+/u', $street) ?: [], fn ($piece) => trim($piece) !== '' && ! in_array(MalaysiaStates::name(trim($piece)), MalaysiaStates::ALL, true));
        $text = implode(' ', $pieces);

        return (bool) preg_match('/\p{Lu}/u', $text) && ! preg_match('/\p{Ll}/u', $text);
    }

    /** A part to write behind an address, in capitals when the address is ("..., 47000 SUNGAI BULOH, SELANGOR"). */
    public static function inCaseOf(?string $address, string $part): string
    {
        return static::isCapitals($address) ? mb_strtoupper($part) : $part;
    }

    /**
     * An address written in capitals, wholly in capitals (client, 24 Dec 2026: CSN - "47000 SUNGAI BULOH, Selangor",
     * the state came from the State list in its own spelling). An address not in capitals is left as it is.
     */
    public static function capitals(?string $address): string
    {
        return static::isCapitals($address) ? mb_strtoupper((string) $address) : (string) $address;
    }

    /**
     * An address with its postcode, city and state behind it, each part once (client, 24 Dec 2026 - full scan): the
     * address of an order holds them already ("5 Jalan Demo, 10050 George Town") and its record keeps them in their
     * own columns too, so a plain join printed "..., 10050 George Town, 10050, George Town, Pulau Pinang". Every
     * page that joins an address with its parts goes through here; a part the address does not name is still added.
     */
    public static function line(?string $address, mixed $postcode, mixed $city, mixed $state, string $glue = ', '): string
    {
        $address = trim((string) $address, " \t\n\r,");

        return implode($glue, array_filter([$address, ...array_values(static::fresh($address, $postcode, $city, $state))], fn ($part) => $part !== null && $part !== ''));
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
