# SecureBank : Architecture et plan d'implémentation

> Plateforme bancaire FICTIVE (aucun argent réel), projet d'entraînement pour une équipe d'agents Claude Code. Ce document ne contient aucun code applicatif.
> Vérifié : le dépôt est vide. PHP 7.4 et Composer 1.10 sont présents en local. Tout s'exécute donc dans Docker.
> Je n'ai pas relu de code, puisqu'il n'y en a pas. Les versions ci-dessous sont des choix à valider avec `docker compose run composer show` en Phase 0.

## 0. Décisions validées par l'utilisateur (2026-12-05)

Ces décisions **priment** sur les hypothèses des sections suivantes.

| # | Question | Décision |
|---|---|---|
| 1 | Versions | Laravel 12, PHP 8.3, PostgreSQL 16 (à épingler en Phase 0). |
| 2 | Devises | **Multi-devises** fictives (EUR, USD, XAF au départ). |
| 3 | Bénéficiaire | Désigné par **e-mail**. |
| 4 | Fonds initiaux | **Dépôt fictif** (pas de crédit automatique à l'inscription). |
| 5 | 2FA, vérification e-mail, reset mot de passe | **Hors MVP**. |
| 6 | CI | À confirmer (GitHub Actions proposé). |

### Conséquences sur la conception

**Multi-devises**
- Table `currencies` : `code` CHAR(3) PK, `name`, `minor_unit` SMALLINT (2 pour EUR/USD, 0 pour XAF), `active`. Les montants restent des `BIGINT` en **unités mineures** de la devise du portefeuille ; `Money` porte la devise et refuse toute opération entre devises différentes sans conversion explicite.
- Chaque portefeuille a une devise fixe (`wallets.currency` FK vers `currencies`), non modifiable après création.
- Table `exchange_rates` : `base`, `quote`, `rate` NUMERIC(20,10), `valid_from`, UNIQUE (`base`, `quote`, `valid_from`). Taux **fictifs**, saisis par seeder ou par l'admin (audit obligatoire).
- Transfert entre devises différentes : le taux en vigueur est lu **dans la transaction**, puis figé sur la ligne `transfers` (`source_amount`, `source_currency`, `destination_amount`, `destination_currency`, `exchange_rate`). Arrondi : **vers le bas** au profit de la banque (règle unique, documentée, testée). Les écritures ledger restent équilibrées **par devise** via un portefeuille système de change par devise (débit utilisateur en EUR ↔ crédit change EUR ; débit change USD ↔ crédit utilisateur USD). Une conversion est **une seule ligne `transfers`** (taux figé) avec **quatre écritures sous le même `transfer_id`** : débit portefeuille source → crédit `exchange` devise source ; débit `exchange` devise destination → crédit portefeuille destination. La base impose les portefeuilles `exchange` des deux devises et les jambes exactes (migration `..._000014`).
- Les limites (`transaction_limits`, `daily_usage`) sont exprimées dans une **devise de référence** (EUR) ; la conversion utilise le même taux figé.
- Dashboard : soldes par devise + total converti en devise de référence (indicatif, taux du jour).

**Bénéficiaire par e-mail**
- `POST /transfers` reçoit `recipient_email` + `destination_currency` (ou rien : premier portefeuille actif du bénéficiaire dans la devise source, sinon erreur).
- **Anti-énumération** : la réponse est identique (même code, même message, temps de réponse comparable) que l'e-mail existe ou non ; aucun nom complet n'est révélé avant confirmation (masquage type `j***@exemple.com`). Throttle dédié sur cette résolution.

**Dépôt fictif**
- `POST /wallets/{wallet}/deposits` (en-tête `Idempotency-Key` obligatoire) : crédite le portefeuille depuis un **portefeuille système « banque »** par devise (seul portefeuille autorisé à avoir un solde négatif : exclu du `CHECK` via `is_system`, ou contrainte séparée).
- Plafonds : par dépôt et par jour (ex. 1 000 unités de la devise, 5 dépôts/jour), audités.
- Même moteur que les transferts (transaction, verrous ordonnés, ledger, audit) : un dépôt est un transfert `banque → utilisateur` de type `deposit`.
- Bannière UI « Argent fictif » sur le formulaire de dépôt.

**Hors MVP** : 2FA, vérification d'e-mail, réinitialisation du mot de passe (Mailpit reste utile pour les notifications).

## 1. Résumé et hypothèses

**Résumé.** Le projet est un monorepo `backend/` (API Laravel), `frontend/` (SPA Vue) et `docker/`. Le backend repose sur un **ledger à double entrée** et un solde dénormalisé protégé par `CHECK`. Les transferts s'exécutent dans une transaction PostgreSQL avec `SELECT ... FOR UPDATE` dans un ordre déterministe, plus une clé d'idempotence. Redis sert au cache, aux verrous de confort et au rate limiting. La vérité reste en base.

**Versions choisies (à épingler dans les Dockerfile et `composer.json`)**

| Composant | Choix | Justification |
|---|---|---|
| PHP | 8.3-fpm (alpine) | Version stable et largement supportée. 8.4 est possible si Laravel 12 le valide. |
| Laravel | 12.x (LTS-like courant) | Si Laravel 13 est stable à l'installation, le prendre. Vérifier la compatibilité de PHP en Phase 0. |
| PostgreSQL | 16 | Support mûr, `NUMERIC` et `CHECK` robustes. |
| Redis | 7 | Cache, files d'attente, throttle. |
| Vue | 3.5 + Vite + Pinia + Vue Router + TypeScript | Standard actuel. Node 20 dans le conteneur frontend. |
| Tests | PHPUnit 11 (via Laravel) + Vitest côté front | PHPUnit est imposé. |

**Authentification : Sanctum en mode SPA (cookie + CSRF), pas de JWT, pas de Passport.**
- La SPA et l'API sont servies sous le même domaine via nginx (`/api` proxy vers php-fpm). Les cookies `HttpOnly` + `SameSite=Lax` évitent de stocker un token dans `localStorage`, donc l'exfiltration par XSS.
- Passport (OAuth2) est surdimensionné : pas de clients tiers.
- JWT est écarté : la révocation est difficile et le stockage côté navigateur est plus risqué.
- Les tokens personnels Sanctum (Bearer) restent disponibles pour les tests API et un futur client mobile. Ils sont hors périmètre MVP.

**Hypothèses (à confirmer, cf. section 12)**
- Une seule devise (EUR fictif) en MVP. Le champ `currency` existe pour évolution.
- Pas de KYC réel, pas de vrai e-mail sortant (Mailpit en dev).
- Le transfert est interne : utilisateur vers utilisateur, par identifiant public de portefeuille ou e-mail du bénéficiaire.
- Rôles : `user` et `admin` (lecture de l'audit et des stats globales). L'admin ne peut pas déplacer d'argent.

## 2. Architecture globale

**Services Docker Compose**

| Service | Image | Rôle |
|---|---|---|
| `nginx` | nginx:alpine | Point d'entrée unique. Sert le build du front et proxifie `/api` vers `app`. |
| `app` | PHP 8.3-fpm (Dockerfile maison) | API Laravel. |
| `queue` | même image que `app` | `php artisan queue:work` (notifications, agrégats). |
| `scheduler` | même image | `schedule:work` (agrégats analytiques, purge d'idempotence). |
| `postgres` | postgres:16-alpine | Base principale. Volume nommé. Une base `securebank_test` séparée. |
| `redis` | redis:7-alpine | Cache, verrous, throttle, queues. Mot de passe requis. |
| `frontend` | node:20-alpine | Vite dev server (profil `dev`). En prod, build statique servi par nginx. |
| `mailpit` | axllent/mailpit | Capture des e-mails (profil `dev`). |

Réseau interne unique. Seul `nginx` publie un port (8080). Postgres et Redis ne sont pas publiés (ou liés à 127.0.0.1 en dev). Les healthchecks sont obligatoires pour postgres et redis, et `app` utilise `depends_on: condition: service_healthy`.

**Arborescence du monorepo**

```
SecureBank/
├── CLAUDE.md                 # conventions pour les agents (commandes, règles)
├── Makefile                  # make up / test / lint / migrate / fresh
├── docker-compose.yml
├── .env.example              # sans secret réel
├── docs/ARCHITECTURE.md
├── docker/
│   ├── nginx/default.conf
│   ├── php/Dockerfile, php.ini, opcache.ini
│   ├── postgres/init/        # création de la base de test, rôles
│   └── frontend/Dockerfile
├── backend/                  # Laravel
│   ├── app/
│   │   ├── Domain/           # Money (value object), Ledger, Transfer, Limits
│   │   ├── Http/Controllers/Api/V1/, Requests/, Resources/
│   │   ├── Policies/
│   │   ├── Models/
│   │   ├── Services/         # TransferService, LimitService, AuditLogger
│   │   ├── Events/, Listeners/, Notifications/
│   │   └── Console/
│   ├── database/migrations, factories, seeders
│   ├── routes/api.php
│   └── tests/Unit, Feature, Security, Concurrency
└── frontend/
    ├── src/{api,stores,router,views,components,composables}
    └── tests/
```

**Conventions.** Préfixe d'API `/api/v1`. Les contrôleurs sont minces et la logique est dans `Services` (ou `Domain`). Les `FormRequest` valident, les `Resource` formatent, les `Policy` autorisent. Cette organisation permet aux agents de travailler sur des fichiers disjoints.

## 3. Modèle de données

**Montants : entiers en centimes (`BIGINT`), pas `NUMERIC`.**
- Pas d'erreur d'arrondi flottant côté PHP, arithmétique entière exacte, comparaisons simples.
- `NUMERIC(19,2)` est aussi exact en base, mais PHP le manipule en chaîne ou en float, ce qui est source d'erreurs.
- Contrepartie : le multi-devises avec décimales variables exige un `scale` par devise. C'est hors MVP.
- Un value object `Money` (entier + devise) interdit tout `float` dans le domaine.

**Ledger à double entrée plutôt que solde mutable seul : recommandé, en version hybride.**
- Source de vérité : `ledger_entries`, en append-only. Chaque transfert produit un débit et un crédit de même montant.
- `wallets.balance` est un solde dénormalisé, mis à jour dans la même transaction. Il est protégé par `CHECK (balance >= 0)`.
- Invariant vérifiable : pour chaque portefeuille, `balance = SUM(crédits) - SUM(débits)`. Une commande `ledger:reconcile` et un test le vérifient.
- Pourquoi : auditabilité, détection de corruption, historique reconstructible. Un solde mutable seul n'offre aucune preuve en cas de bug.
- Coût : une écriture de plus par transfert. C'est négligeable pour un projet d'entraînement.

**Tables (colonnes clés)**

`users`
- `id` (UUID), `name`, `email` (UNIQUE, stocké en minuscules), `password` (hash Argon2id ou bcrypt)
- `role` (CHECK IN `user`, `admin`), `status` (`active`, `locked`), `email_verified_at`, `last_login_at`, timestamps

`profiles`
- `user_id` (PK et FK, 1-1), `phone`, `address`, `birth_date`, `locale`, `notification_prefs` (JSONB)

`wallets`
- `id` (UUID), `user_id` (FK, ON DELETE RESTRICT), `name`, `currency` (CHAR(3)), `balance` (BIGINT NOT NULL DEFAULT 0)
- `status` (`active`, `frozen`, `closed`), `version` (BIGINT, optionnel)
- Contraintes : `CHECK (balance >= 0)`, UNIQUE (`user_id`, `name`)
- Index : (`user_id`)

`transfers`
- `id` (UUID), `idempotency_key` (VARCHAR(64) NOT NULL), `initiator_user_id` (FK)
- `source_wallet_id`, `destination_wallet_id` (FK), `amount` (BIGINT), `currency`
- `status` (`completed`, `failed`), `description`, `request_hash` (SHA-256 du payload normalisé), `created_at`
- Contraintes : `CHECK (amount > 0)`, `CHECK (source_wallet_id <> destination_wallet_id)`, **UNIQUE (`initiator_user_id`, `idempotency_key`)**
- Index : (`source_wallet_id`, `created_at` DESC), (`destination_wallet_id`, `created_at` DESC)

`ledger_entries` (append-only)
- `id` (BIGINT identity), `transfer_id` (FK), `wallet_id` (FK), `direction` (CHECK IN `debit`, `credit`)
- `amount` (CHECK > 0), `balance_after` (BIGINT), `created_at`
- Index : (`wallet_id`, `id` DESC), (`transfer_id`)
- Un trigger `BEFORE UPDATE OR DELETE` lève une exception, ce qui garantit l'immuabilité.

`transaction_limits`
- `id`, `scope` (`default` ou `user`), `user_id` (nullable), `per_transfer_max`, `daily_max`, `daily_count_max`
- UNIQUE (`scope`, `user_id`)
- Les valeurs par défaut sont seedées. Un `CHECK` impose des montants positifs.

`daily_usage` (compteur de limites, source de vérité en base)
- PK (`user_id`, `day`), `total_amount`, `tx_count`
- Mis à jour dans la transaction de transfert, sous verrou de ligne.

`notifications` : table standard Laravel (UUID, `notifiable_id`, `type`, `data` JSONB, `read_at`). Index (`notifiable_id`, `read_at`).

`audit_logs` (append-only)
- `id` (BIGINT), `occurred_at`, `actor_user_id` (nullable), `action` (ex. `auth.login_failed`, `transfer.created`, `wallet.created`, `limit.changed`)
- `subject_type`, `subject_id`, `ip`, `user_agent`, `metadata` (JSONB, sans donnée sensible), `prev_hash`, `hash` (chaînage SHA-256)
- Mêmes triggers anti-UPDATE/DELETE, et un rôle SQL applicatif sans droit `UPDATE`/`DELETE` sur cette table.

`analytics_daily` (optionnelle, alimentée par le scheduler) : `user_id`, `day`, `inflow`, `outflow`, `tx_count`.

**Rôles SQL.** `securebank_migrator` (DDL) et `securebank_app` (DML limité, sans `UPDATE`/`DELETE` sur `ledger_entries` et `audit_logs`). C'est un bon exercice pour `database-engineer`.

## 4. Stratégie de transfert

**Algorithme (dans `TransferService::execute`)**

1. Valider la requête (`FormRequest`) : montant entier > 0, portefeuilles en UUID, en-tête `Idempotency-Key` obligatoire (UUID v4 ou chaîne de 16 à 64 caractères).
2. Autoriser par Policy : `source_wallet.user_id == auth id`. La destination est résolue sans fuite d'information (réponse identique si elle n'existe pas ou est inactive).
3. Ouvrir `DB::transaction` avec `isolation READ COMMITTED` (suffisant avec verrous explicites) et gérer les retries sur deadlock (3 tentatives).
4. **Idempotence** :
   - `INSERT ... ON CONFLICT (initiator_user_id, idempotency_key) DO NOTHING`, puis relecture.
   - Même clé et même `request_hash` : renvoyer le résultat d'origine (HTTP 200, en-tête `Idempotent-Replay: true`).
   - Même clé mais `request_hash` différent : HTTP 422 ou 409.
5. **Verrouillage déterministe** : `SELECT ... FROM wallets WHERE id IN (src, dst) ORDER BY id FOR UPDATE`. L'ordre par `id` est identique pour toutes les transactions, donc il n'y a pas de deadlock entre A→B et B→A.
6. Revérifier sous verrou : portefeuilles `active`, devises identiques, `balance >= amount`.
7. Limites : verrouiller ou créer la ligne `daily_usage` de l'initiateur (`INSERT ... ON CONFLICT DO NOTHING`, puis `FOR UPDATE`). Vérifier `per_transfer_max`, `daily_max` et `daily_count_max`, puis incrémenter. Le jour est calculé en UTC (choix à documenter).
8. Écrire : `UPDATE wallets SET balance = balance ± amount`, deux lignes `ledger_entries` avec `balance_after`, et la ligne `transfers`.
9. Écrire l'audit log dans la même transaction. Un échec d'audit annule le transfert.
10. `commit`, puis dispatch **après commit** (`afterCommit`) des événements de notification vers la queue.

Le `CHECK (balance >= 0)` est le filet de sécurité ultime : même si la logique PHP a un bug, la base refuse un solde négatif.

**Rôle exact de Redis**
- Rate limiting (throttle Laravel) et files d'attente.
- Cache des lectures coûteuses : agrégats du dashboard, TTL court, invalidé à la fin d'un transfert. Les clés incluent l'identifiant utilisateur.
- Verrou applicatif optionnel (`Cache::lock("transfer:user:{id}", 5)`) pour lisser les rafales d'un même utilisateur et éviter de saturer les verrous SQL. C'est un confort, jamais une garantie.
- **Redis n'est PAS la source de vérité** de l'idempotence, des soldes ni des limites. Si Redis tombe, les transferts restent corrects (seuls le cache et le throttle sont dégradés). Cette décision doit être explicite dans le code et les tests.
- Pour le throttle, choisir fail-closed (refuser) ou fail-open selon la route. Recommandation : fail-closed sur login et transfert.

**Nettoyage.** Les clés d'idempotence sont conservées 24 h minimum. Une purge par le scheduler est possible, mais la ligne `transfers` fait foi. La contrainte UNIQUE persiste tant que la ligne existe.

## 5. API REST (`/api/v1`)

Toutes les routes sauf `register` et `login` exigent `auth:sanctum`. Réponses JSON via `Resource`. Les identifiants sont des UUID, jamais des entiers séquentiels.

| Méthode | Route | Rôle | Remarque |
|---|---|---|---|
| POST | `/auth/register` | public | Throttle strict, politique de mot de passe |
| POST | `/auth/login` | public | Throttle par IP et par e-mail, audit des échecs |
| POST | `/auth/logout` | user | Invalide la session |
| GET | `/me` | user | Utilisateur courant et profil |
| PUT | `/me/profile` | user | Champs en liste blanche (pas de `role`) |
| PUT | `/me/password` | user | Mot de passe actuel requis, audit |
| GET | `/wallets` | user | Uniquement ses portefeuilles |
| POST | `/wallets` | user | Maximum N portefeuilles par utilisateur |
| GET | `/wallets/{wallet}` | user | Policy `view` |
| PATCH | `/wallets/{wallet}` | user | Renommage uniquement |
| DELETE | `/wallets/{wallet}` | user | Clôture si solde = 0 (Policy `delete`) |
| GET | `/wallets/{wallet}/transactions` | user | Pagination par curseur, filtres date et direction |
| POST | `/transfers` | user | En-tête `Idempotency-Key` obligatoire |
| GET | `/transfers` | user | Transferts dont il est partie |
| GET | `/transfers/{transfer}` | user | Policy `view` |
| GET | `/limits` | user | Limites effectives et consommation du jour |
| GET | `/notifications` | user | Pagination |
| POST | `/notifications/{id}/read` | user | Propriétaire uniquement |
| POST | `/notifications/read-all` | user | |
| GET | `/dashboard/summary` | user | Solde total, flux sur 30 jours, top contreparties |
| GET | `/dashboard/timeseries` | user | Série par jour (paramètres validés) |
| GET | `/admin/audit-logs` | admin | Filtres, lecture seule |
| GET | `/admin/stats` | admin | Agrégats globaux anonymisés |
| PUT | `/admin/users/{user}/limits` | admin | Audit obligatoire |

**Pas de `PUT`/`DELETE` sur `transfers`, `ledger_entries` ni `audit_logs`.** Il n'y a aucune route qui modifie un solde directement.

**Policies Laravel (anti-IDOR)**
- `WalletPolicy` : `view`, `update` et `delete` exigent `wallet.user_id === user.id`. Pas de `before()` qui donne un accès global à l'admin sur les portefeuilles.
- `TransferPolicy::view` : l'utilisateur est propriétaire du portefeuille source ou destination. L'accès à la destination ne révèle que les champs publics.
- `NotificationPolicy` : propriétaire uniquement.
- `AuditLogPolicy` et gate `admin` pour les routes `/admin/*`.
- Défense en profondeur : les requêtes de liste sont **scopées** (`$user->wallets()`), jamais `Wallet::find($id)` suivi d'un test après coup. Les routes imbriquées vérifient l'appartenance.
- Réponse **404** (et non 403) pour une ressource d'autrui, afin de ne pas confirmer son existence. Cette convention est à appliquer partout.
- Le test de contrat vérifie que chaque route avec paramètre de modèle appelle une Policy ou un scope. Il peut parcourir `Route::getRoutes()` et échouer si une route n'est pas déclarée « vérifiée ».

## 6. Sécurité

**STRIDE condensé**

| Menace | Exemple | Contre-mesure |
|---|---|---|
| Spoofing | Vol de session, credential stuffing | Sanctum cookie `HttpOnly`/`Secure`/`SameSite`, throttle, hash Argon2id, régénération de session au login, verrouillage temporaire après N échecs |
| Tampering | Modification du montant, mass assignment | `FormRequest`, `$fillable` strict, `CHECK` SQL, ledger append-only, solde jamais accepté en entrée |
| Repudiation | « Je n'ai pas fait ce transfert » | Audit log chaîné, immuable, avec IP et acteur |
| Information disclosure | IDOR, énumération d'utilisateurs, fuite en erreur | Policies, UUID, 404 uniforme, `APP_DEBUG=false`, messages de login génériques, logs sans secret ni PII brute |
| Denial of service | Rafale de transferts, brute force | Rate limiting Redis, timeouts SQL (`statement_timeout`), pagination bornée |
| Elevation of privilege | User vers admin | Rôle absent des champs modifiables, gate admin, tests dédiés |

**Autres mesures**
- **Anti-injection** : Eloquent et Query Builder avec bindings uniquement. Toute requête brute est paramétrée, et `orderBy` dynamique passe par une liste blanche. Échappement Vue par défaut, interdiction de `v-html` sur des données utilisateur.
- **En-têtes** : CSP stricte, `X-Content-Type-Options`, `Referrer-Policy`, HSTS en prod, CORS limité à l'origine du front.
- **Secrets** : `.env` hors dépôt (`.gitignore`), `.env.example` sans valeur réelle, secrets Docker ou variables injectées en prod, `APP_KEY` généré à l'installation. Un scan de secrets (gitleaks) est prévu en CI.
- **Dépendances** : `composer audit` et `npm audit` dans le Makefile.
- **Rate limiting (exemples, à calibrer)**

| Route | Limite |
|---|---|
| `login` | 5/min par (IP + e-mail), 20/min par IP |
| `register` | 3/min par IP |
| `POST /transfers` | 10/min par utilisateur |
| API générale | 60/min par utilisateur |

- **Audit log immuable** : table append-only, triggers anti-`UPDATE`/`DELETE`, rôle SQL sans ces droits, chaînage `hash = SHA256(prev_hash || payload)`. La commande `audit:verify` recalcule la chaîne. Le chaînage impose un verrou court sur la dernière ligne (ou un advisory lock), à documenter. Événements journalisés : connexion (réussie ou échouée), déconnexion, changement de mot de passe, création et clôture de portefeuille, transfert, changement de limite, accès admin.
- **Logs applicatifs** : JSON structuré avec un `request_id` propagé, sans mot de passe, token ni numéro complet.

## 7. Frontend (Vue 3)

**Pages**
- `/login`, `/register`
- `/` : dashboard (solde total, graphiques flux entrant et sortant, derniers mouvements)
- `/wallets` et `/wallets/:id` : liste, création, détail avec historique paginé
- `/transfer` : formulaire (portefeuille source, bénéficiaire, montant, description) avec écran de confirmation
- `/history` : filtres et pagination par curseur
- `/notifications`
- `/profile` : profil, mot de passe, limites
- `/admin/audit` : visible pour le rôle admin uniquement (route guard, avec la vraie protection côté API)

**Gestion de l'authentification**
- Pas de token en `localStorage`. La SPA utilise le cookie de session Sanctum. Elle appelle d'abord `/sanctum/csrf-cookie`, puis envoie `X-XSRF-TOKEN` (Axios `withCredentials`).
- Un intercepteur gère les réponses 401 (redirection vers login, nettoyage du store) et 419 (renouvellement du CSRF).
- Les guards du routeur sont une aide d'UX. L'autorisation réelle est côté serveur.

**État**
- Pinia : `auth`, `wallets`, `notifications`. Les données serveur passent par une couche `api/` typée, avec cache simple. TanStack Query est optionnel.
- **Idempotence côté client** : l'`Idempotency-Key` est générée une fois à l'ouverture du formulaire de transfert (`crypto.randomUUID()`), conservée pour les retries, puis régénérée après un succès. Le bouton est désactivé pendant l'envoi.
- Les montants s'affichent via un utilitaire centimes vers texte (`Intl.NumberFormat`). Aucun calcul en flottant.
- Les notifications sont récupérées par polling (30 s) en MVP. Le temps réel (WebSocket) est hors périmètre.
- Graphiques : Chart.js ou ECharts (à choisir une seule fois, Phase 7).

## 8. Stratégie de tests

Tous les tests tournent via Docker : `make test` appelle `docker compose exec app php artisan test`. La base de test est séparée (`securebank_test`) avec `RefreshDatabase` ou `DatabaseTruncation`. Il n'y a pas de SQLite : les `CHECK`, triggers et `FOR UPDATE` doivent s'exécuter sur PostgreSQL.

**Unitaires** (`tests/Unit`)
- `Money` : arithmétique, refus du négatif, aucun float.
- `LimitService` : bornes exactes (montant égal à la limite, limite + 1, passage à minuit UTC).
- Calcul de hash de l'audit, normalisation de `request_hash`.

**Intégration** (`tests/Feature`)
- Inscription, connexion, déconnexion, verrouillage après échecs.
- CRUD portefeuilles, transfert nominal (soldes, deux écritures, audit, notification en queue).
- Cas limites : solde insuffisant, montant 0, négatif ou énorme (dépassement BIGINT), même portefeuille, devise différente, portefeuille gelé, destination inexistante.
- Rejeu d'idempotence (même clé, même charge utile : même réponse et un seul débit). Même clé avec une charge utile différente : erreur.
- Invariants : `ledger:reconcile` après un lot de transferts aléatoires, et somme globale des soldes constante.
- Triggers : `UPDATE`/`DELETE` sur `ledger_entries` et `audit_logs` échouent.

**Sécurité** (`tests/Security`)
- IDOR : pour chaque route avec identifiant, l'utilisateur B accédant à une ressource de A reçoit 404. Cela couvre les wallets, transfers, notifications et transactions.
- Mass assignment : `role`, `balance` et `user_id` envoyés dans les charges utiles sont ignorés.
- Un utilisateur non admin sur `/admin/*` reçoit 403.
- Injection : chaînes SQL dans les filtres et `sort` sont refusées par liste blanche, sans erreur 500.
- Throttle : la 6e tentative de login est refusée (429).
- Vérification de la configuration : `APP_DEBUG=false` en environnement prod, cookies sécurisés, en-têtes présents.
- Aucun secret en clair dans le dépôt (gitleaks).

**Concurrence** (`tests/Concurrency`)
`DB::transaction` dans un test `RefreshDatabase` est enveloppé et ne reproduit pas la vraie concurrence. Il faut donc des **vrais processus parallèles** et une base non transactionnelle (`DatabaseTruncation`).
- Méthode 1 (recommandée) : un test PHPUnit lance N processus (`proc_open` ou `Symfony\Process` sur `php artisan` ou un script de test) qui appellent `TransferService` simultanément, puis lit l'état final en base.
- Méthode 2 : un script `k6` ou `ab`/`hey` contre l'API réelle dans Docker (groupe `@group load`, hors CI rapide).
- Scénarios obligatoires :
  1. 20 transferts simultanés avec la **même clé d'idempotence** : exactement 1 transfert, 1 débit.
  2. 50 débits concurrents d'un portefeuille à 100 €, 30 € chacun : exactement 3 réussites, solde final 10 €, jamais négatif.
  3. A→B et B→A en rafale croisée (100 itérations) : aucun deadlock non résolu et somme conservée.
  4. Dépassement de la limite journalière par des requêtes parallèles : la limite n'est jamais dépassée.
- Un test « mutation » vérifie la valeur du test : retirer temporairement le `FOR UPDATE` doit faire échouer le scénario 2.

**Front** : tests Vitest sur le formatage des montants, le store `auth` et la génération d'une clé d'idempotence. Un test E2E Playwright est optionnel, en dernière phase.

**Non-régression** : toute correction de bug ajoute un test. La CI (ou `make ci`) lance lint (Pint, ESLint), analyse statique (Larastan niveau 6 ou plus), les tests et les audits.

## 9. Plan d'implémentation par phases

Règle commune : chaque phase se termine par `make test` au vert avant de démarrer la suivante. Une revue `security-reviewer` est prévue aux phases 3, 4 et 6.

**Phase 0 : Infra Docker et squelette**
- Responsable : developer (sonnet).
- Livrables : `docker-compose.yml`, Dockerfiles, nginx, `Makefile`, installation de Laravel dans `backend/` (via conteneur composer), squelette Vite, `.env.example`, `CLAUDE.md`, `.gitignore`.
- Validation : `docker compose up -d && curl -s localhost:8080/api/v1/health` renvoie 200, `make test` passe (test de santé), `docker compose ps` montre postgres et redis `healthy`.
- Dépendances : aucune.

**Phase 1 : Schéma de données**
- Responsables : database-engineer (ou developer) ; qa-engineer pour les tests de contraintes.
- Livrables : migrations (tables de la section 3), triggers d'immuabilité, `CHECK`, index, rôles SQL, factories, seeders des limites par défaut.
- Validation : `make migrate-fresh` sans erreur, `php artisan test --filter=Schema` (les `CHECK` et triggers refusent les violations).
- Dépendances : phase 0.

**Phase 2 : Authentification et profils**
- Responsable : developer (sonnet) ; qa-engineer en parallèle pour les tests.
- Livrables : Sanctum SPA, register, login, logout, `/me`, profil, mot de passe, throttle, audit des événements d'authentification (`AuditLogger` minimal).
- Validation : `php artisan test --filter=Auth`.
- Dépendances : phase 1.
- Note : `AuditLogger` est créé ici (interface stable). La phase 5 ne fait que l'enrichir.

**Phase 3 : Portefeuilles et Policies**
- Responsable : developer ; revue par security-reviewer.
- Livrables : `Money`, modèles, `WalletPolicy`, contrôleurs, `FormRequest`, `Resource`, limite de portefeuilles par utilisateur.
- Validation : `php artisan test --filter="Wallet|Idor"`.
- Dépendances : phase 2.

**Phase 4 : Moteur de transfert, ledger, limites, idempotence** (cœur critique)
- Responsables : developer (opus recommandé pour la conception de `TransferService`), qa-engineer pour la concurrence, security-reviewer pour la revue finale.
- Livrables : `TransferService`, `LimitService`, `LedgerService`, endpoints `/transfers` et `/limits`, `ledger:reconcile`.
- Validation : `php artisan test --testsuite=Concurrency` (les 4 scénarios de la section 8) et `php artisan ledger:reconcile` renvoie 0.
- Dépendances : phase 3.

**Phase 5 : Audit log immuable, notifications, historique**
- Responsable : developer ; qa-engineer.
- Livrables : chaînage de hash, `audit:verify`, routes admin de lecture, notifications (queue, `afterCommit`), historique paginé par curseur.
- Validation : `php artisan test --filter="Audit|Notification|History"` et `php artisan audit:verify` renvoie 0.
- Dépendances : phase 4.

**Phase 6 : Durcissement sécurité**
- Responsable : security-reviewer (rapport), puis developer (corrections).
- Livrables : rapport de revue (OWASP Top 10, API Top 10), CSP et en-têtes, politique des secrets, `composer audit`, gitleaks, tests de la section 8 « Sécurité ».
- Validation : `php artisan test --testsuite=Security` au vert, aucun point critique ou élevé ouvert dans le rapport.
- Dépendances : phases 4 et 5.

**Phase 7 : Frontend et dashboard analytique**
- Responsable : developer (sonnet), qa-engineer (Vitest).
- Livrables : pages de la section 7, endpoints `/dashboard/*`, table `analytics_daily` et job du scheduler, cache Redis.
- Validation : `docker compose run frontend npm test && npm run build`, et un parcours manuel scripté (register, création de 2 portefeuilles, transfert, dashboard à jour).
- Dépendances : API stable des phases 2 à 5.

**Phase 8 (optionnelle) : performance**
- Responsable : performance-auditor.
- Livrables : `EXPLAIN ANALYZE` sur l'historique et le dashboard, test de charge k6, réglages d'index.
- Validation : seuils chiffrés (par exemple p95 < 200 ms à 50 req/s sur `GET /wallets/{id}/transactions` avec 100 000 lignes).
- Dépendances : phase 7.

**Tâches réellement parallélisables (fichiers disjoints)**

| En parallèle | Pourquoi c'est sûr | Réserve |
|---|---|---|
| Phase 0 : Docker/nginx (`docker/`, compose) et squelette Vite (`frontend/`) | Répertoires distincts | Le `Makefile` et `CLAUDE.md` sont à confier à un seul agent |
| Phase 1 : migrations (`backend/database/`) et squelette de la couche API TypeScript (`frontend/src/api`) à partir d'un contrat OpenAPI figé | Pas de fichier commun | Le contrat doit être validé d'abord par l'architect |
| Phases 2, 3, 4 : tests QA (`backend/tests/`) écrits en parallèle du code développeur (`backend/app/`) | Répertoires disjoints | Le QA code contre le contrat d'API, donc l'interface doit être figée |
| Phase 5 : notifications (`Listeners`, `Notifications`) et audit (`AuditLogger`, commande `audit:verify`) | Fichiers différents | `routes/api.php` et `AppServiceProvider` sont des points de collision : un seul agent à la fois |
| Phase 7 : pages front (`frontend/src/views`) et endpoints `/dashboard` (`backend`) | Back et front séparés | Dépend du contrat figé |
| Phase 6 : revue sécurité (lecture seule) pendant le développement de la phase 7 | Aucun fichier modifié | Les corrections sont ensuite sérialisées |

**Ne pas paralléliser** : deux agents sur `routes/api.php`, `composer.json`, `package.json`, `docker-compose.yml`, `.env.example`, ou les migrations d'une même table. Le moteur de transfert (phase 4) est séquentiel.
Une convention utile : un agent par répertoire propriétaire. Les migrations sont nommées avec un horodatage attribué par l'architect afin d'éviter les conflits d'ordre.

## 10. Répartition des agents et modèles

| Type de tâche | Agent | Modèle |
|---|---|---|
| Conception, arbitrages, contrats d'API | architect | opus (rare, ciblé) |
| Moteur de transfert, concurrence, ledger | developer | opus pour la conception, puis sonnet |
| CRUD, contrôleurs, front, Docker, migrations simples | developer | sonnet |
| Revue de sécurité, modélisation de menaces | security-reviewer | opus |
| Rédaction de tests, scénarios de concurrence | qa-engineer | sonnet |
| Schéma SQL, triggers, index, rôles SQL | database-engineer | sonnet (opus si revue de verrouillage) |
| EXPLAIN, charge, profilage | performance-auditor | sonnet |
| Recherche de fichiers, lecture de logs, formatage, renommages, README | tâche légère | haiku |

**Règles d'économie de tokens**
1. Donner à chaque agent un brief autonome : objectif, fichiers autorisés, commande de validation, et renvoi vers la section concernée de `docs/ARCHITECTURE.md` (ne pas le recopier).
2. Un agent, un répertoire propriétaire. Les agents lecture seule reçoivent une liste de fichiers, pas « tout le dépôt ».
3. Garder `CLAUDE.md` court (commandes, conventions, interdits) : il est relu à chaque session.
4. Lire par plages (`offset`/`limit`) et utiliser Grep avant Read. Ne pas relire un fichier juste édité.
5. Sortie des commandes bornée (`--filter`, `| tail -30`), jamais le journal Docker complet.
6. Opus uniquement pour : TransferService, revue de sécurité, arbitrage d'architecture. Haiku pour les tâches mécaniques.
7. Rapports d'agents courts : résultat, fichiers modifiés (`chemin:ligne`), commande de validation et son résultat, points ouverts.
8. Corriger les causes (un test qui échoue) avant de lancer une revue coûteuse. La revue de sécurité se fait sur un diff, pas sur le dépôt entier.
9. Commits petits par phase, pour que les agents puissent relire `git diff` plutôt que des fichiers entiers.

## 11. Risques techniques et mitigations

| Risque | Mitigation |
|---|---|
| Incompatibilité PHP 7.4 local vs Laravel récent | Tout est exécuté dans Docker. Interdire `composer` et `php` locaux dans `CLAUDE.md` (alias Makefile). |
| Version de Laravel ou PHP non validée | Vérifier en Phase 0 (`composer create-project` dans le conteneur) et épingler les versions dans `composer.lock`. |
| Deadlocks sur transferts croisés | Ordre de verrouillage par `id`, retry limité, test de la boucle A→B / B→A. |
| Double transfert (rejeu réseau ou clic multiple) | UNIQUE (`initiator`, `key`) et `request_hash`, clé générée côté front, tests concurrents. |
| Solde négatif ou dérive solde/ledger | `CHECK`, `ledger:reconcile`, trigger d'immuabilité. |
| Tests de concurrence faux positifs (transaction de test englobante) | Utiliser `DatabaseTruncation`, de vrais processus, et un test de mutation. |
| Redis traité comme source de vérité | Règle écrite, tests avec Redis arrêté (les transferts restent corrects). |
| Chaînage d'audit : point de contention et corruption si deux écritures simultanées | Advisory lock ou verrou court sur la dernière ligne, `audit:verify` en test. |
| Fuite IDOR par oubli de Policy | Scopes systématiques, 404 uniforme, test qui parcourt toutes les routes. |
| Conflits entre agents parallèles | Un agent par répertoire, fichiers partagés sérialisés, contrat OpenAPI figé. |
| Dépassement d'entier (BIGINT) ou montants géants | Validation d'un maximum métier (par exemple 10^9 centimes) et test dédié. |
| Cookies SPA et CORS mal configurés en dev (domaines différents) | Tout passe par nginx sur un même hôte. Configurer `SANCTUM_STATEFUL_DOMAINS` et `SESSION_DOMAIN`. |
| Coût en tokens qui dérive | Règles de la section 10, phases courtes avec validation chiffrée. |
| Confusion « fictif » vs réel | Bannière « Argent fictif » dans l'UI, aucune intégration de paiement réelle. |

## 12. Questions ouvertes pour l'utilisateur

1. Versions : acceptez-vous Laravel 12 avec PHP 8.3 et PostgreSQL 16 (à vérifier en Phase 0), ou une version précise est-elle souhaitée ?
2. Authentification : valider Sanctum en mode SPA (cookie). Un client mobile ou tiers par token est-il prévu un jour ?
3. Devises : EUR fictif unique, ou multi-devises avec taux de change fictifs ?
4. Limites par défaut : valeurs souhaitées (par transfert, par jour, nombre par jour) et fuseau horaire de la journée (UTC proposé).
5. Bénéficiaire : désignation par identifiant de portefeuille, par e-mail, ou par carnet de bénéficiaires ?
6. Rôle admin : faut-il une interface d'administration (limites, gel de compte) ou seulement la lecture de l'audit ?
7. Vérification d'e-mail, 2FA (TOTP) et réinitialisation de mot de passe : dans le périmètre MVP, ou en extension ?
8. Fonds initiaux : un crédit fictif à l'inscription est-il accepté (écriture ledger depuis un compte système « banque »), ou un mécanisme de dépôt fictif ?
9. Notifications : base de données et e-mail (Mailpit) suffisent-ils, ou faut-il du temps réel ?
10. Création de `database-engineer` et `performance-auditor` : à faire dès la Phase 1, ou uniquement si le besoin se confirme ?
11. CI : un pipeline GitHub Actions est-il souhaité, ou seulement le `Makefile` local ?
12. Exigences de conformité d'entraînement (RGPD fictif : export et suppression de compte) à inclure ou non ?

