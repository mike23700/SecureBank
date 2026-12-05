---
name: laravel-transfers
description: Règles obligatoires pour implémenter, tester ou relire tout code SecureBank qui modifie un solde (transfert, dépôt, change) : transaction, verrous ordonnés, idempotence, ledger, multi-devises, limites, audit. À utiliser dès qu'un code touche wallets.balance, transfers, ledger_entries ou daily_usage.
---

# Mouvements d'argent dans SecureBank

Référence complète : `docs/ARCHITECTURE.md` sections 0, 3 et 4. Ce Skill est la check-list à appliquer.

## Invariants (non négociables)
1. Montants en **unités mineures** (`BIGINT`) de la devise du portefeuille ; jamais de `float`. Le value object `Money` refuse d'additionner deux devises.
2. La base garantit l'intégrité : `CHECK (balance >= 0 OR is_system)`, `CHECK (amount > 0)`, UNIQUE (`initiator_user_id`, `idempotency_key`).
3. `ledger_entries` et `audit_logs` sont **append-only** (triggers anti-UPDATE/DELETE).
4. Pour chaque devise : somme des débits = somme des crédits. `php artisan ledger:reconcile` doit renvoyer 0.

## Algorithme d'un mouvement (transfert, dépôt, change)
1. `FormRequest` : montant entier > 0 et ≤ plafond métier, en-tête `Idempotency-Key` obligatoire.
2. Policy : le portefeuille source appartient à l'utilisateur (sauf dépôt : portefeuille système « banque »).
3. `DB::transaction(..., attempts: 3)` (retry sur deadlock).
4. Idempotence : `INSERT ... ON CONFLICT DO NOTHING` sur la clé, puis relecture. Même clé + même `request_hash` → renvoyer le résultat d'origine ; même clé + payload différent → 409/422.
5. Verrouiller **tous** les portefeuilles concernés en une requête : `->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()`. Jamais deux `lockForUpdate()` séparés dans un ordre dépendant de la requête.
6. Revérifier sous verrou : statut `active`, solde suffisant.
7. Change : lire le taux en vigueur **dans la transaction**, le figer sur `transfers`, arrondir **vers le bas**, passer par les portefeuilles système de change de chaque devise.
8. Limites : verrouiller `daily_usage` (`INSERT ... ON CONFLICT DO NOTHING` puis `FOR UPDATE`), comparer en devise de référence, incrémenter.
9. Écrire soldes + 2 écritures ledger par devise + ligne `transfers` + audit log, **dans la même transaction**.
10. Notifications dispatchées **après commit** (`afterCommit`).

## Anti-patterns à refuser en revue
- Lire le solde, calculer en PHP, puis `update(['balance' => $nouveau])` sans verrou.
- `Wallet::find($id)` puis vérifier le propriétaire après coup → utiliser `$user->wallets()->findOrFail($id)`.
- Idempotence ou limites stockées seulement dans Redis.
- Appel réseau, e-mail ou `sleep` à l'intérieur de la transaction.
- Réponse différente selon que l'e-mail du bénéficiaire existe ou non.

## Tests exigés pour toute modification
- Nominal, solde insuffisant, montant 0 / négatif / énorme, même portefeuille, portefeuille gelé.
- Rejeu de la même `Idempotency-Key` → un seul débit.
- Concurrence avec de **vrais processus** et `DatabaseTruncation` (pas `RefreshDatabase`) : 50 débits de 30 sur un solde de 100 → exactement 3 succès, solde final 10.
- A→B et B→A croisés en rafale → aucun deadlock non résolu, somme conservée.
- Change : montant converti exact selon la règle d'arrondi, taux figé même si le taux change ensuite.
