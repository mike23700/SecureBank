<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Privileges du role applicatif (defense en profondeur, en plus des triggers).
 *
 * Les roles et comptes de connexion sont crees HORS migration par
 * docker/postgres/init/02-bootstrap-roles.sh (superuser, mots de passe via
 * variables d'environnement, idempotent) : une migration ne doit ni porter de
 * secret ni exiger un superuser. Cette migration s'execute avec le compte
 * migrateur (proprietaire des tables) et pose les GRANT / REVOKE par table.
 *
 * Les tables creees plus tard recoivent SELECT/INSERT/UPDATE/DELETE par
 * ALTER DEFAULT PRIVILEGES (script de bootstrap) ; toute table append-only
 * future doit etre ajoutee ici (ou dans une nouvelle migration) pour REVOKE.
 */
return new class extends Migration
{
    /** Aucune modification apres insertion : le role applicatif perd UPDATE, DELETE et TRUNCATE. */
    private const APPEND_ONLY = ['ledger_entries', 'audit_logs', 'transfers', 'exchange_rates'];

    public function up(): void
    {
        $missing = DB::selectOne("SELECT count(*) AS n FROM pg_roles WHERE rolname IN ('securebank_app', 'securebank_migrator')")->n;
        if ((int) $missing !== 2) {
            throw new RuntimeException('Roles securebank_app / securebank_migrator absents : lancer `make db-bootstrap` (docker/postgres/init/02-bootstrap-roles.sh).');
        }

        DB::unprepared('GRANT USAGE ON SCHEMA public TO securebank_app');
        DB::unprepared('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO securebank_app');
        DB::unprepared('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO securebank_app');
        // Le runtime ne touche pas a l'historique des migrations.
        DB::unprepared('REVOKE ALL ON migrations FROM securebank_app');

        foreach (self::APPEND_ONLY as $table) {
            DB::unprepared("REVOKE UPDATE, DELETE, TRUNCATE ON {$table} FROM securebank_app");
            // Meme le proprietaire/migrateur perd TRUNCATE (il peut se le re-accorder explicitement, ce qui laisse une trace).
            DB::unprepared("REVOKE TRUNCATE ON {$table} FROM securebank_migrator");
        }
    }

    public function down(): void
    {
        // Les roles appartiennent au cluster (bootstrap) : on ne les supprime pas, on retire seulement les droits.
        DB::unprepared('REVOKE ALL ON ALL TABLES IN SCHEMA public FROM securebank_app');
        DB::unprepared('REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM securebank_app');
    }
};
