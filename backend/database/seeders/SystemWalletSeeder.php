<?php

namespace Database\Seeders;

use App\Models\Wallet;
use Illuminate\Database\Seeder;

/** Portefeuilles systeme par devise : banque (depots) et change (conversions). Seuls autorises a etre negatifs. */
class SystemWalletSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['EUR', 'USD', 'XAF'] as $currency) {
            foreach (['bank', 'exchange'] as $name) {
                $wallet = Wallet::query()->where('is_system', true)
                    ->where('currency', $currency)->where('name', $name)->first();

                if ($wallet === null) {
                    $wallet = new Wallet(['name' => $name]);
                    $wallet->forceFill(['currency' => $currency, 'user_id' => null, 'is_system' => true])->save();
                }
            }
        }
    }
}
