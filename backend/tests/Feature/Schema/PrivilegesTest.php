<?php

namespace Tests\Feature\Schema;

use App\Models\Transfer;
use App\Models\Wallet;
use Database\Seeders\CurrencySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Perspective du COMPTE APPLICATIF REEL (connexion par defaut `pgsql`) : il ne doit pas pouvoir
 * contourner les protections du schema (S1, S2, S4, S6).
 */
class PrivilegesTest extends TestCase
{
    use RefreshDatabase;

    private const APPEND_ONLY = ['ledger_entries', 'audit_logs', 'transfers', 'exchange_rates'];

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

    public function test_application_connection_is_not_superuser_and_owns_nothing(): void
    {
        $role = DB::selectOne('SELECT rolname, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls '
            .'FROM pg_roles WHERE rolname = current_user');

        $this->assertSame('securebank_app_login', $role->rolname);
        $this->assertFalse((bool) $role->rolsuper, 'la connexion applicative ne doit pas etre superuser');
        $this->assertFalse((bool) $role->rolcreatedb);
        $this->assertFalse((bool) $role->rolcreaterole);
        $this->assertFalse((bool) $role->rolreplication);
        $this->assertFalse((bool) $role->rolbypassrls);

        $owners = DB::table('pg_tables')->where('schemaname', 'public')->distinct()->pluck('tableowner')->all();
        $this->assertSame(['securebank_migrator'], $owners);
        $this->assertNotContains('securebank_app_login', $owners);
    }

    public function test_application_connection_cannot_bypass_triggers_or_run_ddl(): void
    {
        foreach (self::APPEND_ONLY as $table) {
            $this->assertViolation('42501', fn () => DB::statement("ALTER TABLE {$table} DISABLE TRIGGER ALL"));
            $this->assertViolation('42501', fn () => DB::statement("ALTER TABLE {$table} DISABLE TRIGGER {$table}_append_only"));
            $this->assertViolation('42501', fn () => DB::statement("DROP TRIGGER {$table}_append_only ON {$table}"));
            $this->assertViolation('42501', fn () => DB::statement("TRUNCATE {$table}"));
        }
        $this->assertViolation('42501', fn () => DB::statement('SET session_replication_role = replica'));
        $this->assertViolation('42501', fn () => DB::statement("COPY (SELECT 1) TO PROGRAM 'true'"));
        $this->assertViolation('42501', fn () => DB::statement('DROP TABLE wallets'));
        $this->assertViolation('42501', fn () => DB::statement('CREATE TABLE public.rogue (id int)'));
        $this->assertViolation('42501', fn () => DB::statement('TRUNCATE users'));
        $this->assertViolation('42501', fn () => DB::statement('DROP FUNCTION securebank_forbid_mutation() CASCADE'));
        $this->assertViolation('42501', fn () => DB::statement('SELECT * FROM migrations'));
    }

    public function test_application_connection_has_no_update_delete_truncate_on_append_only_tables(): void
    {
        foreach (self::APPEND_ONLY as $table) {
            foreach (['UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
                $this->assertFalse((bool) DB::selectOne('SELECT has_table_privilege(current_user, ?, ?) AS p', [$table, $privilege])->p,
                    "{$privilege} sur {$table}");
            }
            foreach (['SELECT', 'INSERT'] as $privilege) {
                $this->assertTrue((bool) DB::selectOne('SELECT has_table_privilege(current_user, ?, ?) AS p', [$table, $privilege])->p,
                    "{$privilege} sur {$table}");
            }
        }
        // Les autres tables restent utilisables, mais jamais TRUNCATE.
        $this->assertTrue((bool) DB::selectOne("SELECT has_table_privilege(current_user, 'wallets', 'UPDATE') AS p")->p);
        $this->assertFalse((bool) DB::selectOne("SELECT has_table_privilege(current_user, 'wallets', 'TRUNCATE') AS p")->p);
    }

    public function test_migrator_connection_is_the_owner_but_not_superuser_and_cannot_truncate_append_only_tables(): void
    {
        $migrator = DB::connection('pgsql_migrator');
        $role = $migrator->selectOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user');
        $this->assertFalse((bool) $role->rolsuper);
        $this->assertSame('securebank_migrator', $migrator->selectOne('SELECT current_user AS u')->u);
        $this->assertNotSame(config('database.connections.pgsql.username'), config('database.connections.pgsql_migrator.username'));

        foreach (self::APPEND_ONLY as $table) {
            $this->assertFalse((bool) $migrator->selectOne('SELECT has_table_privilege(current_user, ?, ?) AS p', [$table, 'TRUNCATE'])->p, $table);
        }
    }

    /** Remplace l'ancien test base sur SET ROLE : ici la connexion applicative reelle, sur de vraies lignes. */
    public function test_application_account_is_refused_on_real_rows_but_keeps_normal_dml(): void
    {
        $this->seed(CurrencySeeder::class);
        $a = Wallet::factory()->create();
        $b = Wallet::factory()->create();
        $transfer = Transfer::factory()->raw([
            'source_wallet_id' => $a->id, 'destination_wallet_id' => $b->id, 'initiator_user_id' => $a->user_id,
        ]);
        DB::table('transfers')->insert($transfer);
        $transferId = DB::table('transfers')->value('id');
        $entryId = DB::table('ledger_entries')->insertGetId(['transfer_id' => $transferId, 'wallet_id' => $a->id,
            'currency' => 'EUR', 'direction' => 'debit', 'amount' => 10, 'balance_after' => -10]);
        $auditId = DB::table('audit_logs')->insertGetId(['action' => 'x', 'hash' => str_repeat('b', 64)]);
        $rateId = DB::table('exchange_rates')->insertGetId(['base' => 'EUR', 'quote' => 'USD', 'rate' => '1.1',
            'valid_from' => '2030-01-01 00:00:00+00']);

        foreach (['ledger_entries' => $entryId, 'audit_logs' => $auditId, 'exchange_rates' => $rateId] as $table => $id) {
            $this->assertViolation('42501', fn () => DB::table($table)->where('id', $id)->delete());
            $this->assertViolation('42501', fn () => DB::table($table)->where('id', $id)->update(['id' => $id]));
        }
        $this->assertViolation('42501', fn () => DB::table('transfers')->where('id', $transferId)->update(['description' => 'x']));
        $this->assertViolation('42501', fn () => DB::table('transfers')->where('id', $transferId)->delete());

        $this->assertSame(1, DB::table('wallets')->where('id', $a->id)->update(['name' => 'renamed']));
        $this->assertSame(1, DB::table('ledger_entries')->count());
    }

    /** N3 / N4 avec le compte applicatif reel : ni portefeuille pre-finance, ni echange ou gel des portefeuilles systeme. */
    public function test_application_account_cannot_tamper_with_system_wallets_or_create_funded_wallets(): void
    {
        $this->seed(CurrencySeeder::class);
        $bank = Wallet::factory()->system()->state(['name' => 'bank', 'currency' => 'EUR'])->create();
        $exchange = Wallet::factory()->system()->state(['name' => 'exchange', 'currency' => 'EUR'])->create();

        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $bank->id)->update(['name' => 'exchange']));
        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $exchange->id)->update(['name' => 'bank']));
        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $bank->id)->update(['status' => 'frozen']));
        $this->assertViolation('23514', fn () => Wallet::factory()->state(['balance' => 1000])->create());
        $this->assertSame('bank', DB::table('wallets')->where('id', $bank->id)->value('name'));
    }
}
