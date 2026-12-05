# Brief Phase 1 : schéma de données

**Agent responsable** : `database-engineer` · **Contrôle** : `qa-engineer` (tests de contraintes) puis `security-reviewer` (rôles SQL, immuabilité).
**Prérequis** : Phase 0 validée (`make test` vert, postgres healthy).

## À lire
- `docs/ARCHITECTURE.md` : section 0 (décisions, **multi-devises**, dépôt, bénéficiaire par e-mail) et section 3 (modèle de données).
- Skill `laravel-transfers` (invariants).

## Livrables
1. Migrations, dans cet ordre :
   `currencies` → `users` (UUID, rôle, statut) → `profiles` → `wallets` (devise FK, `is_system`, `CHECK (balance >= 0 OR is_system)`) → `exchange_rates` → `transfers` (type `transfer|deposit|exchange`, montants et devises source/destination, taux figé, UNIQUE idempotence) → `ledger_entries` → `transaction_limits` → `daily_usage` → `audit_logs` → `notifications`.
2. Triggers PostgreSQL anti-UPDATE/DELETE sur `ledger_entries` et `audit_logs` (migration avec `DB::unprepared`, `down()` qui les supprime).
3. Rôles SQL `securebank_migrator` / `securebank_app` (sans UPDATE/DELETE sur les tables append-only) : script dans `docker/postgres/init/` ou migration dédiée, au choix argumenté.
4. Modèles Eloquent (UUID, casts, relations, `$fillable` strict : jamais `balance`, `role`, `user_id`).
5. Factories + seeders : devises EUR (2), USD (2), XAF (0) ; taux fictifs EUR↔USD↔XAF ; portefeuilles système « banque » et « change » par devise ; limites par défaut.

## Hors périmètre
Contrôleurs, routes, services, frontend, logique de transfert.

## Validation (preuves exigées : commande + sortie)
- `make migrate` puis rollback complet puis re-migrate : sans erreur.
- `docker compose exec app php artisan test --filter=Schema` : vert. Tests à écrire (dans `tests/Feature/Schema/`) qui **tentent de violer** chaque contrainte :
  - solde négatif sur portefeuille utilisateur refusé, accepté sur portefeuille système ;
  - `amount <= 0` refusé ; source = destination refusé ;
  - doublon (`initiator_user_id`, `idempotency_key`) refusé ;
  - UPDATE et DELETE sur `ledger_entries` et `audit_logs` refusés ;
  - devise inexistante refusée.
- `php artisan db:seed` idempotent (deux exécutions → mêmes données).

## Rapport attendu (court)
Tables/contraintes/index créés, commandes exécutées et résultats, écarts par rapport à l'architecture et pourquoi.
