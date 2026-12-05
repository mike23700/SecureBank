<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Taux FICTIFS (1 base = rate quote), figes a une date fixe pour que le seeder reste idempotent. */
class ExchangeRateSeeder extends Seeder
{
    public const VALID_FROM = '2026-01-01 00:00:00+00';

    public function run(): void
    {
        $now = now();
        $rates = [
            ['EUR', 'USD', '1.0800000000'],
            ['USD', 'EUR', '0.9259259259'],
            ['EUR', 'XAF', '655.9570000000'],
            ['XAF', 'EUR', '0.0015244900'],
            ['USD', 'XAF', '607.3676000000'],
            ['XAF', 'USD', '0.0016464000'],
        ];

        foreach ($rates as [$base, $quote, $rate]) {
            // Table append-only : un taux existant n'est jamais modifie (un nouveau taux = une nouvelle valid_from).
            DB::table('exchange_rates')->insertOrIgnore(
                ['base' => $base, 'quote' => $quote, 'rate' => $rate, 'valid_from' => self::VALID_FROM,
                    'created_at' => $now, 'updated_at' => $now],
            );
        }
    }
}
