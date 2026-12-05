<?php

namespace Database\Seeders;

use App\Models\TransactionLimit;
use Illuminate\Database\Seeder;

/** Limites par defaut, en centimes EUR (devise de reference). */
class TransactionLimitSeeder extends Seeder
{
    public function run(): void
    {
        $limit = TransactionLimit::query()->where('scope', 'default')->whereNull('user_id')->first()
            ?? (new TransactionLimit)->forceFill(['scope' => 'default', 'user_id' => null, 'currency' => 'EUR']);

        $limit->fill(['per_transfer_max' => 100000, 'daily_max' => 500000, 'daily_count_max' => 20])->save();
    }
}
