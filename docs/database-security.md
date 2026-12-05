# Securite de la base de donnees (Phase 1, correctifs S1 a S7)

## Comptes SQL
| Compte | Role | Usage |
|---|---|---|
| `securebank` (`DB_USERNAME`) | superuser du cluster | init du volume et `make db-bootstrap` uniquement ; jamais l'application |
| `securebank_migrator_login` | membre de `securebank_migrator` (proprietaire du schema et des tables ; `ALTER ROLE ... SET role`) | migrations : connexion Laravel `pgsql_migrator` |
| `securebank_app_login` | membre de `securebank_app` ; NOSUPERUSER, NOCREATEDB, NOCREATEROLE | runtime et tests : connexion `pgsql` |

- Creation : `docker/postgres/init/02-bootstrap-roles.sh` (idempotent ; rejoue le mot de passe et adopte les objets existants). Premier demarrage d'un volume : automatique. **Cluster existant : `make db-bootstrap`** (le conteneur postgres doit avoir `DB_APP_PASSWORD` et `DB_MIGRATOR_PASSWORD` : `docker compose up -d postgres` une fois). CI : etape dediee, `PGHOST/PGUSER/PGPASSWORD` + `BOOTSTRAP_DATABASES=securebank_test`.
- Migrations : `make migrate` = `docker compose run --rm --no-deps -T tools php artisan migrate --force --database=pgsql_migrator`. Le compte applicatif ne peut pas faire de DDL.
- **Le compte migrateur n'existe pas dans les conteneurs d'execution** (app, queue, scheduler) : `DB_MIGRATOR_*` n'est injecte que dans le service ponctuel `tools` (profil `tools`, utilise par `make migrate` et `make test`) ; `config/database.php` n'enregistre `pgsql_migrator` que si `DB_MIGRATOR_PASSWORD` est defini ; il ne doit pas figurer dans `backend/.env`. `make check-runtime-env` (execute par `make test`) verifie les trois conteneurs et la configuration. En CI, les variables ne sont portees que par les etapes bootstrap, migration et tests.
- Privileges : `ALTER DEFAULT PRIVILEGES` (bootstrap) donne DML au role applicatif sur les futures tables ; la migration `..._create_sql_roles` retire UPDATE/DELETE/TRUNCATE sur les tables append-only (`ledger_entries`, `audit_logs`, `transfers`, `exchange_rates`) et TRUNCATE au proprietaire. **Toute nouvelle table append-only : ajouter trigger + REVOKE dans sa migration.**

## Tests
- Les tests tournent avec le compte applicatif. `TestCase` applique les migrations en attente via le migrateur (une fois par processus, `migrate` non destructif, refuse hors `securebank_test`) puis isole chaque test par transaction. `migrate:fresh` n'est plus utilise.
- `RunsAsSchemaOwner` : les tests de logique du schema (CHECK, FK, triggers) s'executent avec la connexion proprietaire ; sans cela le REVOKE (42501) refuse avant d'atteindre les triggers. `PrivilegesTest` couvre la perspective du compte applicatif.
- Contraintes deferrees (S3) : `SET CONSTRAINTS ALL IMMEDIATE` dans un test, sinon elles ne se declenchent qu'au COMMIT.
- Tests de concurrence (transactions reellement validees, ex. `DatabaseTruncation`) : le compte applicatif ne peut plus TRUNCATE. Utiliser `Tests\Concerns\TruncatesAppendOnlyTables::truncateAllTables()` (compte migrateur, une transaction : GRANT TRUNCATE -> trigger desactive -> TRUNCATE -> reactivation -> REVOKE ; refuse hors `securebank_test`). Ne pas utiliser le trait `DatabaseTruncation` de Laravel.

## Invariants financiers portes par la base
- Fin de transaction : debits = credits par transfert et par devise ; `balance_after` suit l'historique du portefeuille (depart a 0) ; dernier `balance_after` = solde ; tout changement de `wallets.balance` est adosse au ledger.
- Rattachement des ecritures (N2) : une ecriture appartient a un transfert `completed` insere **dans la meme transaction** (`tx_id` = `txid_current()`, impose par trigger sur `transfers` et `ledger_entries`) ; jambes exactes, nombre borne : 2 ecritures (debit source / credit destination) ou 4 pour une conversion (debit source -> credit `exchange` devise source ; debit `exchange` devise destination -> credit destination), sous un meme `transfer_id`. Un transfert `completed` a des ecritures.
- Un portefeuille est **cree avec `balance = 0` et `version = 0`** (trigger BEFORE INSERT, N3) : il n'est finance que par des ecritures (depot depuis `bank`). Nom et statut d'un portefeuille systeme sont immuables (N4).
- A l'insertion d'un transfert : aucun portefeuille systeme en destination ; source systeme uniquement pour un `deposit` depuis `bank` (meme devise) ; `exchange` = devises differentes ; toute conversion (type `exchange` ou transfert inter-devises) exige les portefeuilles systeme `exchange` des deux devises ; portefeuilles `active` si `completed`.
- Immuables : `wallets.currency/is_system/user_id`, `currencies.code/minor_unit`.
- Production : `DB::prohibitDestructiveCommands(app()->isProduction())`.
- `DB::prohibitDestructiveCommands` couvre `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` et `db:wipe` (Laravel 12, verifie dans `Facade/DB.php` et par `ProductionGuardTest`). Le garde-fou ne s'active que si `APP_ENV=production` : il ne remplace pas le moindre privilege (le compte applicatif ne peut de toute facon pas faire de DDL). En production, `php artisan migrate` (sans rollback) reste autorise.
