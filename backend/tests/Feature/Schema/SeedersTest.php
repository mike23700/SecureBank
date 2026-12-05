<?php

namespace Tests\Feature\Schema;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    use RefreshDatabase;

    private function snapshot(): array
    {
        return [
            'currencies' => DB::table('currencies')->orderBy('code')->get(['code', 'name', 'minor_unit', 'active'])->toArray(),
            'rates' => DB::table('exchange_rates')->orderBy('base')->orderBy('quote')->get(['base', 'quote', 'rate'])->toArray(),
            'wallets' => DB::table('wallets')->orderBy('id')->pluck('id')->toArray(),
            'limits' => DB::table('transaction_limits')->get(['scope', 'per_transfer_max', 'daily_max', 'daily_count_max'])->toArray(),
        ];
    }

    public function test_seeding_twice_is_idempotent_and_complete(): void
    {
        $this->seed(DatabaseSeeder::class);
        $first = $this->snapshot();
        $this->seed(DatabaseSeeder::class);

        $this->assertEquals($first, $this->snapshot());
        $this->assertCount(3, $first['currencies']);
        $this->assertCount(6, $first['rates']);
        $this->assertCount(6, $first['wallets']); // banque + change x 3 devises
        $this->assertCount(1, $first['limits']);
        $this->assertSame(0, (int) DB::table('currencies')->where('code', 'XAF')->value('minor_unit'));
    }
}
