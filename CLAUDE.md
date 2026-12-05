# SecureBank — instructions pour Claude Code

Plateforme bancaire **fictive** (aucun argent réel, aucune donnée réelle) servant de terrain d'entraînement à une équipe d'agents.
Architecture détaillée : `docs/ARCHITECTURE.md` (à lire avant toute implémentation, ne pas la recopier ici).

## Stack
Laravel (API, `backend/`) · PostgreSQL · Redis · Vue.js (`frontend/`) · Docker Compose · PHPUnit.
Le PHP local est trop ancien : **toute commande PHP/Composer/Artisan passe par Docker** (`docker compose exec app ...`).

## Commandes
- `make up` / `make down` : démarrer / arrêter (API sur http://localhost:8080/api/v1/health)
- `make test` : PHPUnit dans le conteneur, sur PostgreSQL `securebank_test`
- `make lint` : Pint (un hook le lance aussi après chaque édition PHP)
- `make migrate` : migrations ; `make sh` : shell dans le conteneur app
- Frontend : `cd frontend && npm test && npm run build` (Node 20 local)
- Ne lance pas de `docker build` en arrière-plan sans le surveiller : un agent arrêté peut laisser le build tourner.

## Rôle de l'agent principal : orchestrateur
1. `architect` analyse et planifie → l'utilisateur valide le plan.
2. `database-engineer` (schéma) puis `developer` (API / frontend) implémentent.
3. `qa-engineer` et `security-reviewer` contrôlent **indépendamment** : on leur donne le périmètre (fichiers, `git diff`), jamais le résumé du développeur comme preuve.
4. `performance-auditor` intervient en fin de phase, pas à chaque changement.
5. Problèmes trouvés → correction → recontrôle. **3 cycles maximum**, puis on demande à l'utilisateur.

## Règles
- Une phase à la fois (voir le plan dans `docs/ARCHITECTURE.md`). Pas de développement « tout d'un coup ».
- Jamais deux agents qui modifient les mêmes fichiers en même temps.
- Une tâche n'est terminée qu'avec des tests exécutés et leur résultat réel.
- Montants en centimes (`BIGINT`), transferts dans une transaction SQL avec verrous ordonnés et clé d'idempotence.
- Pas de secrets dans le code ni dans les commits ; `.env` n'est jamais lu par les agents.
- Rien n'est déployé, et aucun `git push` sans accord de l'utilisateur.
- Commits : pas de signature GPG et pas de ligne `Co-Authored-By`.

## Économie de tokens
- Petite correction → agent principal seul. Ne lance pas tous les agents à chaque demande.
- Rapports d'agents courts : problèmes concrets avec `fichier:ligne`, pas de copie de fichiers.
- `/compact` quand le contexte s'alourdit ; `/clear` entre deux phases indépendantes.
