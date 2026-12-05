<?php

namespace Tests\Feature\Schema;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TruncatesAppendOnlyTables;
use Tests\TestCase;

/**
 * S2 : preuve que la protection TRUNCATE laisse possibles les futurs tests de concurrence
 * (transactions reellement validees) grace au helper TruncatesAppendOnlyTables.
 */
class TruncationHelperTest extends TestCase
{
    use RefreshDatabase, TruncatesAppendOnlyTables;

    public function test_helper_empties_append_only_tables_and_restores_protections(): void
    {
        $migrator = DB::connection('pgsql_migrator');
        $migrator->table('audit_logs')->insert(['action' => 'committed', 'hash' => str_repeat('d', 64)]);
        $this->assertSame(1, $migrator->table('audit_logs')->count());

        $this->truncateAllTables();

        $this->assertSame(0, $migrator->table('audit_logs')->count());
        foreach (['ledger_entries', 'audit_logs', 'transfers', 'exchange_rates'] as $table) {
            $trigger = $migrator->selectOne('SELECT tgenabled FROM pg_trigger WHERE tgname = ? AND tgrelid = ?::regclass', ["{$table}_no_truncate", $table]);
            $this->assertSame('O', $trigger->tgenabled, "{$table}: trigger TRUNCATE reactive");
            $this->assertFalse((bool) $migrator->selectOne('SELECT has_table_privilege(current_user, ?, ?) AS p', [$table, 'TRUNCATE'])->p, "{$table}: TRUNCATE de nouveau revoque");
        }
    }
}
