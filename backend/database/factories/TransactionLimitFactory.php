<?php

namespace Database\Factories;

use App\Models\TransactionLimit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransactionLimit>
 */
class TransactionLimitFactory extends Factory
{
    public function definition(): array
    {
        return [
            'scope' => 'user',
            'user_id' => User::factory(),
            'currency' => 'EUR',
            'per_transfer_max' => 100000,
            'daily_max' => 500000,
            'daily_count_max' => 20,
        ];
    }
}
