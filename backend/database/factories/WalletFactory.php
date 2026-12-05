<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Wallet>
 */
class WalletFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->words(2, true),
            'currency' => 'EUR',
            'balance' => 0,
            'is_system' => false,
            'status' => 'active',
        ];
    }

    public function currency(string $code): static
    {
        return $this->state(['currency' => $code]);
    }

    public function withBalance(int $minorUnits): static
    {
        return $this->state(['balance' => $minorUnits]);
    }

    public function system(): static
    {
        return $this->state(['user_id' => null, 'is_system' => true]);
    }
}
