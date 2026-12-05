<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Vidage de TOUTES les tables pour les tests qui valident reellement des transactions
 * (concurrence, DatabaseTruncation) et ne peuvent donc pas s'appuyer sur la transaction annulee.
 *
 * Les tables append-only sont protegees par un trigger BEFORE TRUNCATE et par un REVOKE TRUNCATE :
 * le compte applicatif ne peut rien vider. Ce helper utilise le compte migrateur (proprietaire), dans UNE
 * transaction : GRANT TRUNCATE temporaire -> trigger desactive -> TRUNCATE -> trigger reactive -> REVOKE.
 * Un echec annule tout (DDL transactionnel), l'etat protege est donc restaure atomiquement.
 * Refuse hors base `securebank_test`. Usage :
 *
 *     protected function setUp(): void { parent::setUp(); $this->truncateAllTables(); }
 *
 * (a la place de `DatabaseTruncation`, qui tenterait TRUNCATE avec le compte applicatif).
 */
trait TruncatesAppendOnlyTables
{
    /** @var list<string> */
    private array $appendOnlyTables = ['ledger_entries', 'audit_logs', 'transfers', 'exchange_rates'];

    protected function truncateAllTables(): void
    {
        $migrator = DB::connection('pgsql_migrator');
        if ($migrator->getDatabaseName() !== 'securebank_test' || ! app()->environment('testing')) {
            throw new RuntimeException('truncateAllTables est reserve a la base securebank_test (environnement testing).');
        }

        $tables = collect($migrator->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'migrations'"))
            ->pluck('tablename')->all();
        $list = implode(', ', array_map(fn ($t) => '"'.$t.'"', $tables));

        $migrator->transaction(function () use ($migrator, $list) {
            $migrator->statement("SET LOCAL lock_timeout = '5s'");
            foreach ($this->appendOnlyTables as $t) {
                $migrator->statement("GRANT TRUNCATE ON {$t} TO securebank_migrator");
                $migrator->statement("ALTER TABLE {$t} DISABLE TRIGGER {$t}_no_truncate");
            }
            $migrator->statement("TRUNCATE {$list} RESTART IDENTITY CASCADE");
            foreach ($this->appendOnlyTables as $t) {
                $migrator->statement("ALTER TABLE {$t} ENABLE TRIGGER {$t}_no_truncate");
                $migrator->statement("REVOKE TRUNCATE ON {$t} FROM securebank_migrator");
            }
        });
    }
}
