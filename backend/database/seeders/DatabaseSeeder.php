<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Donnees de reference uniquement, idempotentes (aucun utilisateur ni mot de passe seede).
     */
    public function run(): void
    {
        $this->call([
            CurrencySeeder::class,
            ExchangeRateSeeder::class,
            SystemWalletSeeder::class,
            TransactionLimitSeeder::class,
        ]);
    }
}
