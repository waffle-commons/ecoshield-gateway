#!/usr/bin/env bash
# bench/scripts/sample-memory.sh — relevé RSS d'un conteneur, une ligne par tick.
#
# Usage : sample-memory.sh <conteneur> [intervalle-secondes] > sortie.csv
#
# Colonnes : epoch,rss_bytes,limit_bytes
#
# C'est la vérité de l'EXPLOITANT : ce que le noyau attribue au conteneur, donc
# Caddy, le runtime Go, l'opcache et les arènes que l'allocateur n'a pas encore
# rendues. Elle englobe le tas PHP sans s'y réduire, et c'est la raison pour
# laquelle le banc relève AUSSI le tas du worker
# (`sample-worker-heap.sh`) : le RSS dit si la machine tient, le tas dit si le
# code fuit. Confondre les deux fait conclure « fuite » sur une arène gardée par
# l'allocateur, ou « sain » sur une fuite masquée par une arène qui se recycle.
#
# Lancé en arrière-plan par perf-run.sh, là où tourne la pile ; s'arrête proprement
# sur TERM/INT, quand le conteneur disparaît, ou quand personne ne lit plus sa sortie
# (la connexion SSH fermée).
set -euo pipefail

if [[ $# -lt 1 ]]; then
  echo "usage: sample-memory.sh <conteneur> [intervalle-secondes]" >&2
  exit 2
fi

CONTAINER="$1"
INTERVAL="${2:-5}"

# Une ligne s'écrit d'un seul geste : partir au signal n'en coupe aucune.
trap 'exit 0' TERM INT

echo "epoch,rss_bytes,limit_bytes"

# « 123.4MiB / 1GiB » -> octets, pour les deux côtés.
to_bytes() {
  awk -v s="$1" 'BEGIN {
    n = s + 0
    if      (s ~ /KiB/) n *= 1024
    else if (s ~ /MiB/) n *= 1024*1024
    else if (s ~ /GiB/) n *= 1024*1024*1024
    else if (s ~ /kB/)  n *= 1000
    else if (s ~ /MB/)  n *= 1000*1000
    else if (s ~ /GB/)  n *= 1000*1000*1000
    printf "%.0f", n
  }'
}

while true; do
  line="$(docker stats --no-stream --format '{{.MemUsage}}' "$CONTAINER" 2>/dev/null || true)"
  if [[ -z "$line" ]]; then
    break   # conteneur parti (démontage) : on arrête de relever.
  fi
  used="$(to_bytes "${line%%/*}")"
  limit="$(to_bytes "${line##*/}")"
  echo "$(date +%s),${used},${limit}"
  sleep "$INTERVAL" >/dev/null 2>&1 &   # sans la sortie du relevé, que ce sommeil garderait ouverte après lui
  wait $!   # interruptible : TERM nous arrête dans le tick
done
