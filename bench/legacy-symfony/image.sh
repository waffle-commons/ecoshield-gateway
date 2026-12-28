#!/usr/bin/env bash
# =============================================================================
# bench/legacy-symfony/image.sh — l'image du monolithe, depuis le code commité.
#
# Le pendant de bin/export-image.sh pour l'autre moitié de la pile d'endurance
# (bench/soak/) : le générateur construit les deux images, puis les envoie à la
# machine mesurée. Rien n'y est donc installé, et les deux camps tournent sur des
# images dont on connaît le commit.
#
#   1. extrait le monolithe et son pool PHP-FPM du dernier commit : un changement
#      qui n'est pas commité n'entre pas dans l'image ;
#   2. y installe les dépendances depuis composer.lock (bootstrap.sh) ;
#   3. construit l'image, le commit en étiquette, et écrit son identifiant dans
#      <dossier>/image.txt.
#
# <dossier> ne doit pas exister.
#
#   bench/legacy-symfony/image.sh <nouveau dossier> [étiquette]
# =============================================================================
set -euo pipefail

GATEWAY="$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
OUT="${1:?usage : bench/legacy-symfony/image.sh <nouveau dossier> [étiquette]}"
TAG="${2:-ecoshield-legacy:prod}"

sha="$(git -C "$GATEWAY" rev-parse HEAD)"
if [ -n "$(git -C "$GATEWAY" status --porcelain --untracked-files=no -- bench/legacy-symfony legacy/php-fpm)" ]; then
  echo "attention : des fichiers modifiés ne sont pas commités, l'image ne les portera pas" >&2
fi

mkdir "$OUT"
OUT="$(cd -P -- "$OUT" && pwd)"
git -C "$GATEWAY" archive "$sha" -- bench/legacy-symfony legacy/php-fpm/www.conf | tar -x -C "$OUT"

"$OUT/bench/legacy-symfony/bootstrap.sh"
docker build -f "$OUT/bench/legacy-symfony/Dockerfile" \
  --label "org.opencontainers.image.revision=$sha" -t "$TAG" "$OUT"
docker image inspect -f '{{.Id}}' "$TAG" > "$OUT/image.txt"
echo "image : $TAG ($(cat "$OUT/image.txt")), depuis $sha"
