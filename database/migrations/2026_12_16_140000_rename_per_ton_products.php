<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The products priced per ton (16 Dec 2026) still read "… from 1001 kg (per kg)": renamed "… (per ton)" (user,
 * 16 Dec 2026). An order, a quotation and their saved forms find their product by its name, so the name is changed
 * wherever it is written - every text column of the database, also where it is kept inside JSON. The product's code
 * (the line's own key) stays. A product whose new name is already another product's is left.
 */
return new class extends Migration
{
    public function up(): void
    {
        $names = [];

        foreach (DB::table('uoms')->where('priced_per_ton', true)->where('name', 'like', '%(per kg)')->pluck('name', 'id') as $id => $old) {
            $new = preg_replace('/\(per kg\)$/', '(per ton)', $old);

            if (DB::table('uoms')->where('name', $new)->exists()) {
                continue;
            }

            DB::table('uoms')->where('id', $id)->update(['name' => $new]);
            $names[$old] = $new;
            // as JSON keeps it: "Pallet · L ≤ 121.92 cm …"
            $names[trim(json_encode($old), '"')] = trim(json_encode($new), '"');
        }

        $changed = 0;

        // the other places the name is written (MySQL / MariaDB: a new test database has none)
        if ($names !== [] && in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $columns = DB::select("select table_name as t, column_name as c from information_schema.columns c join information_schema.tables t using (table_schema, table_name)
                where table_schema = database() and t.table_type = 'BASE TABLE' and data_type in ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json')
                and table_name not in ('migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'failed_jobs', 'job_batches')");

            foreach ($columns as $column) {
                $table = '`'.str_replace('`', '', $column->t).'`';
                $field = '`'.str_replace('`', '', $column->c).'`';

                if (! DB::selectOne("select 1 as found from {$table} where instr({$field}, '(per kg)') > 0 limit 1")) {
                    continue;
                }

                foreach ($names as $old => $new) {
                    $changed += DB::update("update {$table} set {$field} = replace({$field}, ?, ?) where instr({$field}, ?) > 0", [$old, $new, $old]);
                }
            }
        }

        echo '  '.(count($names) / 2)." product(s) renamed from (per kg) to (per ton); the name changed in {$changed} other row(s).\n";
    }

    public function down(): void
    {
        // the names are not changed back
    }
};
