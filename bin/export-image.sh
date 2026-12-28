#!/usr/bin/env bash
# =============================================================================
# bin/export-image.sh — l'image de production de la passerelle sur une version
# NON publiée de waffle-commons. Réservé aux mainteneurs (CONTRIBUTING.md).
#
# Une mesure publiée vient toujours d'une image de production. Entre deux
# publications du framework, celle-ci se construit sur un export propre du
# monorepo qui héberge ce dépôt : les commits qu'il enregistre, et rien de
# l'arbre de travail. L'étage `builder-export` du docker/Dockerfile prend alors
# les paquets waffle-commons dans l'export, et le reste suit composer.lock.
#
#   1. exporte les paquets waffle-commons que le composer.json enregistré exige,
#      et la passerelle, à son dernier commit ;
#   2. construit l'image, les deux commits en étiquettes ;
#   3. refuse l'image si elle porte un fichier interdit, et consigne son
#      identifiant et ses digests dans <dossier>/image-check.json.
#
# <dossier> ne doit pas exister, et vit hors du monorepo. Il garde les manifestes
# de l'export, à conserver avec les résultats d'une mesure. Commiter d'abord : un
# changement qui ne l'est pas n'entre pas dans l'image.
#
#   bin/export-image.sh <nouveau dossier> [étiquette]
# =============================================================================
set -euo pipefail

GATEWAY="$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
UMBRELLA="${WAFFLE_UMBRELLA:-$(cd -P -- "$GATEWAY/../.." && pwd)}"
OUT="${1:?usage : bin/export-image.sh <nouveau dossier> [étiquette]}"
TAG="${2:-ecoshield-gateway:prod-export}"
TOOL="$UMBRELLA/bench/scripts/clean-export.py"

if [ -n "$(git -C "$GATEWAY" status --porcelain --untracked-files=no)" ]; then
  echo "attention : des fichiers modifiés ne sont pas commités, l'image ne les portera pas" >&2
fi

names="$(git -C "$GATEWAY" show HEAD:composer.json | python3 -I -c '
import json, sys
print(" ".join(sorted(n.split("/", 1)[1] for n in json.load(sys.stdin)["require"] if n.startswith("waffle-commons/"))))
')"
packages=()
for name in $names; do
  packages+=(--only "$name")
done

mkdir "$OUT"
OUT="$(cd -P -- "$OUT" && pwd)"
"$TOOL" export --out "$OUT/umbrella" "${packages[@]}" \
  --gateway "$GATEWAY" --gateway-commit HEAD --gateway-out "$OUT/gateway"

sha() {
  python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1]))[sys.argv[2]]["sha"])' \
    "$OUT/gateway/EXPORT-MANIFEST.json" "$1"
}
umbrella_sha="$(sha umbrella)"
gateway_sha="$(sha gateway)"

docker build -f "$OUT/gateway/docker/Dockerfile" --target prod \
  --build-arg APP_BUILDER=builder-export --build-context framework="$OUT/umbrella" \
  --label "io.waffle-commons.umbrella=$umbrella_sha" --label "org.opencontainers.image.revision=$gateway_sha" \
  -t "$TAG" "$OUT/gateway"
"$TOOL" check-image "$TAG" --record "$OUT/image-check.json"
