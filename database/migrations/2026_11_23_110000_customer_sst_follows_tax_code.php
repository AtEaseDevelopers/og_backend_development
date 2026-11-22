<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Charge SST follows the SST tax code (client, 23 Nov 2026: the code and the Charge SST switch were one fact in two
 * fields; the switch is off the form). Existing customers keep what they are charged as far as one field can say it:
 * one charged SST without a code gets the code SV-6 and stays charged; one with a code is charged; one without a
 * code is not. The customers that START being charged (a code, the switch off) are printed.
 *
 * New customers start with the code SV-6 (Customer::DEFAULT_SST_CODE) - this migration does not give it to the
 * existing ones (user, 23 Nov 2026: the default is for new customers; the customer data is imported again).
 */
return new class extends Migration
{
    public function up(): void
    {
        $blank = fn ($query) => $query->whereNull('tax_type')->orWhereRaw("TRIM(tax_type) = ''");
        $hasCode = fn ($query) => $query->whereNotNull('tax_type')->whereRaw("TRIM(tax_type) <> ''");

        $coded = DB::table('customers')->where('charges_sst', true)->where($blank)->update(['tax_type' => 'SV-6']);
        $starting = DB::table('customers')->where('charges_sst', false)->where($hasCode)->pluck('code');
        DB::table('customers')->where($hasCode)->update(['charges_sst' => true]);

        echo "  {$coded} customer(s) charged SST without a code: given SV-6.\n";
        echo '  '.$starting->count().' customer(s) with an SST tax code now charged SST'.($starting->isNotEmpty() ? ': '.$starting->take(40)->implode(', ').($starting->count() > 40 ? ' ...' : '') : '').".\n";
    }

    public function down(): void
    {
        // not reversed: the switch is no longer on the form
    }
};
