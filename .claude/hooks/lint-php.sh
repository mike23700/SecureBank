#!/usr/bin/env bash
# Hook PostToolUse : après Write/Edit d'un fichier PHP du backend, vérifie le
# formatage avec Laravel Pint dans le conteneur "app".
# Silencieux (exit 0) si le fichier n'est pas concerné ou si le conteneur n'est
# pas démarré : le hook ne doit jamais bloquer le travail pour une raison
# d'environnement. Exit 2 = Claude reçoit le message et doit corriger.
set -u
input=$(cat)
file=$(printf '%s' "$input" | jq -r '.tool_input.file_path // empty' 2>/dev/null)

case "$file" in
  */backend/*.php) ;;
  *) exit 0 ;;
esac
case "$file" in
  */backend/vendor/*) exit 0 ;;
esac

root="${CLAUDE_PROJECT_DIR:-$(cd "$(dirname "$0")/../.." && pwd)}"
cd "$root" || exit 0

# Conteneur app démarré et Pint installé ?
docker compose ps --status running --services 2>/dev/null | grep -qx app || exit 0
docker compose exec -T app test -x vendor/bin/pint 2>/dev/null || exit 0

rel="${file#*/backend/}"
if ! out=$(docker compose exec -T app vendor/bin/pint --test "$rel" 2>&1); then
  echo "Pint : $rel n'est pas conforme au style du projet. Lance 'docker compose exec app vendor/bin/pint $rel' puis vérifie le diff." >&2
  printf '%s\n' "$out" | tail -15 >&2
  exit 2
fi
exit 0
