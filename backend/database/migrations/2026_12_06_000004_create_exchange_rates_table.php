<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->char('base', 3);
            $table->char('quote', 3);
            // 1 unite majeure de base = rate unites majeures de quote.
            $table->decimal('rate', 20, 10);
            $table->timestampTz('valid_from');
            $table->timestamps();

            $table->foreign('base')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreign('quote')->references('code')->on('currencies')->restrictOnDelete();
            // Sert aussi la lecture du taux en vigueur (base, quote, valid_from <= now ORDER BY valid_from DESC).
            $table->unique(['base', 'quote', 'valid_from']);
        });

        DB::statement('ALTER TABLE exchange_rates ADD CONSTRAINT exchange_rates_rate_check CHECK (rate > 0)');
        DB::statement('ALTER TABLE exchange_rates ADD CONSTRAINT exchange_rates_pair_check CHECK (base <> quote)');
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
