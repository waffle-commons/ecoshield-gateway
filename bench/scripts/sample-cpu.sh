#!/usr/bin/env bash
# bench/scripts/sample-cpu.sh — l'occupation du processeur de cette machine, une ligne par tick.
#
# Usage : sample-cpu.sh [intervalle-secondes] > sortie.csv
#
# Colonnes : epoch,busy_pct
#
# Relevé sur les deux machines pendant l'échelle : une marche qui n'a pas tenu son
# débit décrit le sujet si le générateur avait de la marge, et rien du tout sinon.
# `steal` compte comme occupé : c'est du temps que la machine n'a pas eu.
#
# Linux seulement (/proc/stat) : ailleurs, l'en-tête sort seul, et le rapport juge
# à la latence.
set -euo pipefail

INTERVAL="${1:-2}"

# Une ligne s'écrit d'un seul geste : partir au signal n'en coupe aucune.
trap 'exit 0' TERM INT

echo 'epoch,busy_pct'
[[ -r /proc/stat ]] || exit 0

last_busy='' last_total=''
while true; do
  read -r _ user nice system idle iowait irq softirq steal _ < /proc/stat
  busy=$((user + nice + system + irq + softirq + steal))
  total=$((busy + idle + iowait))
  if [[ -n "$last_total" && "$total" -gt "$last_total" ]]; then
    echo "$(date +%s),$((100 * (busy - last_busy) / (total - last_total)))"
  fi
  last_busy="$busy" last_total="$total"
  sleep "$INTERVAL" >/dev/null 2>&1 &   # sans la sortie du relevé, que ce sommeil garderait ouverte après lui
  wait $!   # interruptible : TERM nous arrête dans le tick
done
