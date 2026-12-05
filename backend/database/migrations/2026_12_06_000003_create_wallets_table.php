<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            // NULL uniquement pour les portefeuilles systeme (banque, change).
            $table->foreignUuid('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('name', 64);
            $table->char('currency', 3);
            $table->bigInteger('balance')->default(0);
            $table->boolean('is_system')->default(false);
            $table->string('status', 16)->default('active');
            $table->bigInteger('version')->default(0);
            $table->timestamps();

            $table->foreign('currency')->references('code')->on('currencies')->restrictOnDelete();
            $table->unique(['user_id', 'name']);
            // Cible des cles etrangeres composites (id, devise) de transfers et ledger_entries.
            $table->unique(['id', 'currency']);
        });

        DB::statement('ALTER TABLE wallets ADD CONSTRAINT wallets_balance_check CHECK (balance >= 0 OR is_system)');
        DB::statement('ALTER TABLE wallets ADD CONSTRAINT wallets_system_owner_check CHECK ((user_id IS NULL) = is_system)');
        DB::statement("ALTER TABLE wallets ADD CONSTRAINT wallets_status_check CHECK (status IN ('active', 'frozen', 'closed'))");
        // Un seul portefeuille systeme de chaque nom par devise (UNIQUE user_id,name ne couvre pas les NULL).
        DB::statement('CREATE UNIQUE INDEX wallets_system_name_currency_unique ON wallets (currency, name) WHERE is_system');
    }

    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};
