<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->foreignUuid('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 64);
            $table->string('subject_type', 64)->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->jsonb('metadata')->nullable();
            // Chainage SHA-256 : prev_hash NULL uniquement pour la premiere ligne.
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64)->unique();

            $table->index(['actor_user_id', 'occurred_at']);
            $table->index(['subject_type', 'subject_id']);
        });

        // Chaine lineaire : une seule genese (prev_hash NULL) et aucune fourche (un successeur par hash).
        DB::statement('ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_prev_hash_unique UNIQUE NULLS NOT DISTINCT (prev_hash)');
        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_hash_format_check CHECK (hash ~ '^[0-9a-f]{64}$')");
        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_prev_hash_format_check CHECK (prev_hash IS NULL OR prev_hash ~ '^[0-9a-f]{64}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
