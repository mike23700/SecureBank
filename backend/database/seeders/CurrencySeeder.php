<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** insertOrIgnore : `code` et `minor_unit` sont immuables, une devise existante n'est jamais reecrite. */
class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $rows = [
            ['code' => 'EUR', 'name' => 'Euro (fictif)', 'minor_unit' => 2],
            ['code' => 'USD', 'name' => 'Dollar americain (fictif)', 'minor_unit' => 2],
            ['code' => 'XAF', 'name' => 'Franc CFA CEMAC (fictif)', 'minor_unit' => 0],
        ];

        foreach ($rows as $row) {
            DB::table('currencies')->insertOrIgnore(
                $row + ['active' => true, 'created_at' => $now, 'updated_at' => $now],
            );
        }
    }
}
