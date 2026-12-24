<?php

namespace App\Console\Commands;

use App\Support\AddressNames;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Orders saved before 24 Dec 2026 could lose the state of an address: it was left out when the street held the
 * state's name inside another name ("Taman Johor Jaya", state Johor), so the State box opened empty. This puts the
 * state back at the end of those addresses - on the orders, their CSNs and their order forms.
 *
 * Only what that rule could have dropped is touched (AddressNames::withLostState): the address ends with its postcode
 * and names no state, and the street holds the name of the postcode's own state. Everything else is left as it is.
 *
 * Without --apply nothing is changed: the command only lists what it would fill.
 */
class FillLostStatesCommand extends Command
{
    protected $signature = 'og:fill-lost-states {--apply : fill for real (without it: list only)}';

    protected $description = 'List (or with --apply, fill) order addresses that lost their state';

    /** table => [the address columns, the JSON columns that hold addresses] */
    private const TABLES = [
        'quotations' => [['customer_address', 'pickup_location', 'drop_off_location', 'consignee_address'], ['stops']],
        'consignment_notes' => [['consignor_address', 'delivery_address'], ['stops']],
        'portal_enquiries' => [['pickup_address'], ['payload']],
    ];

    /** the keys of an address inside a JSON column (a street box alone never ends with a postcode: left as it is) */
    private const KEYS = [
        'location', 'address', 'drop_off_location', 'pickup_location', 'customer_address', 'pickup_address',
        'consignee_address', 'consignor_address', 'delivery_address',
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $records = $addresses = 0;

        foreach (self::TABLES as $table => [$columns, $jsonColumns]) {
            DB::table($table)->select(['id', ...$columns, ...$jsonColumns])->orderBy('id')->chunkById(500, function ($rows) use ($table, $columns, $jsonColumns, $apply, &$records, &$addresses): void {
                foreach ($rows as $row) {
                    $changes = [];
                    $shown = [];

                    foreach ($columns as $column) {
                        if (is_string($row->{$column}) && ($fixed = AddressNames::withLostState($row->{$column})) !== null) {
                            $changes[$column] = $fixed;
                            $shown[$fixed] = $row->{$column};
                        }
                    }

                    foreach ($jsonColumns as $column) {
                        $data = is_string($row->{$column}) ? json_decode($row->{$column}, true) : null;

                        if (is_array($data) && $this->fill($data, $shown) > 0) {
                            $changes[$column] = json_encode($data);
                        }
                    }

                    if ($changes === []) {
                        continue;
                    }

                    $records++;
                    $addresses += count($shown);

                    foreach ($shown as $fixed => $was) {
                        $this->line("{$table} #{$row->id}");
                        $this->line('  was: '.str_replace(["\r", "\n"], ' ', $was));
                        $this->line('  now: '.str_replace(["\r", "\n"], ' ', $fixed));
                    }

                    if ($apply) {
                        DB::table($table)->where('id', $row->id)->update($changes);
                    }
                }
            });
        }

        $this->newLine();

        if ($records === 0) {
            $this->info('No address lost its state. Nothing to fill.');

            return self::SUCCESS;
        }

        $this->info($apply
            ? "Filled: the state is back on {$addresses} address(es) of {$records} record(s)."
            : "{$addresses} address(es) of {$records} record(s) would get their state back. Nothing was changed. Run again with --apply to fill.");

        return self::SUCCESS;
    }

    /**
     * Every address inside a JSON value, with its state put back; the number of addresses changed.
     *
     * @param  array<mixed>  $data
     * @param  array<string, string>  $shown  fixed address => the address as it was
     */
    private function fill(array &$data, array &$shown): int
    {
        $count = 0;

        foreach ($data as $key => &$value) {
            if (is_array($value)) {
                $count += $this->fill($value, $shown);
            } elseif (is_string($value) && in_array($key, self::KEYS, true) && ($fixed = AddressNames::withLostState($value)) !== null) {
                $shown[$fixed] = $value;
                $value = $fixed;
                $count++;
            }
        }
        unset($value);

        return $count;
    }
}
