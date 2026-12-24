<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A customer's own consignor / consignee record follows the customer's address (client, 24 Dec 2026). Records made
 * before that kept their Postcode, City and State from the day they were made: where the record still has the
 * customer's address line (or none), it takes the customer's line and boxes now. A record whose address line was
 * changed to another address is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $plain = fn (?string $value) => preg_replace('/[^a-z0-9]+/', '', mb_strtolower((string) $value));

        DB::table('consignor_consignees as p')->join('customers as c', 'c.id', '=', 'p.customer_id')
            ->select('p.id', 'p.address as own', 'c.address', 'c.postcode', 'c.city', 'c.state')
            ->orderBy('p.id')
            ->each(function ($row) use ($plain): void {
                $boxes = array_filter(['postcode' => $row->postcode, 'city' => $row->city, 'state' => $row->state], fn ($value) => filled($value));

                if (filled($row->address) && $boxes !== [] && in_array($plain($row->own), ['', $plain($row->address)], true)) {
                    DB::table('consignor_consignees')->where('id', $row->id)->update(['address' => $row->address] + $boxes);
                }
            });
    }

    public function down(): void {}
};
