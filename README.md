# SecureBank

Mini-plateforme bancaire **fictive** (aucun argent réel) servant de terrain d'entraînement à une équipe d'agents Claude Code : orchestrateur, architect, database-engineer, developer, qa-engineer, security-reviewer, performance-auditor.

Stack prévue : Laravel · PostgreSQL · Redis · Vue.js · Docker Compose · PHPUnit.

## État
Phase de conception : aucune ligne de code applicatif pour l'instant.

- `docs/ARCHITECTURE.md` : architecture, modèle de données, stratégie de transfert, API, sécurité, tests et plan par phases.
- `docs/manuel/manuel-claude-code-equipe.pdf` : manuel pour configurer Claude Code en équipe d'agents supervisée (à donner à lire à votre propre Claude Code).
- `.claude/agents/` : les agents de l'équipe.
- `CLAUDE.md` : règles d'orchestration du projet.

## Les cinq épreuves
1. Compréhension : architecture sans code ✅ (`docs/ARCHITECTURE.md`)
2. Développement : authentification et transferts
3. Supervision : contrôle indépendant par QA et Security
4. Résistance : détection de bugs injectés volontairement
5. Optimisation : comparer tokens, durée et résultats
