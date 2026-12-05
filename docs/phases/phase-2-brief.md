# Brief Phase 2 : authentification et profils

**Agent responsable** : `developer` · **En parallèle** : `qa-engineer` écrit les tests dans `backend/tests/` à partir du contrat ci-dessous (pas du code) · **Revue** : `security-reviewer` (Opus) sur le diff de la phase.
**Prérequis** : Phase 1 validée (schéma `users` / `profiles` en place, `make test` vert).

## À lire
- `docs/ARCHITECTURE.md` : section 0 (2FA, vérification e-mail, reset mot de passe **hors MVP**), sections 1 (Sanctum SPA), 5 (endpoints auth / me) et 6 (sécurité).

## Contrat d'API (figé avant de coder)
| Méthode | Route | Succès | Erreurs |
|---|---|---|---|
| GET | `/sanctum/csrf-cookie` | 204 + cookie `XSRF-TOKEN` | |
| POST | `/api/v1/auth/register` | 201 `{user}` + session ouverte | 422 validation |
| POST | `/api/v1/auth/login` | 200 `{user}` | 422 message **générique** unique (« Identifiants invalides ou compte temporairement verrouillé. »), y compris compte verrouillé avec le bon mot de passe (**plus de 423**), 429 throttle, 400 si la requête n'a pas de session (origine hors front) |
| POST | `/api/v1/auth/logout` | 204 | 401 |
| GET | `/api/v1/me` | 200 `{user, profile}` | 401 |
| PUT | `/api/v1/me/profile` | 200 | 422 ; champs hors liste blanche **ignorés** |
| PUT | `/api/v1/me/password` | 204 | 422 si mot de passe actuel faux |

## Exigences
- Sanctum **mode SPA** (cookie de session `HttpOnly`, `SameSite=Lax`, CSRF). `SANCTUM_STATEFUL_DOMAINS=localhost:8080`, `SESSION_DOMAIN` cohérent.
- **CORS** : remplacer le `*` par défaut (`config/cors.php`) par l'origine du front uniquement, `supports_credentials=true` (point remonté par le QA en Phase 0).
- Mots de passe : `Password::min(12)->letters()->mixedCase()->numbers()->uncompromised()` (si l'appel réseau `uncompromised` est indisponible en test, le désactiver en env testing seulement, et le dire).
- Hash Argon2id (`config/hashing.php`).
- Régénération de la session au login, invalidation au logout et au changement de mot de passe.
- Throttle : login 5/min par (IP + e-mail) et 20/min par IP ; register 3/min par IP ; 429 au-delà.
- Verrouillage temporaire après 10 échecs (statut `locked` + délai), audité. Pendant le verrouillage : le vrai mot de passe n'est pas évalué (hash factice constant), la réponse est identique à des identifiants faux, le compteur n'est pas incrémenté et `locked_until` n'est pas prolongé ; compteur plafonné à 32767 (SMALLINT).
  - Compromis DoS (un tiers peut verrouiller un compte en 10 échecs) : on garde 10 échecs / 15 min fixes. Le throttle (5/min par IP+e-mail, 20/min par IP) limite le rythme, le verrou ne se prolonge pas (pas de verrouillage permanent par un tiers), et un backoff progressif ou un déverrouillage par e-mail alourdirait le MVP sans e-mail transactionnel. À revoir en Phase 5 avec les alertes d'audit.
- `uncompromised()` (HIBP) : timeout 2 s (`services.pwned_passwords.timeout`, env `PWNED_TIMEOUT`), échec ouvert si l'API est lente ou injoignable.
- `AuditLogger` minimal (interface stable, enrichie en Phase 5) : `auth.registered`, `auth.login_succeeded`, `auth.login_failed` (sans le mot de passe ; e-mail haché ou masqué), `auth.logout`, `auth.password_changed`.
- `$fillable` : jamais `role`, `status`, `balance`. `role` absent de toute réponse publique sauf `/me`.
- Messages d'erreur identiques que l'e-mail existe ou non (anti-énumération), à l'inscription comme à la connexion.

## Préalables (reportés de la revue sécurité Phase 1, à faire en premier, par `database-engineer`)
- **N7** : trigger `BEFORE DELETE ON wallets WHEN (OLD.is_system)` → exception ; vérifier aussi que les portefeuilles `exchange` sont `active` lors d'une conversion. Test + mutation.

## Contraintes héritées de la Phase 1
- L'application se connecte avec `securebank_app_login` (ni superuser, ni propriétaire) : aucune migration ni DDL à l'exécution ; toute nouvelle table passe par une migration exécutée avec le compte migrateur (`make migrate`).
- Les tests métier tournent avec le compte applicatif ; seuls les tests de schéma utilisent `RunsAsSchemaOwner`.
- `transfers`, `ledger_entries`, `audit_logs`, `exchange_rates` sont append-only : l'`AuditLogger` ne fait que des INSERT et doit respecter le chaînage (`prev_hash` unique, genèse unique) sous verrou (advisory lock) pour éviter les fourches.
- Les e-mails sont normalisés en minuscules **avant** insertion et recherche (le CHECK `email = lower(email)` renverrait sinon une erreur 500).

## Hors périmètre
Portefeuilles, transferts, frontend (sauf si demandé), 2FA, reset mot de passe, vérification e-mail.

## Validation (preuves exigées : commande + sortie)
- `docker compose exec -T app php artisan test --filter=Auth` vert, couvrant au minimum : inscription nominale / e-mail déjà pris (réponse non énumérante) / mot de passe faible ; login OK / faux mot de passe / e-mail inconnu (même réponse) ; 6e tentative → 429 ; logout invalide la session ; `/me` sans session → 401 ; mass assignment de `role` ignoré ; changement de mot de passe exige l'ancien ; événements d'audit écrits.
- `make lint` vert ; `make test` complet vert (non-régression).
- `curl` : `/sanctum/csrf-cookie` puis login avec `X-XSRF-TOKEN` → 200 via nginx (localhost:8080).

## Rapport attendu (court)
Fichiers créés/modifiés, écarts au contrat et pourquoi, commandes et résultats réels, points ouverts.
