<?php

namespace Database\Factories;

use App\Models\Transfer;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Transfer>
 */
class TransferFactory extends Factory
{
    public function definition(): array
    {
        return [
            'type' => 'transfer',
            'idempotency_key' => (string) Str::uuid(),
            'initiator_user_id' => User::factory(),
            'source_wallet_id' => Wallet::factory(),
            'destination_wallet_id' => Wallet::factory(),
            'source_amount' => 1000,
            'source_currency' => 'EUR',
            'destination_amount' => 1000,
            'destination_currency' => 'EUR',
            'exchange_rate' => null,
            'status' => 'completed',
            'description' => null,
            'request_hash' => hash('sha256', fake()->uuid()),
        ];
    }
}
