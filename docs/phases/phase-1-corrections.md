# Phase 1 : corrections (cycle 1/3)

Source : audit `security-reviewer` (7 findings) + contrôle `qa-engineer` (section QA ajoutée ci-dessous à réception).
Agent : `database-engineer`. Chaque correction doit être accompagnée d'un **test qui échoue sans elle**.

## Sécurité

### S1 (élevée) : l'application se connecte en superuser propriétaire des tables
REVOKE et triggers sont contournables (`DISABLE TRIGGER`, `session_replication_role`, `TRUNCATE`, `COPY ... PROGRAM`).
- Deux comptes de connexion : `securebank_app_login` (LOGIN, NOSUPERUSER, NOCREATEDB, NOCREATEROLE, IN ROLE `securebank_app`) et un compte propriétaire/migrateur `securebank_migrator_login` (IN ROLE `securebank_migrator`).
- `securebank_migrator` (ou rôle propriétaire NOLOGIN dédié) devient propriétaire du schéma et des tables.
- Laravel : connexion `pgsql` = compte app ; connexion `pgsql_migrator` = compte migrateur ; `make migrate` et la CI utilisent `--database=pgsql_migrator`.
- `ALTER DEFAULT PRIVILEGES FOR ROLE securebank_migrator IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO securebank_app` (+ séquences), puis REVOKE ciblés sur les tables append-only.
- Création des comptes : script `docker/postgres/init/` **et** étape équivalente en CI ; mots de passe par variables d'environnement (valeurs de dev dans `.env.example` uniquement).
- Base de dev existante : documenter la commande unique pour créer les comptes sans recréer le volume.
- Test : `SELECT rolsuper FROM pg_roles WHERE rolname = current_user` → false pour la connexion applicative.

### S2 (moyenne) : TRUNCATE non couvert
- Trigger `BEFORE TRUNCATE ... FOR EACH STATEMENT` sur les tables append-only ; REVOKE TRUNCATE au migrateur sur ces tables.
- `DB::prohibitDestructiveCommands(app()->isProduction())` dans `AppServiceProvider`.
- Attention : les futurs tests de concurrence (`DatabaseTruncation`) doivent rester possibles en environnement testing → documenter la solution retenue (ex. exclure ces tables de la troncature et les nettoyer autrement, ou désactiver le trigger uniquement via le compte migrateur en testing).

### S3 (moyenne) : équilibre du ledger garanti seulement par le code
- `CONSTRAINT TRIGGER ... DEFERRABLE INITIALLY DEFERRED AFTER INSERT ON ledger_entries` : à la fin de la transaction, pour chaque `transfer_id` et chaque devise, somme des débits = somme des crédits ; `balance_after` = solde du portefeuille.
- Trigger `BEFORE INSERT ON transfers` : `type='transfer'` → deux portefeuilles non système ; source système → `type IN ('deposit','exchange')` avec le bon portefeuille (`bank` pour un dépôt) ; portefeuilles `active`.
- (Optionnel, à justifier) borne basse sur les portefeuilles système.

### S4 (moyenne) : `transfers` réécrivable
- `transfers` devient append-only (trigger + REVOKE UPDATE/DELETE/TRUNCATE).

### S5 (faible) : chaînage d'audit non contraint
- `UNIQUE (prev_hash) NULLS NOT DISTINCT` (une seule genèse, pas de fourche) ; CHECK format hexadécimal 64 sur `hash` et `prev_hash`.

### S6 (faible) : taux et devises modifiables sur place
- `exchange_rates` append-only ; trigger interdisant UPDATE de `currencies.code` et `currencies.minor_unit` ; seeders en `insertOrIgnore` ; retirer `code` du `$fillable` de `Currency`.

### S7 (faible) : devise d'un portefeuille mass-assignable
- Trigger `BEFORE UPDATE OF currency, is_system, user_id ON wallets` → exception ; retirer `currency` du `$fillable` (création via `forceFill` dans le futur service).

## QA (statut ⚠️ validé avec réserves)
- Confirme S1 (compte `securebank` superuser, `rolsuper = t`), S2 (pas de trigger TRUNCATE) et S7 (devise modifiable tant que le portefeuille n'a pas d'historique, y compris avec un solde non nul).
- A ajouté `backend/tests/Feature/Schema/SchemaEdgeCasesTest.php` (13 tests) : **à conserver** ; adapter seulement les assertions de privilèges si S1 les change, sans affaiblir ce qu'elles vérifient.
- Méthode de preuve à réutiliser : retirer temporairement chaque nouvelle contrainte dans la transaction d'un test et vérifier qu'un test devient rouge.

## Validation
- `make test` et `make lint` verts ; l'isolation `securebank_test` intacte.
- Rollback complet + re-migrate sur la base de test, via le compte migrateur.
- La CI GitHub doit rester verte (vérifier `.github/workflows/ci.yml` : comptes, connexion migrateur).
