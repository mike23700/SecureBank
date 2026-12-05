<?php

namespace Tests\Feature\Schema;

use App\Models\Transfer;
use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\CurrencySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsAsSchemaOwner;
use Tests\TestCase;

/** Cas limites complementaires (QA Phase 1) : isolent chaque contrainte. */
class SchemaEdgeCasesTest extends TestCase
{
    use RefreshDatabase, RunsAsSchemaOwner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
    }

    private function assertViolation(string $sqlState, callable $action): void
    {
        try {
            DB::transaction($action);
        } catch (QueryException $e) {
            $this->assertSame($sqlState, $e->getCode(), $e->getMessage());

            return;
        }
        $this->fail("Violation attendue (SQLSTATE {$sqlState}) non levee.");
    }

    private function attrs(Wallet $from, Wallet $to, array $o = []): array
    {
        return array_merge(Transfer::factory()->raw([
            'source_wallet_id' => $from->id, 'destination_wallet_id' => $to->id,
            'initiator_user_id' => $from->user_id,
            'source_currency' => $from->currency, 'destination_currency' => $to->currency,
        ]), $o);
    }

    /** Cross-devise : seule la colonne testee est invalide (les autres CHECK ne peuvent pas masquer). */
    public function test_each_amount_column_is_independently_constrained(): void
    {
        $eur = Wallet::factory()->currency('EUR')->create();
        $usd = Wallet::factory()->currency('USD')->create();
        $base = ['exchange_rate' => '1.08', 'source_amount' => 1000, 'destination_amount' => 1080];

        foreach (['source_amount', 'destination_amount'] as $col) {
            foreach ([0, -1] as $bad) {
                $this->assertViolation('23514', fn () => DB::table('transfers')->insert(
                    $this->attrs($eur, $usd, array_merge($base, [$col => $bad]))));
            }
        }
    }

    public function test_nonpositive_exchange_rate_is_rejected(): void
    {
        $eur = Wallet::factory()->currency('EUR')->create();
        $usd = Wallet::factory()->currency('USD')->create();
        foreach (['0', '-1.5'] as $rate) {
            $this->assertViolation('23514', fn () => DB::table('transfers')->insert(
                $this->attrs($eur, $usd, ['exchange_rate' => $rate])));
        }
    }

    public function test_same_currency_requires_equal_amounts(): void
    {
        $a = Wallet::factory()->currency('EUR')->create();
        $b = Wallet::factory()->currency('EUR')->create();
        $this->assertViolation('23514', fn () => DB::table('transfers')->insert(
            $this->attrs($a, $b, ['source_amount' => 100, 'destination_amount' => 99])));
    }

    public function test_only_one_system_wallet_per_name_and_currency(): void
    {
        Wallet::factory()->system()->state(['name' => 'bank', 'currency' => 'EUR'])->create();

        $this->assertViolation('23505', fn () => Wallet::factory()->system()
            ->state(['name' => 'bank', 'currency' => 'EUR'])->create());
        // Autre devise ou autre nom : autorise.
        Wallet::factory()->system()->state(['name' => 'bank', 'currency' => 'USD'])->create();
        Wallet::factory()->system()->state(['name' => 'exchange', 'currency' => 'EUR'])->create();
        $this->assertSame(3, Wallet::query()->where('is_system', true)->count());
    }

    public function test_user_cannot_have_two_wallets_with_same_name(): void
    {
        $user = User::factory()->create();
        Wallet::factory()->state(['user_id' => $user->id, 'name' => 'main'])->create();
        $this->assertViolation('23505', fn () => Wallet::factory()->state(['user_id' => $user->id, 'name' => 'main'])->create());
    }

    public function test_wallet_with_history_cannot_be_deleted_nor_its_user(): void
    {
        $a = Wallet::factory()->currency('EUR')->create();
        $b = Wallet::factory()->currency('EUR')->create();
        $t = $this->attrs($a, $b);
        DB::table('transfers')->insert($t);
        $transferId = DB::table('transfers')->value('id');
        DB::table('ledger_entries')->insert(['transfer_id' => $transferId, 'wallet_id' => $a->id,
            'currency' => 'EUR', 'direction' => 'debit', 'amount' => 10, 'balance_after' => 0]);

        // 23503 (RESTRICT) ou 23000 (trigger) : dans tous les cas l'historique survit.
        foreach ([fn () => DB::table('wallets')->where('id', $a->id)->delete(),
            fn () => DB::table('users')->where('id', $a->user_id)->delete(),
            fn () => DB::table('transfers')->where('id', $transferId)->delete()] as $delete) {
            try {
                DB::transaction($delete);
                $this->fail('Suppression autorisee alors qu\'un historique existe.');
            } catch (QueryException $e) {
                $this->assertContains($e->getCode(), ['23503', '23000'], $e->getMessage());
            }
        }
        $this->assertSame(1, DB::table('ledger_entries')->count());
        $this->assertSame(1, DB::table('transfers')->count());
    }

    public function test_wallet_currency_cannot_change_once_referenced(): void
    {
        $a = Wallet::factory()->currency('EUR')->create();
        $b = Wallet::factory()->currency('EUR')->create();
        DB::table('transfers')->insert($this->attrs($a, $b));

        $this->assertViolation('23503', fn () => DB::table('wallets')->where('id', $a->id)->update(['currency' => 'USD']));
    }

    public function test_email_uniqueness_is_case_insensitive_at_database_level(): void
    {
        User::factory()->state(['email' => 'alice@example.com'])->create();

        // Variante de casse : refusee (CHECK lowercase) ; doublon exact : refuse (UNIQUE).
        $this->assertViolation('23514', fn () => User::factory()->state(['email' => 'Alice@Example.com'])->create());
        $this->assertViolation('23505', fn () => User::factory()->state(['email' => 'alice@example.com'])->create());
    }

    public function test_money_columns_are_bigint_and_ids_are_uuid(): void
    {
        $money = [
            'wallets' => ['balance'], 'transfers' => ['source_amount', 'destination_amount'],
            'ledger_entries' => ['amount', 'balance_after'],
            'transaction_limits' => ['per_transfer_max', 'daily_max'], 'daily_usage' => ['total_amount'],
        ];
        foreach ($money as $table => $cols) {
            foreach ($cols as $col) {
                $type = DB::table('information_schema.columns')->where('table_name', $table)
                    ->where('column_name', $col)->value('data_type');
                $this->assertSame('bigint', $type, "{$table}.{$col}");
            }
        }
        $this->assertSame('uuid', DB::table('information_schema.columns')
            ->where('table_name', 'users')->where('column_name', 'id')->value('data_type'));
    }

    public function test_amount_overflow_beyond_bigint_is_rejected(): void
    {
        $a = Wallet::factory()->currency('EUR')->create();
        $b = Wallet::factory()->currency('EUR')->create();
        $this->assertViolation('22003', fn () => DB::table('transfers')->insert(
            $this->attrs($a, $b, ['source_amount' => '9223372036854775808', 'destination_amount' => '9223372036854775808'])));
    }

    public function test_per_user_limit_is_unique_per_user_and_requires_user_id(): void
    {
        $u = User::factory()->create();
        $row = ['scope' => 'user', 'user_id' => $u->id, 'currency' => 'EUR',
            'per_transfer_max' => 1, 'daily_max' => 1, 'daily_count_max' => 1];
        DB::table('transaction_limits')->insert($row);
        $this->assertViolation('23505', fn () => DB::table('transaction_limits')->insert($row));
        $this->assertViolation('23514', fn () => DB::table('transaction_limits')->insert(
            array_merge($row, ['user_id' => null])));
    }

    public function test_daily_usage_rejects_negative_values(): void
    {
        $u = User::factory()->create();
        $this->assertViolation('23514', fn () => DB::table('daily_usage')->insert(
            ['user_id' => $u->id, 'day' => '2026-01-01', 'total_amount' => -1, 'tx_count' => 0]));
    }

    public function test_triggers_and_roles_exist_with_expected_privileges(): void
    {
        $this->assertSame(2, DB::table('pg_trigger')->whereIn('tgname',
            ['ledger_entries_append_only', 'audit_logs_append_only'])->count());
        foreach (['securebank_app', 'securebank_migrator'] as $role) {
            $this->assertTrue((bool) DB::table('pg_roles')->where('rolname', $role)->exists(), $role);
        }
        $this->assertFalse((bool) DB::selectOne("SELECT has_table_privilege('securebank_app','ledger_entries','UPDATE') AS p")->p);
        $this->assertFalse((bool) DB::selectOne("SELECT has_table_privilege('securebank_app','audit_logs','DELETE') AS p")->p);
        $this->assertTrue((bool) DB::selectOne("SELECT has_table_privilege('securebank_app','wallets','UPDATE') AS p")->p);
    }
}
