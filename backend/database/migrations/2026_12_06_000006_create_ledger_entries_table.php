<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('transfer_id')->constrained('transfers')->restrictOnDelete();
            $table->uuid('wallet_id');
            // Devise du portefeuille, pour verifier l'equilibre debits/credits par devise.
            $table->char('currency', 3);
            $table->string('direction', 6);
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign(['wallet_id', 'currency'])->references(['id', 'currency'])->on('wallets')->restrictOnDelete();
            $table->index(['wallet_id', 'id'], 'ledger_entries_wallet_id_id_idx');
            $table->index('transfer_id');
        });

        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_direction_check CHECK (direction IN ('debit', 'credit'))");
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_amount_check CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
