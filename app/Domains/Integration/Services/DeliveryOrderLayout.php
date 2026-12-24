<?php

namespace App\Domains\Integration\Services;

/**
 * What a customer's Delivery Order says, from the lines PaddleOCR read and where they are on the page (user, 2 Dec 2026;
 * from the client's three samples and the O&G document expected from each):
 *
 *   customer and consignor  the company of the letterhead - the one that issued the DO
 *   consignee and address   "Ship To" (never "Bill To": another company on one sample); a DO without the label has the
 *                           party it is addressed to on the left under its title
 *   DO number               D/O No., else Delivery No., else Invoice No., else "No."
 *   quantity, description   the note written by hand on the DO ("Total = 112 (108 ctns + ...)", "1 PLT") - not the
 *                           printed item table. Handwriting is read badly: the page shows a box around what was taken
 *                           for it, to move and read again, and the boxes stay free to type in.
 *
 * Every layout is different, so nothing here is certain: the result opens Create order to be checked and saved.
 */
class DeliveryOrderLayout
{
    protected const COMPANY = '/\b(SDN\.?\s*BHD\.?|BERHAD|BHD\.?|ENTERPRISES?|TRADING|INDUSTRIES|RESOURCES|HOLDINGS|PLT|CORPORATION|MARKETING|ENGINEERING|LOGISTICS|SERVICES)(?=\W|$)/i';

    protected const STOP = '/^(phone|tel|fax|mobile|h\s*\/?\s*p|attention|attn|email|e-mail|p\.?\s*o\.?\s*(number|no)|bill\s*to|item|qty|quantity|description|no\.?$)/i';

    /**
     * @param  list<array{text: string, score: float, box: list<float>}>  $lines
     * @return array<string, mixed>
     */
    public function parse(array $lines, string $sourceFile = ''): array
    {
        $lines = array_values(array_filter($lines, fn ($line) => is_array($line) && trim((string) ($line['text'] ?? '')) !== '' && count((array) ($line['box'] ?? [])) === 4));
        usort($lines, fn (array $a, array $b) => [round($a['box'][1], 2), $a['box'][0]] <=> [round($b['box'][1], 2), $b['box'][0]]);

        $title = $this->title($lines);
        $customer = $this->letterhead($lines, $title);
        $party = $this->shipTo($lines, $title);
        $note = $this->note($lines);
        $quantity = $this->quantity($note['text'], $lines);
        $found = count(array_filter([$customer, $party['name'], $party['address'], $do = $this->doNumber($lines)]));
        // the goods (user, 19 Dec 2026): the rows of the printed item table, one item a row; what is written by hand
        // is left out. A DO with no table that can be found keeps the handwritten note as its one item, as before
        $table = $this->table($lines);
        $items = $table['items'];

        return [
            'reader' => 'paddle',
            'customer_name' => $customer,
            'consignee_name' => $party['name'],
            'consignee_phone' => $party['phone'],
            'deliver_to_address' => $party['address'],
            'delivery_address' => $party['address'],
            'do_number' => $do,
            'quantity' => $quantity,
            'note' => $note['text'],
            // the box on the page: around the item table when there is one, else around the handwritten note
            'areas' => ['note' => $items !== [] && $table['area'] ? $table['area'] : $note['area']],
            'items_from' => $items !== [] ? 'table' : 'note',
            // the table's rows; else one product row: the note as its description, with the quantity
            'lines' => $items !== [] ? $items : ($note['text'] !== '' || $quantity !== ''
                ? [['item_name' => $note['text'] !== '' ? $note['text'] : 'Goods', 'quantity' => $quantity !== '' ? (float) $quantity : 1, 'unit_price' => 0, 'line_total' => 0]]
                : []),
            'raw_text' => mb_substr(implode("\n", array_column($lines, 'text')), 0, 12000),
            'confidence' => (int) round($found / 4 * 100),
            'notes' => 'Read from the uploaded Delivery Order - to be checked',
            'source_file' => $sourceFile,
            'progress' => 100,
        ];
    }

    /** Read with less certainty than this: taken as written by hand, and left out of the item table. */
    private const PRINTED = 0.90;

    /**
     * The rows of the printed item table (user, 19 Dec 2026): found by its heading row - a Description / Item /
     * Particulars heading with a Qty / Quantity heading on the same line. Each quantity under the Qty heading starts
     * a row; the description is what stands in the Description column beside and under it, up to the next quantity.
     * A table without readable quantities gives one item a description line, quantity 1. The table ends at Total,
     * Remarks, Received by and the like. Lines written by hand (read with little certainty) are not used.
     *
     * @param  list<array{text: string, score: float, box: list<float>}>  $lines
     * @return list<array{item_name: string, quantity: float, uom: ?string, unit_price: int, line_total: int}>
     */
    public function tableItems(array $lines): array
    {
        return $this->table($lines)['items'];
    }

    /**
     * The item table: its rows, and its place on the page (left, top, width, height) - the box the page shows.
     *
     * @return array{items: list<array<string, mixed>>, area: ?list<float>}
     */
    public function table(array $lines): array
    {
        $lines = array_values(array_filter($lines, fn ($line) => is_array($line) && trim((string) ($line['text'] ?? '')) !== '' && count((array) ($line['box'] ?? [])) === 4));
        $mid = fn (array $line): float => ($line['box'][1] + $line['box'][3]) / 2;
        $centre = fn (array $line): float => ($line['box'][0] + $line['box'][2]) / 2;
        $isQty = fn (string $text): bool => (bool) preg_match('/^(qty|q\'?ty|qnty|quantity)\b|\bqty\.?$/i', trim($text));
        $isDesc = fn (string $text): bool => (bool) preg_match('/^(item\s+)?(descriptions?|particulars?|goods description|product(\s+(name|description))?|item\s*name|items?)\b/i', trim($text));

        // the heading row: the Description heading that has a Qty heading on its line ("Description" before "Item")
        $heads = array_values(array_filter($lines, fn (array $line) => $isDesc($line['text']) && mb_strlen(trim($line['text'])) <= 40));
        usort($heads, fn (array $a, array $b) => [(int) ! preg_match('/desc|partic/i', $a['text']), $a['box'][1]] <=> [(int) ! preg_match('/desc|partic/i', $b['text']), $b['box'][1]]);
        $desc = $qty = null;

        foreach ($heads as $head) {
            $same = array_values(array_filter($lines, fn (array $line) => $line !== $head && abs($mid($line) - $mid($head)) < 0.015 && $isQty($line['text'])));

            if ($same !== []) {
                [$desc, $qty] = [$head, $same[0]];
                break;
            }
        }

        if (! $desc || ! $qty) {
            return ['items' => [], 'area' => null];
        }

        // the columns, from the headings on that line: each runs to half way to its neighbours
        $row = array_values(array_filter($lines, fn (array $line) => abs($mid($line) - $mid($desc)) < 0.015));
        usort($row, fn (array $a, array $b) => $a['box'][0] <=> $b['box'][0]);
        $span = function (array $head) use ($row): array {
            $index = array_search($head, $row, true);
            $before = $row[$index - 1] ?? null;
            $after = $row[$index + 1] ?? null;

            return [$before ? ($before['box'][2] + $head['box'][0]) / 2 : 0.0, $after ? ($head['box'][2] + $after['box'][0]) / 2 : 1.0];
        };
        // the description starts at its heading (a "No." column before it is not part of it)
        $descSpan = [max(0.0, $desc['box'][0] - 0.02), $span($desc)[1]];
        $qtySpan = $span($qty);
        $uomHead = array_values(array_filter($row, fn (array $line) => (bool) preg_match('/^(uom|u\/m|u\.o\.m\.?|unit)$/i', trim($line['text']))))[0] ?? null;
        $uomSpan = $uomHead ? $span($uomHead) : null;
        $in = fn (array $line, array $range): bool => $centre($line) >= $range[0] && $centre($line) < $range[1];

        // the table's body: under the headings, down to the totals / remarks / signatures
        $top = max($desc['box'][3], $qty['box'][3]) - 0.002;
        $bottom = 0.92;

        foreach ($lines as $line) {
            if ($line['box'][1] > $top && $line['box'][1] < $bottom
                && preg_match('/^(total|sub[- ]?total|grand total|memo\b|remarks?\b|notes?\s*:|received\b|goods received|issued by|prepared by|checked by|delivered by|authori[sz]ed|signature|terms\b|e\.?\s?&\s?o\.?\s?e|customer\'?s? (chop|signature)|driver\b)/i', trim($line['text']))) {
                $bottom = $line['box'][1];
            }
        }

        $body = array_values(array_filter($lines, fn (array $line) => $line['box'][1] > $top && $mid($line) < $bottom && (float) $line['score'] > self::PRINTED));
        usort($body, fn (array $a, array $b) => [round($a['box'][1], 3), $a['box'][0]] <=> [round($b['box'][1], 3), $b['box'][0]]);
        $names = array_values(array_filter($body, fn (array $line) => $in($line, $descSpan)));
        $anchors = array_values(array_filter($body, fn (array $line) => $in($line, $qtySpan) && preg_match('/^\d[\d,]*(\.\d+)?\s*[A-Za-z]{0,10}\.?$/', trim($line['text']))));
        $item = fn (string $name, float $quantity, ?string $uom): array => [
            'item_name' => $name !== '' ? $name : 'Goods', 'quantity' => $quantity > 0 ? $quantity : 1.0, 'uom' => $uom, 'unit_price' => 0, 'line_total' => 0,
        ];

        // the box: the heading row and the rows read under it, across the table's headings
        $used = [...$row, ...array_filter($body, fn (array $line) => $line['box'][0] >= min(array_map(fn ($l) => $l['box'][0], $row)) - 0.03)];
        $left = max(0, min(array_map(fn ($l) => $l['box'][0], $used)) - 0.02);
        $right = min(1, max(array_map(fn ($l) => $l['box'][2], $used)) + 0.02);
        $areaTop = max(0, min(array_map(fn ($l) => $l['box'][1], $row)) - 0.01);
        $areaBottom = min(1, max(array_map(fn ($l) => $l['box'][3], $used)) + 0.01);
        $area = [round($left, 4), round($areaTop, 4), round($right - $left, 4), round($areaBottom - $areaTop, 4)];

        if ($anchors === []) {
            return ['items' => array_map(fn (array $line) => $item(trim($line['text']), 1.0, null), $names), 'area' => $area];
        }

        $items = [];

        foreach ($anchors as $index => $anchor) {
            // a line is of this row when it starts level with the quantity (within half a line: rows stand close
            // together and are read a little higher or lower) or under it, before the next quantity
            $half = fn (array $a): float => ($a['box'][3] - $a['box'][1]) / 2;
            $from = $index === 0 ? $top : $anchor['box'][1] - $half($anchor);
            $to = isset($anchors[$index + 1]) ? $anchors[$index + 1]['box'][1] - $half($anchors[$index + 1]) : $bottom;
            $inRow = fn (array $line): bool => $line['box'][1] >= $from && $line['box'][1] < $to;
            preg_match('/^(\d[\d,]*(?:\.\d+)?)\s*([A-Za-z]{0,10})/', trim($anchor['text']), $m);
            $uom = $uomSpan ? trim(implode(' ', array_column(array_filter($body, fn (array $line) => $in($line, $uomSpan) && $inRow($line)), 'text'))) : '';

            $items[] = $item(
                trim(preg_replace('/\s+/', ' ', implode(' ', array_column(array_filter($names, $inRow), 'text')))),
                (float) str_replace(',', '', $m[1] ?? '1'),
                ($uom !== '' ? $uom : ($m[2] ?? '')) ?: null,
            );
        }

        return ['items' => $items, 'area' => $area];
    }

    /** The text of a piece of the page read again (the box), in reading order. */
    public function text(array $lines): string
    {
        usort($lines, fn (array $a, array $b) => [round($a['box'][1], 2), $a['box'][0]] <=> [round($b['box'][1], 2), $b['box'][0]]);

        return trim((string) preg_replace('/\s+/', ' ', implode(' ', array_column($lines, 'text'))));
    }

    /** "12" from "Total = 12" or from "12 ctns" / "1 PLT" in a note. */
    public function quantityIn(string $note): string
    {
        if (preg_match('/total\s*[=:]\s*(\d{1,5})(?!\d)/i', $note, $m)) {
            return $m[1];
        }

        return preg_match('/(?<![\d.])(\d{1,4})\s*(plts?|pallets?|ctns?|cartons?|bdls?|bundles?|rolls?|drums?|bags?|box(es)?|pcs|units?)\b/i', $note, $m) ? $m[1] : '';
    }

    /** The line that names the document ("DELIVERY ORDER"): the letterhead is above it, the addressed party below. */
    protected function title(array $lines): ?array
    {
        foreach ($lines as $line) {
            if ($line['box'][1] < 0.4 && preg_match('/^(delivery\s*(order|note)|d\s*\/\s*o|tax\s*invoice|invoice)$/i', trim($line['text'], " .:\t"))) {
                return $line;
            }
        }

        return null;
    }

    protected function letterhead(array $lines, ?array $title): string
    {
        $limit = $title ? $title['box'][1] : 0.25;
        $best = null;

        foreach ($lines as $line) {
            if ($line['box'][1] >= $limit || ! preg_match(self::COMPANY, $line['text'])) {
                continue;
            }

            // the letterhead's name is its largest line
            if ($best === null || ($line['box'][3] - $line['box'][1]) > ($best['box'][3] - $best['box'][1]) * 1.15) {
                $best = $line;
            }
        }

        // the registration number after the name is not part of it: "(1594296-W)"
        return $best ? trim((string) preg_replace('/\s*\(?\b\d{5,}[-\s]?[A-Z]?\)?\s*$/', '', $best['text'])) : '';
    }

    /** @return array{name: string, address: string, phone: string} */
    protected function shipTo(array $lines, ?array $title): array
    {
        $label = null;

        foreach (['/^(ship(ped|ping)?|deliver(y|ed)?|consign(ed)?)\s*to\b/i', '/^consignee\b/i', '/^(bill(ed)?|sold)\s*to\b/i'] as $pattern) {
            foreach ($lines as $line) {
                if (preg_match($pattern, trim($line['text']))) {
                    $label = $line;
                    break 2;
                }
            }
        }

        $block = [];

        if ($label) {
            // a name on the label's own line: "Ship To: ACME"
            $rest = trim((string) preg_replace('/^[^:]*:\s*/', '', $label['text']));

            if (str_contains($label['text'], ':') && $rest !== '') {
                $block[] = ['text' => $rest, 'box' => $label['box'], 'score' => $label['score']];
            }

            $block = array_merge($block, $this->column($lines, $label['box'][0], $label['box'][3], $label['box'][3]));
        } elseif ($title) {
            // no label: the party the DO is addressed to, on the left under the title
            foreach ($lines as $line) {
                if ($line['box'][1] > $title['box'][3] && $line['box'][1] < $title['box'][3] + 0.1 && $line['box'][0] < 0.3 && ! preg_match(self::STOP, trim($line['text']))) {
                    $block = array_merge([$line], $this->column($lines, $line['box'][0], $line['box'][3], $line['box'][3]));
                    break;
                }
            }
        }

        $phone = '';
        $kept = [];

        foreach ($block as $line) {
            if (preg_match('/^(phone|tel|mobile|h\s*\/?\s*p)[^0-9+]*([+0-9][0-9 \-]{6,})/i', trim($line['text']), $m)) {
                $phone = $phone !== '' ? $phone : trim($m[2], ' -.');

                continue;
            }

            $kept[] = trim($line['text'], " ,.\t");
        }

        $kept = array_values(array_filter($kept, fn (string $text) => $text !== ''));

        // the name is above the address. Several lines before the address ("Vessel 300" / "Masters & Owners of Vessel
        // 300" / "c/o Demo Shipping"): the fullest one that is not a "c/o" is the name, the others stay with the address
        $isAddress = fn (string $text) => (bool) preg_match('/^(no\.?\s*\d|lot\b|\d)|\b(jalan|jln|lorong|taman|tmn|persiaran|kampung|bandar|level|block|blok)\b|\b\d{5}\b/i', $text);
        $leading = [];

        foreach ($kept as $n => $text) {
            if ($n > 0 && $isAddress($text)) {
                break;
            }

            $leading[$n] = $text;
        }

        $names = array_filter($leading, fn (string $text) => ! preg_match('/^c\s*\/\s*o\b/i', $text));
        $nameAt = $names === [] ? 0 : array_key_first(array_filter($names, fn (string $text) => mb_strlen($text) === max(array_map('mb_strlen', $names))));
        $name = $kept[$nameAt] ?? '';
        unset($kept[$nameAt]);
        // a line above the address that only repeats part of the name ("Vessel 300") is not kept. A line of the address
        // itself always is (full scan, 24 Dec 2026): "Johor" under a name like "ACME JOHOR SDN BHD" was dropped
        $rest = array_values(array_filter($kept, fn (string $text, int $n) => $name === '' || ! isset($leading[$n]) || mb_stripos($name, $text) === false, ARRAY_FILTER_USE_BOTH));

        return ['name' => $name, 'address' => implode(', ', $rest), 'phone' => $phone];
    }

    /**
     * The lines under a point that start at the same left edge, until the block ends: a gap, a telephone line
     * (kept, as the last), or a word that starts something else.
     */
    protected function column(array $lines, float $left, float $from, float $bottom): array
    {
        $block = [];

        foreach ($lines as $line) {
            if ($line['box'][1] < $from - 0.004 || abs($line['box'][0] - $left) > 0.04) {
                continue;
            }

            if ($line['box'][1] - $bottom > 0.04 || count($block) >= 8) {
                break;
            }

            $text = trim($line['text']);

            if (preg_match('/^(phone|tel|mobile|h\s*\/?\s*p)/i', $text)) {
                $block[] = $line;
                break;
            }

            if (preg_match(self::STOP, $text)) {
                break;
            }

            $block[] = $line;
            $bottom = $line['box'][3];
        }

        return $block;
    }

    protected function doNumber(array $lines): string
    {
        $labels = [
            '/^d\s*\/?\s*o\.?\s*(no|number|#)\.?\s*[:.]?\s*(?<value>.*)$/i',
            '/^delivery\s*(order)?\s*(no|number|#)\.?\s*[:.]?\s*(?<value>.*)$/i',
            '/^invoice\s*(no|number|#)\.?\s*[:.]?\s*(?<value>.*)$/i',
            '/^no\.?\s*[:.]\s*(?<value>.*)$/i',
        ];

        foreach ($labels as $pattern) {
            foreach ($lines as $line) {
                if (! preg_match($pattern, trim($line['text']), $m)) {
                    continue;
                }

                $value = $m['value'];

                // the number in its own box, to the right on the same row
                if (! preg_match('/\d/', $value)) {
                    $value = '';
                    $middle = ($line['box'][1] + $line['box'][3]) / 2;
                    $nearest = null;

                    foreach ($lines as $other) {
                        if ($other['box'][0] < $line['box'][2] - 0.01 || abs(($other['box'][1] + $other['box'][3]) / 2 - $middle) > 0.012 || ! preg_match('/\d/', $other['text'])) {
                            continue;
                        }

                        if ($nearest === null || $other['box'][0] < $nearest['box'][0]) {
                            $nearest = $other;
                        }
                    }

                    $value = $nearest['text'] ?? '';
                }

                $value = trim((string) preg_replace('/\s*-\s*/', '-', trim($value)), " -:.\t");

                if ($value !== '') {
                    return mb_substr($value, 0, 60);
                }
            }
        }

        return '';
    }

    /**
     * What was written by hand in the body of the page: the lines read with less certainty (print is read near
     * 100%), not a label and not at the page's edge. Its place is the box the page shows.
     *
     * @return array{text: string, area: list<float>}
     */
    protected function note(array $lines): array
    {
        $hand = array_values(array_filter($lines, fn (array $line) => (float) $line['score'] <= 0.96
            && $line['box'][1] >= 0.3 && $line['box'][1] <= 0.78 && $line['box'][0] >= 0.03
            && ! str_contains($line['text'], ':') && mb_strlen(trim($line['text'])) >= 2));

        if ($hand === []) {
            return ['text' => '', 'area' => [0.15, 0.45, 0.7, 0.22]];
        }

        $left = max(0, min(array_map(fn ($l) => $l['box'][0], $hand)) - 0.03);
        $top = max(0, min(array_map(fn ($l) => $l['box'][1], $hand)) - 0.02);
        $right = min(1, max(array_map(fn ($l) => $l['box'][2], $hand)) + 0.03);
        $bottom = min(1, max(array_map(fn ($l) => $l['box'][3], $hand)) + 0.02);

        return ['text' => $this->text($hand), 'area' => [round($left, 4), round($top, 4), round($right - $left, 4), round($bottom - $top, 4)]];
    }

    protected function quantity(string $note, array $lines): string
    {
        return $this->quantityIn($note);
    }
}
