# Brief Phase 3 : portefeuilles, dépôts fictifs et Policies

**Agent responsable** : `developer` · **En parallèle** : `qa-engineer` écrit les tests IDOR à partir du contrat ci-dessous · **Revue** : `security-reviewer` (diff de la phase).
**Prérequis** : Phase 2 validée (authentification Sanctum, `AuditLogger` minimal).

## À lire
- `docs/ARCHITECTURE.md` : section 0 (multi-devises, **dépôt fictif**), sections 4 et 5 (API, Policies anti-IDOR).
- Skill `laravel-transfers` (obligatoire : un dépôt est un mouvement d'argent).

## Contrat d'API
| Méthode | Route | Succès | Erreurs |
|---|---|---|---|
| GET | `/api/v1/wallets` | 200, **uniquement** ses portefeuilles (soldes en unités mineures + devise + `minor_unit`) | 401 |
| POST | `/api/v1/wallets` | 201 `{name, currency}` | 422 (devise inactive, nom en double, maximum 10 portefeuilles) |
| GET | `/api/v1/wallets/{wallet}` | 200 | **404** si le portefeuille appartient à un autre (jamais 403) |
| PATCH | `/api/v1/wallets/{wallet}` | 200, renommage seul | 404 ; `currency`, `balance`, `user_id`, `is_system` ignorés |
| DELETE | `/api/v1/wallets/{wallet}` | 204, clôture (`status=closed`) si solde = 0 | 404 ; 409 si solde ≠ 0 |
| POST | `/api/v1/wallets/{wallet}/deposits` | 201 `{transfer}` ; en-tête `Idempotency-Key` obligatoire | 404 ; 422 (montant ≤ 0, > plafond) ; 409 (même clé, payload différent) ; 429 (5 dépôts/jour) |
| GET | `/api/v1/currencies` | 200, devises actives | |

## Exigences
- `WalletPolicy` + requêtes **scopées** (`$request->user()->wallets()->findOrFail()`), jamais `Wallet::find()` puis vérification.
- Portefeuilles système (`is_system`) : jamais renvoyés, jamais adressables par l'API.
- `DepositService` : applique **toutes** les étapes du Skill `laravel-transfers` (transaction, verrous ordonnés sur portefeuille banque + utilisateur, idempotence, ledger double entrée, audit `wallet.deposit`, notification après commit). Plafonds : 1 000 unités majeures par dépôt, 5 dépôts/jour (trancher où compter : `daily_usage` ou comptage SQL, et le justifier).
- `Money` value object (unités mineures + devise, aucun float), utilisé dans les `Resource` pour l'affichage.
- Audit : `wallet.created`, `wallet.renamed`, `wallet.closed`, `wallet.deposit`.

## Validation (preuves exigées)
- `php artisan test --filter="Wallet|Deposit|Idor"` vert, couvrant : IDOR sur **chaque** route avec `{wallet}` (utilisateur B → 404) ; mass assignment ignoré ; clôture refusée si solde ≠ 0 ; rejeu de la même `Idempotency-Key` → un seul crédit ; même clé + autre montant → 409 ; 6e dépôt du jour → 429 ; `ledger:reconcile` (ou requête équivalente) : somme des écritures = soldes.
- Test de concurrence (vrais processus ; nettoyage via `truncateAllTables()` de `tests/Concerns/TruncatesAppendOnlyTables.php`, **pas** le trait `DatabaseTruncation` de Laravel) : 20 dépôts simultanés avec la même clé → exactement 1 crédit.
- `make test` et `make lint` verts.

## Reporté de la revue sécurité Phase 1 (à traiter avant le service de change, au plus tard en Phase 4)
- **N6** : dans `securebank_check_transfer_rules`, relire le taux en vigueur (`valid_from <= now()`, le plus récent), exiger `NEW.exchange_rate` = ce taux, et `destination_amount = floor(source_amount × rate × 10^(minor_B − minor_A))`. Sans cela, un bug du service de change crée de la monnaie (le portefeuille `exchange` B peut être négatif sans plafond).
