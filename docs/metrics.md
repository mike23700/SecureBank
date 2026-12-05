# Journal de mesures (épreuve 5 : optimisation)

But : comparer les organisations d'agents par coût (tokens), durée et résultat. Une ligne par passage d'agent.
Les tokens sont ceux du sous-agent seul (hors agent principal), tels que rapportés à la fin de chaque tâche.

| Phase | Agent (modèle) | Tâche | Tokens | Durée | Outils | Résultat |
|---|---|---|---|---|---|---|
| Conception | architect (sonnet) | Architecture complète, sans code | 21 k | 1 min 46 | 0 | Plan en 12 sections, 12 questions ouvertes |
| 0 | developer (sonnet) | Infra Docker + squelettes | n/m | > 40 min | n/m | Interrompu (erreur API, puis arrêté) : build Alpine/LLVM trop lent ; finalisé par l'orchestrateur + l'humain |
| 0 | qa-engineer (sonnet) | Contrôle indépendant | 53 k | 1 min 39 | 10 | ❌ 2 bugs réels (tests sur la base de dev, stack traces) |
| 0 | qa-engineer (sonnet) | Recontrôle cycle 1 | +3 k (reprise) | 40 s | 11 | ✅ |
| 1 | developer en rôle database-engineer (sonnet) | Schéma, triggers, rôles, seeders | 78 k | 4 min 38 | 11 | 25 tests verts |
| 1 | security-reviewer (opus) | Audit du schéma et des modèles | 59 k | 3 min 36 | 36 | 7 findings (1 élevé : app en superuser, 3 moyens, 3 faibles) |
| 1 | qa-engineer (sonnet) | Contrôle par mutation des contraintes | 66 k | 8 min 37 | 10 | ⚠️ 2 contraintes non couvertes par les tests, +13 tests ; recoupe 3 findings sécurité |
| 1 | database-engineer (sonnet) | Corrections S1-S7, cycle 1 | 172 k | 12 min 57 | 36 | 62 tests verts ; reset de la base de dev refusé par les permissions (non contourné) |
| 1 | qa-engineer (sonnet) | Recontrôle cycle 1 (reprise) | +15 k | 43 s | 4 | ✅ mutations sur 3 nouvelles protections |
| 1 | security-reviewer (opus) | Recontrôle cycle 1 (reprise) | +34 k | 2 min 10 | 20 | ⚠️ 5/7 corrigés, 2 partiels, 4 nouveaux problèmes (dont compte migrateur exposé au runtime) |
| 1 | database-engineer (sonnet) | Corrections cycle 2 (reprise) : N1-N4, S3 | +57 k (229 k cumulés) | 28 min | 56 | 71 tests verts, 10 mutations rouges |
| 1 | security-reviewer (opus) | Recontrôle cycle 2 (reprise) | +23 k | 1 min 31 | 9 | ✅ Phase 1 clôturable ; N5 corrigé par l'orchestrateur, N6-N7 reportés |
| 1 | qa-engineer (sonnet) | Recontrôle cycle 2 (reprise) | +14 k | 4 min 24 | 5 | ✅ |
| **1** | **Total Phase 1** | | **≈ 560 k** | | | Dév. 78 k (14 %) · contrôle 280 k · correction 229 k |
| 2 | database-engineer (sonnet) | N7 : protection des wallets système (000015) | 60 k | n/m | n/m | 4 tests verts ; a fait un rollback de 000016 sur la base de test pendant que le developer travaillait |
| 2 | developer (sonnet) | API d'authentification (Sanctum SPA, verrouillage, audit) | 97 k | n/m | n/m | 104 tests verts |
| 2 | security-reviewer (opus) | Audit authentification | 59 k | n/m | n/m | 8 findings (1 élevé : le 423 révèle le bon mot de passe) |
| 2 | qa-engineer (sonnet) | Contrôle indépendant + mutations | 71 k | 12 min 06 | 21 | ⚠️ oracle temporel mesuré (0,48 s contre 0,26 s) ; +3 tests ; recoupe le finding A2 de la sécurité |

n/m = non mesuré.

## Enseignements
- Le contrôle indépendant a trouvé un bug que l'orchestrateur avait déclaré corrigé (isolation des tests) : il rentabilise son coût dès la Phase 0.
- Reprendre un agent existant (`SendMessage`) pour un recontrôle coûte une fraction d'un nouvel agent.
- Les longues opérations réseau/compilation (build Docker) sont mieux confiées à l'humain ou au premier plan qu'à un agent en arrière-plan.
- Corriger coûte plus cher que construire : les corrections de sécurité de la Phase 1 (172 k) ont dépassé le développement initial (78 k). Un brief initial plus exigeant (compte non superuser, TRUNCATE, append-only) aurait évité un cycle.
- Les nouveaux types d'agents ne sont chargés qu'au démarrage de la session : les créer avant de lancer la session, dans le dossier où elle tourne.
- Deux agents en parallèle sur la même base de test se marchent dessus (Phase 2 : un rollback de l'un a supprimé la migration de l'autre). Parallélisme sûr = fichiers disjoints **et** ressources disjointes (base, ports, conteneurs).
- QA et sécurité, sans se concerter, ont trouvé le même oracle temporel : quand deux contrôles indépendants convergent, le constat est solide ; quand ils divergent, chacun couvre un angle mort de l'autre.
