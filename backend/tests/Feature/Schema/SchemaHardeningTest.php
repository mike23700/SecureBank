<?php

namespace Tests\Feature\Schema;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\ExchangeRateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\Concerns\RunsAsSchemaOwner;
use Tests\TestCase;

/**
 * Corrections de la phase 1 (cycle 1) : S2 a S7, couche trigger (execute en proprietaire, voir RunsAsSchemaOwner).
 * Les contraintes deferrees (S3) sont forcees avec SET CONSTRAINTS ALL IMMEDIATE : elles se declenchent sinon au COMMIT,
 * que la transaction de test n'atteint jamais.
 */
class SchemaHardeningTest extends TestCase
{
    use BuildsLedgerFixtures, RefreshDatabase, RunsAsSchemaOwner;

    private const APPEND_ONLY = ['ledger_entries', 'audit_logs', 'transfers', 'exchange_rates'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
    }

    private function assertViolation(string $sqlState, callable $action, ?string $messagePart = null): void
    {
        $snapshot = $this->bal;
        try {
            DB::transaction($action);
        } catch (QueryException $e) {
            $this->bal = $snapshot; // la transaction (savepoint) est annulee : le suivi des soldes aussi
            $this->assertSame($sqlState, $e->getCode(), $e->getMessage());
            if ($messagePart !== null) {
                $this->assertStringContainsString($messagePart, $e->getMessage());
            }

            return;
        }
        $this->fail("Violation attendue (SQLSTATE {$sqlState}) non levee.");
    }

    // ---------------------------------------------------------------- S2

    public function test_truncate_is_refused_by_trigger_on_append_only_tables_even_with_the_privilege(): void
    {
        foreach (self::APPEND_ONLY as $table) {
            $enabled = DB::selectOne('SELECT tgenabled, (tgtype & 32) = 32 AS is_truncate FROM pg_trigger WHERE tgname = ? AND tgrelid = ?::regclass',
                ["{$table}_no_truncate", $table]);
            $this->assertSame('O', $enabled->tgenabled, $table);
            $this->assertTrue((bool) $enabled->is_truncate, $table);
            // Sans le droit : refus par privilege.
            $this->assertViolation('42501', fn () => DB::statement("TRUNCATE {$table}"));
        }

        // Droit re-accorde explicitement : le trigger prend le relais. (transfers est reference par une cle etrangere :
        // PostgreSQL refuse deja son TRUNCATE seul, on le vide donc avec ledger_entries.)
        foreach (['ledger_entries', 'audit_logs', 'exchange_rates', 'transfers, ledger_entries'] as $target) {
            $this->assertViolation('23000', function () use ($target) {
                foreach (self::APPEND_ONLY as $table) {
                    DB::statement("GRANT TRUNCATE ON {$table} TO securebank_migrator");
                }
                DB::statement("TRUNCATE {$target}");
            }, 'append-only');
        }
    }

    // ---------------------------------------------------------------- S3

    public function test_balanced_flows_are_accepted_at_commit_time(): void
    {
        $a = $this->fundedWallet(1000);
        $b = $this->user();
        $id = $this->insertTransfer($a, $b, ['source_amount' => 300, 'destination_amount' => 300]);
        $this->leg($id, $a, 'debit', 300);
        $this->leg($id, $b, 'credit', 300);
        $this->settle();

        // Echange EUR -> USD via les portefeuilles systeme de change : equilibre par devise, un seul transfer_id.
        $usd = $this->user('USD');
        $this->system('exchange', 'EUR');
        $this->system('exchange', 'USD');
        $id = $this->insertTransfer($a, $usd, ['type' => 'exchange', 'source_amount' => 100, 'destination_amount' => 108]);
        $this->leg($id, $a, 'debit', 100);
        $this->leg($id, $this->system('exchange', 'EUR'), 'credit', 100);
        $this->leg($id, $this->system('exchange', 'USD'), 'debit', 108);
        $this->leg($id, $usd, 'credit', 108);
        $this->settle();

        $this->assertSame(700 - 100, (int) DB::table('wallets')->where('id', $a->id)->value('balance'));
    }

    public function test_unbalanced_ledger_is_refused(): void
    {
        $a = $this->fundedWallet(1000);
        $b = $this->user();

        $this->assertViolation('23514', function () use ($a, $b) {
            $id = $this->insertTransfer($a, $b);
            $this->leg($id, $a, 'debit', 100);
            $this->leg($id, $b, 'credit', 90);
            $this->settle();
        }, 'unbalanced');
    }

    public function test_balance_is_checked_per_currency_not_on_the_overall_sum(): void
    {
        $a = $this->fundedWallet(1000);
        $usd = $this->user('USD');
        $this->system('exchange', 'EUR');
        $this->system('exchange', 'USD');

        // Debit 100 EUR / credit 100 USD : les sommes globales s'annulent, pas celles de chaque devise.
        $this->assertViolation('23514', function () use ($a, $usd) {
            $id = $this->insertTransfer($a, $usd, ['type' => 'exchange']);
            $this->leg($id, $a, 'debit', 100);
            $this->leg($id, $usd, 'credit', 100);
            $this->settle();
        }, 'unbalanced');
    }

    public function test_balance_after_must_follow_wallet_history_and_match_wallet_balance(): void
    {
        $a = $this->fundedWallet(1000);
        $b = $this->user();

        // balance_after mensonger (le solde reel du portefeuille est mis a jour correctement).
        $this->assertViolation('23514', function () use ($a, $b) {
            $id = $this->insertTransfer($a, $b);
            $this->leg($id, $a, 'debit', 100, ['after' => 950, 'sync' => false]);
            $this->leg($id, $b, 'credit', 100);
            $this->settle();
        }, 'does not follow');

        // Ecritures coherentes mais solde du portefeuille non mis a jour.
        $this->assertViolation('23514', function () use ($a, $b) {
            $id = $this->insertTransfer($a, $b);
            $this->leg($id, $a, 'debit', 100, ['sync' => false]);
            $this->leg($id, $b, 'credit', 100);
            $this->settle();
        }, 'differs from wallet balance');
    }

    public function test_wallet_balance_cannot_change_without_a_ledger_entry(): void
    {
        $a = $this->fundedWallet(1000);

        $this->assertViolation('23514', function () use ($a) {
            DB::table('wallets')->where('id', $a->id)->update(['balance' => 1050]);
            $this->settle();
        }, 'not backed by the ledger');
    }

    public function test_completed_transfer_requires_ledger_entries(): void
    {
        $a = $this->user();
        $b = $this->user();

        $this->assertViolation('23514', function () use ($a, $b) {
            $this->insertTransfer($a, $b);
            $this->settle();
        }, 'no ledger entries');

        // Un transfert echoue ne produit pas d'ecriture.
        $this->insertTransfer($a, $b, ['status' => 'failed']);
        $this->settle();
        $this->assertSame(1, DB::table('transfers')->where('status', 'failed')->count());
    }

    public function test_transfer_type_and_system_wallet_rules(): void
    {
        $user = $this->user();
        $other = $this->user();
        $usd = $this->user('USD');
        $bank = $this->system('bank');
        $exchange = $this->system('exchange');
        $this->system('exchange', 'USD');
        $usdBank = $this->system('bank', 'USD');

        $cases = [
            'transfer depuis un portefeuille systeme' => fn () => $this->insertTransfer($bank, $user, ['type' => 'transfer']),
            'transfer vers un portefeuille systeme' => fn () => $this->insertTransfer($user, $bank, ['type' => 'transfer']),
            'depot depuis un portefeuille utilisateur' => fn () => $this->insertTransfer($user, $other, ['type' => 'deposit']),
            'depot depuis le portefeuille change' => fn () => $this->insertTransfer($exchange, $user, ['type' => 'deposit']),
            'depot vers un portefeuille systeme' => fn () => $this->insertTransfer($bank, $exchange, ['type' => 'deposit']),
            'depot inter-devises' => fn () => $this->insertTransfer($bank, $usd, ['type' => 'deposit']),
            'echange depuis la banque' => fn () => $this->insertTransfer($bank, $usd, ['type' => 'exchange']),
            'echange depuis le portefeuille change (un echange est entre portefeuilles utilisateur)' => fn () => $this->insertTransfer($exchange, $usd, ['type' => 'exchange']),
            'echange vers la banque' => fn () => $this->insertTransfer($user, $bank, ['type' => 'exchange']),
            'echange vers le portefeuille change' => fn () => $this->insertTransfer($user, $exchange, ['type' => 'exchange']),
            'systeme vers systeme' => fn () => $this->insertTransfer($exchange, $usdBank, ['type' => 'deposit']),
            'echange dans une seule devise' => fn () => $this->insertTransfer($user, $other, ['type' => 'exchange']),
        ];
        foreach ($cases as $case) {
            $this->assertViolation('23514', $case);
        }

        // Cas legitimes.
        $this->insertTransfer($bank, $user, ['type' => 'deposit']);
        $this->insertTransfer($user, $usd, ['type' => 'exchange']);
        $this->insertTransfer($user, $other);
        $this->insertTransfer($user, $usd); // transfert inter-devises : conversion par les portefeuilles de change
        $this->assertSame(4, DB::table('transfers')->count());
    }

    public function test_conversion_requires_the_system_exchange_wallets_of_both_currencies(): void
    {
        $eur = $this->user();
        $usd = $this->user('USD');
        $this->system('exchange', 'EUR'); // celui de USD manque

        $this->assertViolation('23514', fn () => $this->insertTransfer($eur, $usd, ['type' => 'exchange']), 'exchange wallet');
        $this->assertViolation('23514', fn () => $this->insertTransfer($eur, $usd), 'exchange wallet');
        $this->system('exchange', 'USD');
        $this->insertTransfer($eur, $usd, ['type' => 'exchange']);
        $this->assertSame(1, DB::table('transfers')->count());
    }

    public function test_completed_transfer_requires_active_wallets(): void
    {
        $active = $this->user();
        foreach (['frozen', 'closed'] as $status) {
            $inactive = $this->user('EUR', ['status' => $status]);
            $this->assertViolation('23514', fn () => $this->insertTransfer($active, $inactive), 'active');
            $this->assertViolation('23514', fn () => $this->insertTransfer($inactive, $active), 'active');
        }
        $this->insertTransfer($active, $inactive, ['status' => 'failed']);
        $this->assertSame(1, DB::table('transfers')->count());
    }

    // ---------------------------------------------------------------- N2 : jambes rattachees au transfert

    public function test_ledger_legs_must_match_the_transfer_exactly(): void
    {
        $a = $this->fundedWallet(1000);
        $c = $this->fundedWallet(1000);
        $b = $this->user();
        $usd = $this->user('USD');
        $this->system('exchange', 'EUR');
        $this->system('exchange', 'USD');
        $usdBank = $this->system('bank', 'USD');

        $cases = [
            'debit sur un autre portefeuille que la source' => function () use ($a, $b, $c) {
                $id = $this->insertTransfer($a, $b);
                $this->leg($id, $c, 'debit', 100);
                $this->leg($id, $b, 'credit', 100);
            },
            'montants equilibres mais differents du transfert' => function () use ($a, $b) {
                $id = $this->insertTransfer($a, $b);
                $this->leg($id, $a, 'debit', 90);
                $this->leg($id, $b, 'credit', 90);
            },
            'sens inverses' => function () use ($a, $b) {
                $id = $this->insertTransfer($a, $b);
                $this->leg($id, $a, 'credit', 100);
                $this->leg($id, $b, 'debit', 100);
            },
            'ecritures supplementaires equilibrees' => function () use ($a, $b) {
                $id = $this->insertTransfer($a, $b);
                $this->leg($id, $a, 'debit', 100);
                $this->leg($id, $b, 'credit', 100);
                $this->leg($id, $a, 'debit', 5);
                $this->leg($id, $b, 'credit', 5);
            },
            'ecriture dupliquee' => function () use ($a, $b) {
                $id = $this->insertTransfer($a, $b);
                $this->leg($id, $a, 'debit', 100);
                $this->leg($id, $a, 'debit', 100);
                $this->leg($id, $b, 'credit', 100);
                $this->leg($id, $b, 'credit', 100);
            },
            'conversion sans les portefeuilles de change' => function () use ($a, $usd, $usdBank) {
                $id = $this->insertTransfer($a, $usd, ['type' => 'exchange']);
                $this->leg($id, $a, 'debit', 100);
                $this->leg($id, $this->system('exchange', 'EUR'), 'credit', 100);
                $this->leg($id, $usdBank, 'debit', 108);
                $this->leg($id, $usd, 'credit', 108);
            },
            'conversion a deux ecritures seulement' => function () use ($a, $usd) {
                $id = $this->insertTransfer($a, $usd, ['type' => 'exchange']);
                $this->leg($id, $a, 'debit', 100);
                $this->leg($id, $usd, 'credit', 108);
            },
        ];
        foreach ($cases as $label => $case) {
            $this->assertViolation('23514', function () use ($case) {
                $case();
                $this->settle();
            });
        }
        $this->assertSame(0, DB::table('transfers')->where('type', '<>', 'deposit')->count());
    }

    public function test_legs_mismatch_is_reported_as_such(): void
    {
        $a = $this->fundedWallet(1000);
        $b = $this->user();

        $this->assertViolation('23514', function () use ($a, $b) {
            $id = $this->insertTransfer($a, $b);
            $this->leg($id, $a, 'debit', 90);
            $this->leg($id, $b, 'credit', 90);
            $this->settle();
        }, 'do not match the transfer');
    }

    public function test_failed_transfer_cannot_have_ledger_entries(): void
    {
        $a = $this->fundedWallet(1000);
        $b = $this->user();

        $this->assertViolation('23514', function () use ($a, $b) {
            $id = $this->insertTransfer($a, $b, ['status' => 'failed']);
            $this->leg($id, $a, 'debit', 100);
            $this->leg($id, $b, 'credit', 100);
            $this->settle();
        }, 'completed transfer');
    }

    // ---------------------------------------------------------------- N3, N4

    public function test_wallet_is_created_empty(): void
    {
        $user = User::factory()->create();
        foreach ([['balance' => 100], ['balance' => -1], ['version' => 3]] as $bad) {
            $this->assertViolation('23514', fn () => Wallet::factory()->state(['user_id' => $user->id, 'name' => 'w'.json_encode($bad)] + $bad)->create(), 'created with balance 0');
        }
        $this->assertViolation('23514', fn () => Wallet::factory()->system()->state(['balance' => -500])->create(), 'created with balance 0');
        $this->assertSame(0, DB::table('wallets')->count());
        Wallet::factory()->create();
        $this->assertSame(1, DB::table('wallets')->count());
    }

    public function test_system_wallet_name_and_status_are_immutable(): void
    {
        $bank = $this->system('bank');
        $exchange = $this->system('exchange');

        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $bank->id)->update(['name' => 'exchange2']), 'immutable');
        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $bank->id)->update(['status' => 'frozen']), 'immutable');
        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $exchange->id)->update(['status' => 'closed']), 'immutable');
        $this->assertSame('active', DB::table('wallets')->where('id', $bank->id)->value('status'));

        // Les portefeuilles utilisateur restent renommables et gelables.
        $user = $this->user();
        $this->assertSame(1, DB::table('wallets')->where('id', $user->id)->update(['name' => 'renamed', 'status' => 'frozen']));
    }

    // ---------------------------------------------------------------- S4

    public function test_transfers_are_append_only(): void
    {
        $id = $this->insertTransfer($this->user(), $this->user(), ['status' => 'failed']);

        $this->assertViolation('23000', fn () => DB::table('transfers')->where('id', $id)->update(['description' => 'x']), 'append-only');
        $this->assertViolation('23000', fn () => DB::table('transfers')->where('id', $id)->delete(), 'append-only');
        $this->assertNull(DB::table('transfers')->where('id', $id)->value('description'));
    }

    // ---------------------------------------------------------------- S5

    public function test_audit_chain_has_a_single_genesis_and_no_fork(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $c = str_repeat('c', 64);
        DB::table('audit_logs')->insert(['action' => 'genesis', 'prev_hash' => null, 'hash' => $a]);

        $this->assertViolation('23505', fn () => DB::table('audit_logs')->insert(['action' => 'second genesis', 'prev_hash' => null, 'hash' => $b]));
        DB::table('audit_logs')->insert(['action' => 'next', 'prev_hash' => $a, 'hash' => $b]);
        $this->assertViolation('23505', fn () => DB::table('audit_logs')->insert(['action' => 'fork', 'prev_hash' => $a, 'hash' => $c]));
        DB::table('audit_logs')->insert(['action' => 'next2', 'prev_hash' => $b, 'hash' => $c]);
        $this->assertSame(3, DB::table('audit_logs')->count());
    }

    public function test_audit_hashes_must_be_lowercase_hex_sha256(): void
    {
        $ok = str_repeat('a', 64);
        foreach (['zz', str_repeat('A', 64), str_repeat('g', 64), str_repeat('a', 63)] as $bad) {
            $this->assertViolation('23514', fn () => DB::table('audit_logs')->insert(['action' => 'x', 'hash' => $bad]));
            $this->assertViolation('23514', fn () => DB::table('audit_logs')->insert(['action' => 'x', 'prev_hash' => $bad, 'hash' => $ok]));
        }
    }

    // ---------------------------------------------------------------- S6

    public function test_exchange_rates_are_append_only(): void
    {
        $id = DB::table('exchange_rates')->insertGetId(['base' => 'EUR', 'quote' => 'USD', 'rate' => '1.1',
            'valid_from' => '2030-01-01 00:00:00+00']);

        $this->assertViolation('23000', fn () => DB::table('exchange_rates')->where('id', $id)->update(['rate' => '9']), 'append-only');
        $this->assertViolation('23000', fn () => DB::table('exchange_rates')->where('id', $id)->delete(), 'append-only');
    }

    public function test_currency_code_and_minor_unit_are_immutable_but_labels_are_not(): void
    {
        $this->assertViolation('23000', fn () => DB::table('currencies')->where('code', 'XAF')->update(['minor_unit' => 2]), 'immutable');
        $this->assertViolation('23000', fn () => DB::table('currencies')->where('code', 'XAF')->update(['code' => 'XOF']), 'immutable');
        $this->assertSame(1, DB::table('currencies')->where('code', 'XAF')->update(['name' => 'Renamed', 'active' => false]));
        $this->assertSame(0, (int) DB::table('currencies')->where('code', 'XAF')->value('minor_unit'));
    }

    public function test_seeders_never_rewrite_existing_reference_rows(): void
    {
        DB::table('currencies')->where('code', 'EUR')->update(['name' => 'Custom name']);
        DB::table('exchange_rates')->insert(['base' => 'EUR', 'quote' => 'USD', 'rate' => '2.0000000000',
            'valid_from' => ExchangeRateSeeder::VALID_FROM]);

        $this->seed(CurrencySeeder::class);
        $this->seed(ExchangeRateSeeder::class);

        $this->assertSame('Custom name', DB::table('currencies')->where('code', 'EUR')->value('name'));
        $this->assertSame('2.0000000000', DB::table('exchange_rates')->where('base', 'EUR')->where('quote', 'USD')->value('rate'));
    }

    public function test_reference_models_do_not_expose_immutable_columns_to_mass_assignment(): void
    {
        $this->assertNotContains('code', (new Currency)->getFillable());
        $this->assertNotContains('minor_unit', (new Currency)->getFillable());
        $this->assertNull((new Currency(['code' => 'ABC', 'minor_unit' => 3]))->code);
    }

    // ---------------------------------------------------------------- S7

    public function test_wallet_identity_columns_are_immutable(): void
    {
        // Portefeuille sans historique, avec solde non nul : le scenario ou la devise etait modifiable.
        $w = $this->user();
        DB::table('wallets')->where('id', $w->id)->update(['balance' => 500]);
        $other = User::factory()->create();

        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $w->id)->update(['currency' => 'USD']), 'immutable');
        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $w->id)->update(['user_id' => $other->id]), 'immutable');
        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $w->id)->update(['is_system' => true, 'user_id' => null]), 'immutable');
        $sys = $this->system('bank');
        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $sys->id)->update(['is_system' => false, 'user_id' => $other->id]), 'immutable');

        // Colonnes legitimement modifiables, et ecriture sans changement de valeur.
        $this->assertSame(1, DB::table('wallets')->where('id', $w->id)->update(['name' => 'renamed', 'status' => 'frozen', 'currency' => 'EUR']));
        $this->assertSame('EUR', DB::table('wallets')->where('id', $w->id)->value('currency'));
    }

    public function test_wallet_model_does_not_mass_assign_currency(): void
    {
        $this->assertNotContains('currency', (new Wallet)->getFillable());
        $this->assertNull((new Wallet(['name' => 'x', 'currency' => 'USD']))->currency);
    }
}
