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

/**
 * Chaque test tente de violer une contrainte. Les violations sont executees dans
 * une sous-transaction (savepoint) pour ne pas invalider la transaction du test.
 */
class SchemaConstraintsTest extends TestCase
{
    use RefreshDatabase, RunsAsSchemaOwner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
    }

    /** Verifie qu'une violation SQL est levee, avec le SQLSTATE attendu. */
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

    private function wallet(array $state = [], string $currency = 'EUR'): Wallet
    {
        return Wallet::factory()->currency($currency)->state($state)->create();
    }

    private function transferAttrs(Wallet $from, Wallet $to, array $override = []): array
    {
        return array_merge(
            Transfer::factory()->raw([
                'source_wallet_id' => $from->id,
                'destination_wallet_id' => $to->id,
                'initiator_user_id' => $from->user_id,
                'source_currency' => $from->currency,
                'destination_currency' => $to->currency,
            ]),
            $override,
        );
    }

    private function insertTransfer(array $attrs): void
    {
        DB::table('transfers')->insert($attrs);
    }

    public function test_user_wallet_with_negative_balance_is_rejected(): void
    {
        $w = $this->wallet();
        $this->assertViolation('23514', fn () => DB::table('wallets')->where('id', $w->id)->update(['balance' => -1]));
    }

    public function test_system_wallet_may_have_negative_balance(): void
    {
        // Un portefeuille est cree a 0 (trigger) : le solde negatif est teste par UPDATE (CHECK uniquement).
        $w = Wallet::factory()->system()->create();
        DB::table('wallets')->where('id', $w->id)->update(['balance' => -5000]);
        $this->assertSame(-5000, $w->fresh()->balance);
    }

    public function test_system_flag_and_owner_must_match(): void
    {
        $this->assertViolation('23514', fn () => Wallet::factory()->system()->state(['user_id' => User::factory()->create()->id])->create());
        $this->assertViolation('23514', fn () => Wallet::factory()->state(['user_id' => null])->create());
    }

    public function test_unknown_currency_is_rejected(): void
    {
        $this->assertViolation('23503', fn () => $this->wallet([], 'ZZZ'));
    }

    public function test_unknown_currency_is_rejected_on_exchange_rate(): void
    {
        $this->assertViolation('23503', fn () => DB::table('exchange_rates')->insert([
            'base' => 'EUR', 'quote' => 'ZZZ', 'rate' => '1.5', 'valid_from' => now(),
        ]));
    }

    public function test_non_positive_amount_is_rejected(): void
    {
        $a = $this->wallet();
        $b = $this->wallet();

        foreach ([0, -10] as $amount) {
            $this->assertViolation('23514', fn () => $this->insertTransfer(
                $this->transferAttrs($a, $b, ['source_amount' => $amount, 'destination_amount' => $amount])));
        }
    }

    public function test_source_equal_to_destination_is_rejected(): void
    {
        $a = $this->wallet();
        $this->assertViolation('23514', fn () => $this->insertTransfer($this->transferAttrs($a, $a)));
    }

    public function test_duplicate_idempotency_key_per_initiator_is_rejected(): void
    {
        $a = $this->wallet();
        $b = $this->wallet();
        $this->insertTransfer($this->transferAttrs($a, $b, ['idempotency_key' => 'key-1']));

        $this->assertViolation('23505', fn () => $this->insertTransfer(
            $this->transferAttrs($a, $b, ['idempotency_key' => 'key-1'])));

        // Meme cle pour un autre initiateur : autorise.
        $this->insertTransfer($this->transferAttrs($b, $a, ['idempotency_key' => 'key-1']));
        $this->assertSame(2, DB::table('transfers')->count());
    }

    public function test_cross_currency_requires_frozen_rate_and_same_currency_forbids_it(): void
    {
        $eur = $this->wallet();
        $usd = $this->wallet([], 'USD');
        $other = $this->wallet();
        // Toute conversion exige les portefeuilles systeme de change des deux devises.
        foreach (['EUR', 'USD'] as $currency) {
            Wallet::factory()->system()->state(['name' => 'exchange', 'currency' => $currency])->create();
        }

        $this->assertViolation('23514', fn () => $this->insertTransfer($this->transferAttrs($eur, $usd)));
        $this->assertViolation('23514', fn () => $this->insertTransfer(
            $this->transferAttrs($eur, $other, ['exchange_rate' => '1.08'])));

        $this->insertTransfer($this->transferAttrs($eur, $usd, ['exchange_rate' => '1.08', 'destination_amount' => 1080]));
        $this->assertSame(1, DB::table('transfers')->count());
    }

    public function test_transfer_currency_must_match_wallet_currency(): void
    {
        $eur = $this->wallet();
        $other = $this->wallet();

        $this->assertViolation('23503', fn () => $this->insertTransfer(
            $this->transferAttrs($eur, $other, ['source_currency' => 'USD', 'exchange_rate' => '1.1'])));
    }

    public function test_unknown_transfer_type_is_rejected(): void
    {
        $a = $this->wallet();
        $b = $this->wallet();
        $this->assertViolation('23514', fn () => $this->insertTransfer($this->transferAttrs($a, $b, ['type' => 'refund'])));
    }

    private function createLedgerEntry(): int
    {
        $a = $this->wallet();
        $b = $this->wallet();
        $transfer = $this->transferAttrs($a, $b);
        $this->insertTransfer($transfer);

        return DB::table('ledger_entries')->insertGetId([
            'transfer_id' => $transfer['id'] ?? DB::table('transfers')->value('id'),
            'wallet_id' => $a->id, 'currency' => 'EUR', 'direction' => 'debit', 'amount' => 1000, 'balance_after' => 0,
        ]);
    }

    public function test_ledger_entries_reject_update_and_delete(): void
    {
        $id = $this->createLedgerEntry();

        $this->assertViolation('23000', fn () => DB::table('ledger_entries')->where('id', $id)->update(['amount' => 1]));
        $this->assertViolation('23000', fn () => DB::table('ledger_entries')->where('id', $id)->delete());
        $this->assertSame(1000, (int) DB::table('ledger_entries')->where('id', $id)->value('amount'));
    }

    public function test_ledger_entries_reject_invalid_amount_and_direction(): void
    {
        $this->createLedgerEntry();
        $row = ['transfer_id' => DB::table('transfers')->value('id'),
            'wallet_id' => DB::table('wallets')->value('id'), 'currency' => 'EUR',
            'direction' => 'debit', 'amount' => 0, 'balance_after' => 0];

        $this->assertViolation('23514', fn () => DB::table('ledger_entries')->insert($row));
        $this->assertViolation('23514', fn () => DB::table('ledger_entries')->insert(
            array_merge($row, ['amount' => 5, 'direction' => 'other'])));
    }

    public function test_audit_logs_reject_update_and_delete(): void
    {
        $id = DB::table('audit_logs')->insertGetId([
            'action' => 'auth.login_failed', 'hash' => str_repeat('a', 64),
        ]);

        $this->assertViolation('23000', fn () => DB::table('audit_logs')->where('id', $id)->update(['action' => 'x']));
        $this->assertViolation('23000', fn () => DB::table('audit_logs')->where('id', $id)->delete());
        $this->assertSame('auth.login_failed', DB::table('audit_logs')->where('id', $id)->value('action'));
    }

    public function test_user_role_status_and_email_case_are_constrained(): void
    {
        $this->assertViolation('23514', fn () => User::factory()->state(['role' => 'root'])->create());
        $this->assertViolation('23514', fn () => User::factory()->state(['status' => 'weird'])->create());
        $this->assertViolation('23514', fn () => User::factory()->state(['email' => 'Mixed@Example.com'])->create());
    }

    public function test_default_transaction_limit_is_unique_and_positive(): void
    {
        $row = ['scope' => 'default', 'user_id' => null, 'currency' => 'EUR',
            'per_transfer_max' => 100, 'daily_max' => 1000, 'daily_count_max' => 5];
        DB::table('transaction_limits')->insert($row);

        $this->assertViolation('23505', fn () => DB::table('transaction_limits')->insert($row));
        $this->assertViolation('23514', fn () => DB::table('transaction_limits')->insert(
            ['scope' => 'user', 'user_id' => User::factory()->create()->id] + array_merge($row, ['daily_max' => 0])));
    }

    public function test_fillable_never_exposes_sensitive_columns(): void
    {
        $this->assertNotContains('balance', (new Wallet)->getFillable());
        $this->assertNotContains('user_id', (new Wallet)->getFillable());
        $this->assertNotContains('role', (new User)->getFillable());
        $this->assertNotContains('status', (new User)->getFillable());
    }
}
