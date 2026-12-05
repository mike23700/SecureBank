<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_limits', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 16);
            $table->foreignUuid('user_id')->nullable()->constrained('users')->restrictOnDelete();
            // Montants exprimes en unites mineures de la devise de reference.
            $table->char('currency', 3)->default('EUR');
            $table->bigInteger('per_transfer_max');
            $table->bigInteger('daily_max');
            $table->integer('daily_count_max');
            $table->timestamps();

            $table->foreign('currency')->references('code')->on('currencies')->restrictOnDelete();
        });

        // NULLS NOT DISTINCT (PostgreSQL 15+) : une seule ligne 'default' malgre user_id NULL.
        DB::statement('CREATE UNIQUE INDEX transaction_limits_scope_user_unique ON transaction_limits (scope, user_id) NULLS NOT DISTINCT');
        DB::statement("ALTER TABLE transaction_limits ADD CONSTRAINT transaction_limits_scope_check CHECK (scope IN ('default', 'user'))");
        DB::statement("ALTER TABLE transaction_limits ADD CONSTRAINT transaction_limits_scope_user_check CHECK ((scope = 'default') = (user_id IS NULL))");
        DB::statement('ALTER TABLE transaction_limits ADD CONSTRAINT transaction_limits_positive_check CHECK (per_transfer_max > 0 AND daily_max > 0 AND daily_count_max > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_limits');
    }
};
