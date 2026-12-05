<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Les tests s'executent avec le compte applicatif, qui n'est ni proprietaire ni superuser et ne peut donc
     * pas faire de DDL : `migrate:fresh` (RefreshDatabase par defaut) est impossible. A la place, le schema est
     * mis a jour une fois par processus via le compte migrateur (`migrate`, non destructif), puis chaque test
     * est isole par une transaction annulee en fin de test.
     */
    protected function setUpTraits()
    {
        if (in_array(RefreshDatabase::class, class_uses_recursive($this), true) && ! RefreshDatabaseState::$migrated) {
            $this->migrateTestDatabaseWithMigratorAccount();
            RefreshDatabaseState::$migrated = true;
        }

        return parent::setUpTraits();
    }

    private function migrateTestDatabaseWithMigratorAccount(): void
    {
        $database = DB::connection('pgsql_migrator')->getDatabaseName();
        if ($database !== 'securebank_test' || DB::connection()->getDatabaseName() !== $database) {
            throw new RuntimeException("Migrations de test refusees : base `{$database}` au lieu de securebank_test.");
        }

        $exit = Artisan::call('migrate', ['--database' => 'pgsql_migrator', '--force' => true]);
        if ($exit !== 0) {
            throw new RuntimeException('migrate (compte migrateur) a echoue : '.Artisan::output());
        }
    }
}
