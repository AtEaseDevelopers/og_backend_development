<?php

namespace App\Domains\Integration\Services;

class QuotationOcrParser
{
    /**
     * @return array<string, mixed>
     */
    public function parse(string $text, string $sourceFile): array
    {
        $lines = collect(preg_split("/\r\n|\n|\r/", $text) ?: [])
            ->map(fn (string $line): string => trim($line))
            ->filter()
            ->values();

        $customerName = $this->extractCustomerName($lines->all());
        $deliveryAddress = $this->extractDeliveryAddress($lines->all());
        $parsedLines = $this->extractLineItems($lines->all());

        if ($parsedLines === []) {
            $parsedLines = [[
                'item_name' => 'Extracted goods / service',
                'quantity' => 1,
                'unit_price' => 0,
                'line_total' => 0,
            ]];
        }

        $confidence = $this->confidenceScore($customerName, $deliveryAddress, $parsedLines, $text);

        $first = $parsedLines[0];

        // a customer's Delivery Order (user, 26 Nov 2026): its number, and the party it is delivered to
        $deliverTo = $this->extractDeliverTo($lines->all());

        return [
            'customer_name' => $customerName,
            'consignee_name' => $deliverTo['name'] ?? $customerName,
            'do_number' => $this->extractDoNumber($lines->all()),
            'deliver_to_address' => $deliverTo['address'] ?? null,
            'delivery_address' => $deliveryAddress,
            'delivery_postcode' => $this->extractPostcode($deliveryAddress),
            'delivery_state' => $this->extractState($deliveryAddress),
            'delivery_city' => $this->extractCity($deliveryAddress),
            'lines' => $parsedLines,
            'item_name' => $first['item_name'],
            'quantity' => $first['quantity'],
            'unit_price' => $first['unit_price'],
            'line_total' => $first['line_total'],
            'raw_text' => mb_substr($text, 0, 12000),
            'text_length' => mb_strlen($text),
            'notes' => 'Extracted from uploaded document — requires human review',
            'confidence' => $confidence,
            'source_file' => $sourceFile,
            'progress' => 100,
        ];
    }

    /** @param  list<string>  $lines */
    private function extractCustomerName(array $lines): string
    {
        foreach ($lines as $line) {
            if (preg_match('/(.+(?:Sdn\.?\s*Bhd\.?|Bhd|Enterprise|Trading|Logistics|Transport|Industries).+)/i', $line, $matches)) {
                return trim($matches[1]);
            }
        }

        foreach ($lines as $line) {
            if (mb_strlen($line) >= 6 && ! preg_match('/^(quotation|invoice|date|tel|fax|email|no\.)/i', $line)) {
                return $line;
            }
        }

        return '';
    }

    /** "DO No: DO-12345", "D/O No. 123", "Delivery Order No : A1234" (same line or the next). @param  list<string>  $lines */
    private function extractDoNumber(array $lines): ?string
    {
        foreach ($lines as $i => $line) {
            if (preg_match('/\b(?:D\/?O|Delivery\s+Order)\s*(?:No\.?|Number|#)\s*[:.]?\s*([A-Z0-9][A-Z0-9\/\-]{2,})/i', $line, $m)) {
                return strtoupper(trim($m[1]));
            }

            if (preg_match('/\b(?:D\/?O|Delivery\s+Order)\s*(?:No\.?|Number|#)\s*[:.]?\s*$/i', $line) && preg_match('/^([A-Z0-9][A-Z0-9\/\-]{2,})/i', (string) ($lines[$i + 1] ?? ''), $m)) {
                return strtoupper(trim($m[1]));
            }
        }

        return null;
    }

    /**
     * The party under "Deliver to", "Ship to" or "Delivery address": its name (the first line) and address (the lines
     * after it, up to the postcode / state line).
     *
     * @param  list<string>  $lines
     * @return array{name?: string, address?: string}
     */
    private function extractDeliverTo(array $lines): array
    {
        foreach ($lines as $i => $line) {
            if (! preg_match('/^(?:deliver(?:y)?\s*(?:to|address)|ship\s*to|consignee)\s*[:.]?\s*(.*)$/i', $line, $m)) {
                continue;
            }

            $block = array_values(array_filter(array_merge([trim($m[1])], array_slice($lines, $i + 1, 6)), 'strlen'));
            $address = [];

            foreach (array_slice($block, 1) as $next) {
                if (preg_match('/^(attn|attention|tel|phone|fax|email|date|terms|d\/?o|p\.?o)\b/i', $next)) {
                    break;
                }

                $address[] = $next;

                if (preg_match('/\b\d{5}\b/', $next) || preg_match('/(selangor|johor|penang|pulau pinang|kuala lumpur|melaka|negeri|sarawak|sabah|perak|pahang|kedah|kelantan|terengganu|perlis|wilayah)/i', $next)) {
                    break;
                }
            }

            return array_filter(['name' => $block[0] ?? null, 'address' => implode("\n", $address) ?: null]);
        }

        return [];
    }

    /** @param  list<string>  $lines */
    private function extractDeliveryAddress(array $lines): string
    {
        $addressLines = [];

        foreach ($lines as $index => $line) {
            if (preg_match('/\b\d{5}\b/', $line) || preg_match('/(jalan|lorong|lot|taman|persiaran|jln|kg\.|kampung)/i', $line)) {
                $addressLines[] = $line;

                if (isset($lines[$index + 1]) && preg_match('/(selangor|johor|penang|kuala lumpur|melaka|negeri|sarawak|sabah|wilayah)/i', $lines[$index + 1])) {
                    $addressLines[] = $lines[$index + 1];
                }

                break;
            }
        }

        return implode("\n", $addressLines);
    }

    /** @param  list<string>  $lines
     * @return list<array{item_name: string, quantity: float, unit_price: float, line_total: float}>
     */
    private function extractLineItems(array $lines): array
    {
        $items = [];

        foreach ($lines as $line) {
            if (preg_match('/(.+?)\s+(\d+(?:\.\d+)?)\s+(?:RM|MYR)?\s*(\d+(?:[,\.]\d{2})?)\s*$/iu', $line, $matches)) {
                $qty = (float) $matches[2];
                $rate = (float) str_replace(',', '', $matches[3]);

                $items[] = [
                    'item_name' => trim($matches[1]),
                    'quantity' => $qty,
                    'unit_price' => $rate,
                    'line_total' => round($qty * $rate, 2),
                ];

                continue;
            }

            if (preg_match('/(.+?)\s+(?:RM|MYR)\s*(\d+(?:[,\.]\d{2})?)\s*$/iu', $line, $matches)) {
                $rate = (float) str_replace(',', '', $matches[2]);

                $items[] = [
                    'item_name' => trim($matches[1]),
                    'quantity' => 1,
                    'unit_price' => $rate,
                    'line_total' => $rate,
                ];
            }
        }

        return $items;
    }

    /** @param  list<array{item_name: string, quantity: float, unit_price: float, line_total: float}>  $lines */
    private function confidenceScore(string $customerName, string $deliveryAddress, array $lines, string $text): float
    {
        $score = 0.35;

        if ($customerName !== '') {
            $score += 0.2;
        }

        if ($deliveryAddress !== '') {
            $score += 0.15;
        }

        if ($lines !== [] && ($lines[0]['unit_price'] ?? 0) > 0) {
            $score += 0.2;
        }

        if (mb_strlen($text) > 120) {
            $score += 0.1;
        }

        return min(round($score, 2), 0.99);
    }

    private function extractPostcode(string $address): ?string
    {
        return preg_match('/\b(\d{5})\b/', $address, $matches) ? $matches[1] : null;
    }

    private function extractState(string $address): ?string
    {
        $states = ['Selangor', 'Johor', 'Penang', 'Kuala Lumpur', 'Melaka', 'Sabah', 'Sarawak', 'Perak', 'Negeri Sembilan'];

        // the state standing as a piece of its own comes first (client, 24 Dec 2026): "Jalan Johor, 43000 Kajang,
        // Selangor" is in Selangor - the first name found anywhere in the line was taken
        foreach ($states as $state) {
            if (\App\Support\AddressNames::has($address, $state, \App\Support\AddressNames::STATE)) {
                return $state;
            }
        }

        foreach ($states as $state) {
            if (stripos($address, $state) !== false) {
                return $state;
            }
        }

        return null;
    }

    private function extractCity(string $address): ?string
    {
        $lines = preg_split("/\r\n|\n|\r/", $address) ?: [];

        return trim($lines[0] ?? '') ?: null;
    }
}
