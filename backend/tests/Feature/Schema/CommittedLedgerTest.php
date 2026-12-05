<?php

namespace Tests\Feature\Schema;

use Database\Seeders\CurrencySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\Concerns\TruncatesAppendOnlyTables;
use Tests\TestCase;

/**
 * N2 : cas qui exigent de VRAIES transactions validees (pas de transaction de test englobante) :
 * une ecriture ne peut pas etre ajoutee apres coup a un transfert deja valide. Donnees nettoyees par
 * TruncatesAppendOnlyTables (compte migrateur) avant et apres chaque test.
 */
class CommittedLedgerTest extends TestCase
{
    use BuildsLedgerFixtures, RefreshDatabase, TruncatesAppendOnlyTables;

    protected $connectionsToTransact = [];

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('pgsql_migrator');
        $this->truncateAllTables();
        $this->seed(CurrencySeeder::class);
    }

    protected function tearDown(): void
    {
        $this->truncateAllTables();
        parent::tearDown();
    }

    private function assertCommitRefused(callable $work, string $messagePart): void
    {
        try {
            DB::transaction($work);
        } catch (PDOException|QueryException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage());

            return;
        }
        $this->fail("Validation de la transaction refusee attendue ({$messagePart}).");
    }

    public function test_entries_cannot_be_appended_to_a_transfer_committed_earlier(): void
    {
        $wallet = DB::transaction(fn () => $this->fundedWallet(1000));
        $bank = $this->system('bank');
        $transfer = DB::table('transfers')->first();
        $this->assertSame(2, DB::table('ledger_entries')->count());

        // Paire equilibree et chainee, mais dans une autre transaction que le transfert.
        $this->assertCommitRefused(function () use ($transfer, $bank, $wallet) {
            $this->leg($transfer->id, $bank, 'debit', 1);
            $this->leg($transfer->id, $wallet, 'credit', 1);
        }, 'same transaction');

        // tx_id fourni par l'appelant : ignore (impose par trigger).
        $this->assertCommitRefused(function () use ($transfer, $bank, $wallet) {
            $this->leg($transfer->id, $bank, 'debit', 1, ['tx_id' => $transfer->tx_id]);
            $this->leg($transfer->id, $wallet, 'credit', 1, ['tx_id' => $transfer->tx_id]);
        }, 'same transaction');

        $this->assertSame(2, DB::table('ledger_entries')->count());
    }

    public function test_a_complete_transfer_commits_in_one_transaction(): void
    {
        $wallet = DB::transaction(fn () => $this->fundedWallet(1000));
        $other = $this->user();

        DB::transaction(function () use ($wallet, $other) {
            $id = $this->insertTransfer($wallet, $other, ['source_amount' => 400, 'destination_amount' => 400]);
            $this->leg($id, $wallet, 'debit', 400);
            $this->leg($id, $other, 'credit', 400);
        });

        $this->assertSame(600, (int) DB::table('wallets')->where('id', $wallet->id)->value('balance'));
        $this->assertSame(4, DB::table('ledger_entries')->count());
    }
}
