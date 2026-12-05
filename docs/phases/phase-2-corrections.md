# Phase 2 : corrections (cycle 1/3)

Sources : audit `security-reviewer` (8 findings) + contrôle `qa-engineer` (section QA ajoutée à réception) + constat de l'orchestrateur (UI).
Agent : `developer`, périmètre `backend/` et `docker/nginx/`. Chaque correction : un test qui échoue sans elle (preuve par mutation).

## À corriger dans cette phase

### A1 (élevée) : le 423 révèle que le mot de passe est juste
`AuthController.php:80-93, :105-106`. Pendant le verrouillage, ne pas évaluer le vrai mot de passe : `Hash::check` sur le hash factice (temps comparable), réponse **identique** aux identifiants faux (422 générique, ex. « Identifiants invalides ou compte temporairement verrouillé. »). Mettre à jour le contrat du brief Phase 2 (le 423 disparaît) et les tests.

### A2 (moyenne) : oracle temporel sur e-mail inconnu
`AuthController.php:80, :151-156` : `dummyHash()` recalcule un hash Argon2 à chaque requête (variable `static` remise à zéro par PHP-FPM) → 2 Argon2 pour un e-mail inconnu contre 1. Hash factice constant (paramètres identiques à `config/hashing.php`). Test : `Hash::make` n'est pas appelé pour un e-mail inconnu ; mesure des médianes (connu vs inconnu) dans le rapport.

### A3 (moyenne) : verrouillage d'un compte tiers / débordement du compteur
`AuthController.php:130-145`, migration 000016. Ne plus incrémenter pendant le verrouillage (ou plafonner `LEAST(n+1, 32767)`) ; documenter le compromis DoS du verrouillage (choix : garder 10 échecs / 15 min, ou backoff progressif — argumenter).

### A5 (faible, exigée par ARCHITECTURE §6) : en-têtes et cookie Secure
`docker/nginx/default.conf` : `Content-Security-Policy` stricte (`default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'`), `Permissions-Policy`. **Vérifier que le frontend fonctionne toujours** (polices auto-hébergées, styles Vite) : capture agent-browser + console sans erreur CSP.
`config/session.php` : `secure` à `true` par défaut en production.

### A8 (faible) : login/inscription sans session → effets écrits puis 500
`AuthController.php:59-60, :100, :112-113` : `abort_unless($request->hasSession(), 400)` avant tout effet ; test.

### A9 (constat UI) : inscription lente (plusieurs secondes)
Mesurer la part de `uncompromised()` (appel réseau HIBP) et d'Argon2 ; si l'appel réseau domine, timeout court et comportement documenté (échec ouvert déjà par défaut).

## Reporté (documenté dans docs/database-security.md ou les briefs concernés)
- A4 : statut `locked` sur sessions ouvertes → avec la fonctionnalité admin (middleware `EnsureUserIsActive`).
- A6 : `TrustProxies` → au déploiement (liste exacte, jamais `*`).
- A7 : chaîne d'audit en HMAC avec clé dédiée `AUDIT_HMAC_KEY`, clé HKDF pour `email_hmac`, mesure de contention du verrou → Phase 5.

## QA (rapport reçu : validé avec réserves, 107 tests verts dont 3 ajoutés par le QA dans `AuditFlowIntegrityTest.php`, à conserver)
- B1 = A2, confirmé par la mesure : médiane e-mail inconnu 0,483 s contre 0,257 s pour un mauvais mot de passe sur compte existant (10 essais, via nginx). Après correction, refaire la même mesure et l'écrire dans le rapport.
- Q2 (faible) : les messages de validation sont en anglais, ceux des identifiants en français. Passer les messages en français (`lang/fr`, `APP_LOCALE=fr` par défaut dans la config ; ne pas toucher à `.env`).
- Q3 (test manquant) : l'invalidation des **autres** sessions après un changement de mot de passe n'est pas testée. Écrire le test ; si le comportement est absent, l'implémenter (`Auth::logoutOtherDevices` ou rotation du hash de session).
- Noté, pas d'action : le register d'un e-mail déjà pris reste observable (422 contre 201), assumé hors MVP. Rafale de 429 sur le register non reproduite.

## Validation
`make test`, `make lint`, `make check-runtime-env` verts ; curl du parcours CSRF + login via nginx ; capture du frontend sous CSP.
