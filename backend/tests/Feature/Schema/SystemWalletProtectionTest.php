<?php

namespace Tests\Feature\Schema;

use App\Models\Wallet;
use Database\Seeders\CurrencySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\TestCase;

/**
 * N7, vu du COMPTE APPLICATIF REEL (connexion par defaut) : il dispose de DELETE sur wallets,
 * seul le trigger protege les portefeuilles systeme.
 */
class SystemWalletProtectionTest extends TestCase
{
    use BuildsLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
    }

    private function assertViolation(string $sqlState, callable $action, string $messagePart): void
    {
        try {
            DB::transaction($action);
        } catch (QueryException $e) {
            $this->assertSame($sqlState, $e->getCode(), $e->getMessage());
            $this->assertStringContainsString($messagePart, $e->getMessage());

            return;
        }
        $this->fail("Violation attendue (SQLSTATE {$sqlState}) non levee.");
    }

    public function test_application_account_cannot_delete_a_system_wallet(): void
    {
        $this->assertSame('securebank_app_login', DB::selectOne('SELECT current_user AS u')->u);
        $bank = $this->system('bank');

        $this->assertViolation('23000', fn () => DB::table('wallets')->where('id', $bank->id)->delete(), 'cannot be deleted');
        $this->assertSame(1, DB::table('wallets')->where('id', $bank->id)->count());
    }

    public function test_user_wallet_can_still_be_deleted(): void
    {
        $wallet = $this->user();

        $this->assertSame(1, DB::table('wallets')->where('id', $wallet->id)->delete());
    }

    public function test_conversion_requires_active_exchange_wallets(): void
    {
        $eur = $this->user('EUR');
        $usd = $this->user('USD');
        $this->system('exchange', 'EUR');
        Wallet::factory()->system()->state(['name' => 'exchange', 'currency' => 'USD', 'status' => 'frozen'])->create();

        $this->assertViolation('23514', function () use ($eur, $usd) {
            $this->insertTransfer($eur, $usd, ['type' => 'exchange']);
        }, 'exchange wallets must be active');

        // Un transfert non `completed` (echec) reste enregistrable.
        $this->insertTransfer($eur, $usd, ['type' => 'exchange', 'status' => 'failed']);
        $this->assertSame(1, DB::table('transfers')->count());
    }

    public function test_conversion_with_active_exchange_wallets_is_accepted(): void
    {
        $eur = $this->user('EUR');
        $usd = $this->user('USD');
        $this->system('exchange', 'EUR');
        $this->system('exchange', 'USD');

        $this->insertTransfer($eur, $usd, ['type' => 'exchange']);
        $this->assertSame(1, DB::table('transfers')->count());
    }
}
