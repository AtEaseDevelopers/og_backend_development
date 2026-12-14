<?php

namespace App\Support;

use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Store;
use App\Enums\OrderType;
use App\Models\User;

/**
 * What an edit keyed on Edit order changes, field by field, for the approver of an order whose Cash Bill is paid
 * (client, 15 Dec 2026): the page's values when it opened against its values when the user submitted.
 *
 * Each change: ['label' => 'Consignee', 'from' => 'ACME INDUSTRIES', 'to' => 'ACME TRADING'].
 */
class OrderEditDiff
{
    private const HEADER = [
        'customer_id' => 'Customer',
        'customer_address' => 'Billing address',
        'customer_pic_name' => 'Customer PIC',
        'customer_pic_phone' => 'Customer PIC phone',
        'received_through' => 'Received through',
        'salesperson_id' => 'Salesperson',
    ];

    private const BLOCK = [
        'order_type' => 'Payment term',
        'service_type' => 'Service',
        'consignor_name' => 'Consignor',
        'store_id' => 'Store',
        'from_location_id' => 'From area',
        'consignor_pic_name' => 'Consignor PIC',
        'consignor_pic_phone' => 'Consignor PIC phone',
        'pickup_location' => 'Pick-up address',
        'consignee_name' => 'Consignee',
        'to_location_id' => 'To area',
        'consignee_pic_name' => 'Consignee PIC',
        'consignee_pic_phone' => 'Consignee PIC phone',
        'drop_off_location' => 'Drop-off address',
        'drop_off_type' => 'Drop-off type',
        'customer_do_number' => 'DO number',
        'expected_delivery_date' => 'Expected delivery date',
        'instructions' => 'Driver notes',
        'admin_notes' => 'Admin notes',
    ];

    /**
     * @param  array<string, mixed>  $oldHeader
     * @param  array<string, mixed>  $newHeader
     * @param  list<array<string, mixed>>  $oldBlocks
     * @param  list<array<string, mixed>>  $newBlocks
     * @return list<array{label: string, from: string, to: string}>
     */
    public static function between(array $oldHeader, array $newHeader, array $oldBlocks, array $newBlocks, ?float $oldTotal = null, ?float $newTotal = null): array
    {
        $changes = [];

        foreach (self::HEADER as $key => $label) {
            self::add($changes, $label, self::show($key, $oldHeader[$key] ?? null), self::show($key, $newHeader[$key] ?? null));
        }

        $oldBlocks = array_values($oldBlocks);
        $newBlocks = array_values($newBlocks);
        $several = max(count($oldBlocks), count($newBlocks)) > 1;
        $taken = [];

        foreach ($newBlocks as $index => $block) {
            // the same record when it has one, else the block at the same place
            $match = null;
            foreach ($oldBlocks as $at => $old) {
                if (! in_array($at, $taken, true) && filled($block['record_id'] ?? null) && (int) ($old['record_id'] ?? 0) === (int) $block['record_id']) {
                    $match = $at;
                    break;
                }
            }
            if ($match === null && blank($block['record_id'] ?? null) && isset($oldBlocks[$index]) && blank($oldBlocks[$index]['record_id'] ?? null) && ! in_array($index, $taken, true)) {
                $match = $index;
            }

            $prefix = $several ? 'Record '.($block['record_number'] ?? ('#'.($index + 1))).' · ' : '';

            if ($match === null) {
                self::add($changes, $prefix.'Consignor & consignee', '', 'Added: '.trim(($block['consignor_name'] ?? '').' → '.($block['consignee_name'] ?? '')));
                foreach (array_values((array) ($block['items'] ?? [])) as $item) {
                    self::add($changes, $prefix.'Product', '', self::item($item));
                }

                continue;
            }

            $taken[] = $match;
            $old = $oldBlocks[$match];

            foreach (self::BLOCK as $key => $label) {
                self::add($changes, $prefix.$label, self::show($key, $old[$key] ?? null), self::show($key, $block[$key] ?? null));
            }

            $before = array_values((array) ($old['items'] ?? []));
            $after = array_values((array) ($block['items'] ?? []));
            for ($i = 0, $n = max(count($before), count($after)); $i < $n; $i++) {
                self::add($changes, $prefix.'Product '.($i + 1), isset($before[$i]) ? self::item($before[$i]) : '', isset($after[$i]) ? self::item($after[$i]) : 'Removed');
            }
        }

        foreach ($oldBlocks as $at => $old) {
            if (! in_array($at, $taken, true)) {
                self::add($changes, 'Record '.($old['record_number'] ?? ('#'.($at + 1))), trim(($old['consignor_name'] ?? '').' → '.($old['consignee_name'] ?? '')), 'Removed');
            }
        }

        if ($oldTotal !== null && $newTotal !== null && abs($oldTotal - $newTotal) >= 0.005) {
            $changes[] = ['label' => 'Order total', 'from' => 'RM '.number_format($oldTotal, 2), 'to' => 'RM '.number_format($newTotal, 2)];
        }

        return $changes;
    }

    /** @param  list<array{label: string, from: string, to: string}>  $changes */
    private static function add(array &$changes, string $label, string $from, string $to): void
    {
        if ($from !== $to) {
            $changes[] = ['label' => $label, 'from' => $from === '' ? '—' : $from, 'to' => $to === '' ? '—' : $to];
        }
    }

    /** A product line in words: name, size, quantity and price. */
    private static function item(array $item): string
    {
        $name = trim((string) ($item['item_name'] ?? ''));
        if ($name === '') {
            return '';
        }

        $size = collect(['length' => 'L', 'width' => 'W', 'height' => 'H', 'weight' => 'kg'])
            ->map(fn (string $unit, string $key) => filled($item[$key] ?? null) ? $unit.' '.$item[$key] : null)->filter()->implode(' ');
        $price = filled($item['manual_price'] ?? null) ? $item['manual_price'] : ($item['unit_price'] ?? null);

        return trim($name.($size !== '' ? ' ('.$size.')' : '').' × '.(0 + (float) ($item['quantity'] ?? 0)).(is_numeric($price) ? ' @ RM '.number_format((float) $price, 2) : ' · no price'));
    }

    private static function show(string $key, mixed $value): string
    {
        if (is_array($value)) {
            $value = implode(', ', array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $value)));
        }

        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return '';
        }

        return match ($key) {
            'customer_id' => (string) (Customer::query()->withoutGlobalScopes()->whereKey((int) $value)->value('company_name') ?? '#'.$value),
            'salesperson_id' => (string) (User::query()->whereKey((int) $value)->value('name') ?? '#'.$value),
            'store_id' => (string) (Store::query()->withoutGlobalScopes()->whereKey((int) $value)->value('name') ?? '#'.$value),
            'from_location_id', 'to_location_id' => (string) (Location::query()->withoutGlobalScopes()->withTrashed()->whereKey((int) $value)->value('name') ?? '#'.$value),
            'order_type' => (string) (OrderType::tryFrom($value)?->getLabel() ?? $value),
            'service_type', 'drop_off_type', 'received_through' => ucfirst(str_replace('_', ' ', $value)),
            default => $value,
        };
    }
}
