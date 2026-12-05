<?php

namespace Database\Factories;

use App\Models\ExchangeRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExchangeRate>
 */
class ExchangeRateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'base' => 'EUR',
            'quote' => 'USD',
            'rate' => '1.0800000000',
            'valid_from' => now()->startOfDay(),
        ];
    }
}
