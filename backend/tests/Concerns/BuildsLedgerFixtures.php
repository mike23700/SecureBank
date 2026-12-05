<?php

namespace Tests\Concerns;

use App\Models\Transfer;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fabrique de transferts et d'ecritures ledger valides (ou volontairement falsifiees) pour les tests du schema.
 * Les contraintes differees ne se declenchent qu'au COMMIT : settle() les force.
 */
trait BuildsLedgerFixtures
{
    /** @var array<string, int> */
    protected array $bal = [];

    /** @var array<string, Wallet> */
    protected array $systemWallets = [];

    protected function system(string $name, string $currency = 'EUR'): Wallet
    {
        return $this->systemWallets["{$name}.{$currency}"] ??= Wallet::factory()->system()
            ->state(['name' => $name, 'currency' => $currency])->create();
    }

    protected function user(string $currency = 'EUR', array $state = []): Wallet
    {
        return Wallet::factory()->currency($currency)->state($state)->create();
    }

    protected function insertTransfer(Wallet $from, Wallet $to, array $override = []): string
    {
        $same = $from->currency === $to->currency;
        $id = (string) Str::uuid();
        DB::table('transfers')->insert(array_merge(Transfer::factory()->raw([
            'source_wallet_id' => $from->id, 'destination_wallet_id' => $to->id,
            'source_currency' => $from->currency, 'destination_currency' => $to->currency,
            'initiator_user_id' => $from->user_id ?? $to->user_id ?? User::factory()->create()->id,
            'source_amount' => 100, 'destination_amount' => $same ? 100 : 108,
            'exchange_rate' => $same ? null : '1.08',
        ]), ['id' => $id], $override));

        return $id;
    }

    /** Ecriture dont balance_after suit l'historique ; `after` / `sync` permettent de falsifier. */
    protected function leg(string $transferId, Wallet $w, string $direction, int $amount, array $o = []): void
    {
        $new = ($this->bal[$w->id] ?? 0) + ($direction === 'credit' ? $amount : -$amount);
        DB::table('ledger_entries')->insert(array_filter(['transfer_id' => $transferId, 'wallet_id' => $w->id,
            'currency' => $w->currency, 'direction' => $direction, 'amount' => $amount,
            'balance_after' => $o['after'] ?? $new, 'tx_id' => $o['tx_id'] ?? null], fn ($v) => $v !== null));
        $this->bal[$w->id] = $new;
        if ($o['sync'] ?? true) {
            DB::table('wallets')->where('id', $w->id)->update(['balance' => $new]);
        }
    }

    /** Declenche maintenant les contraintes deferrees (fin de transaction simulee). */
    protected function settle(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    }

    /** Depot ledger-adosse : un portefeuille utilisateur finance depuis le portefeuille systeme `bank`. */
    protected function fundedWallet(int $amount = 1000, string $currency = 'EUR'): Wallet
    {
        $wallet = $this->user($currency);
        $bank = $this->system('bank', $currency);
        $id = $this->insertTransfer($bank, $wallet, ['type' => 'deposit', 'source_amount' => $amount, 'destination_amount' => $amount,
            'exchange_rate' => null]);
        $this->leg($id, $bank, 'debit', $amount);
        $this->leg($id, $wallet, 'credit', $amount);
        $this->settle();

        return $wallet;
    }
}
