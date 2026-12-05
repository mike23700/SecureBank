<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transfers', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->string('type', 16)->default('transfer');
            $table->string('idempotency_key', 64);
            $table->foreignUuid('initiator_user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('source_wallet_id');
            $table->uuid('destination_wallet_id');
            $table->bigInteger('source_amount');
            $table->char('source_currency', 3);
            $table->bigInteger('destination_amount');
            $table->char('destination_currency', 3);
            $table->decimal('exchange_rate', 20, 10)->nullable();
            $table->string('status', 16)->default('completed');
            $table->string('description', 255)->nullable();
            $table->char('request_hash', 64);
            $table->timestampTz('created_at')->useCurrent();

            // Cles composites : la devise figee doit etre celle du portefeuille.
            $table->foreign(['source_wallet_id', 'source_currency'])->references(['id', 'currency'])->on('wallets')->restrictOnDelete();
            $table->foreign(['destination_wallet_id', 'destination_currency'])->references(['id', 'currency'])->on('wallets')->restrictOnDelete();

            $table->unique(['initiator_user_id', 'idempotency_key']);
            $table->index(['source_wallet_id', 'created_at'], 'transfers_source_wallet_created_idx');
            $table->index(['destination_wallet_id', 'created_at'], 'transfers_destination_wallet_created_idx');
        });

        DB::statement("ALTER TABLE transfers ADD CONSTRAINT transfers_type_check CHECK (type IN ('transfer', 'deposit', 'exchange'))");
        DB::statement("ALTER TABLE transfers ADD CONSTRAINT transfers_status_check CHECK (status IN ('completed', 'failed'))");
        DB::statement('ALTER TABLE transfers ADD CONSTRAINT transfers_source_amount_check CHECK (source_amount > 0)');
        DB::statement('ALTER TABLE transfers ADD CONSTRAINT transfers_destination_amount_check CHECK (destination_amount > 0)');
        DB::statement('ALTER TABLE transfers ADD CONSTRAINT transfers_distinct_wallets_check CHECK (source_wallet_id <> destination_wallet_id)');
        // Meme devise : pas de taux, montants egaux. Devises differentes : taux fige obligatoire.
        DB::statement('ALTER TABLE transfers ADD CONSTRAINT transfers_rate_consistency_check CHECK ('
            .'(source_currency = destination_currency AND exchange_rate IS NULL AND source_amount = destination_amount) '
            .'OR (source_currency <> destination_currency AND exchange_rate IS NOT NULL AND exchange_rate > 0))');
        DB::statement('ALTER TABLE transfers ADD CONSTRAINT transfers_request_hash_check CHECK (request_hash ~ \'^[0-9a-f]{64}$\')');
    }

    public function down(): void
    {
        Schema::dropIfExists('transfers');
    }
};
