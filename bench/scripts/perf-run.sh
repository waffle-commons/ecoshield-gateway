#!/usr/bin/env bash
# =============================================================================
# bench/scripts/perf-run.sh — campagne de mesure à générateur NATIF.
#
# Le harnais historique (`bench/run.sh`, `bench/ladder.sh`, `bench/soak.sh`) fait
# tourner k6 DANS le réseau compose. `bench/BENCH-RESULT.md` en désigne lui-même
# la limite : au-delà de 16 VUs, la VM Docker héberge à la fois les conteneurs et
# le générateur, et l'échelle mesure la contention de l'hôte plutôt qu'une
# architecture.
#
# Deux topologies :
#
#   - DEUX MACHINES, celle d'une mesure publiée. k6 tourne sur le générateur, la
#     pile sur la machine cliente, que `CLIENT` désigne et que ce script joint par
#     SSH pour ses relevés. Rien n'y est installé, et les deux ne partagent rien.
#   - UNE SEULE, faute de mieux : k6 natif sur l'hôte (jamais dans un conteneur sur
#     macOS), et les conteneurs bornés en CPU (`docker-compose.perf.yml`), pour que
#     la VM n'affame pas le générateur.
#
# Dans les deux cas le débit est FIXÉ (modèle ouvert) au lieu d'être subi.
#
# Ordre des phases, et pourquoi cet ordre :
#
#   préchauffe → REPOS → relevés → charge → analyse
#
# Le REPOS n'est pas décoratif. Le premier soak de la campagne beta6 a été jeté
# parce que le relevé démarrait sur le pic laissé par la charge précédente : la
# mémoire redescendait pendant toute la fenêtre et la régression rendait une
# pente négative qui ne décrivait rien (`bench/results/SOAK-unsettled.md`). On
# mesure une dérive à partir d'un état stabilisé, jamais la décrue d'un pic.
#
# Modes :
#
#   full       soak + échelle + courbe mémoire + périmètre (la campagne complète)
#   soak       endurance à débit constant — l'invariant mémoire
#   ladder     échelle de débit (modèle ouvert) — où la latence se dégrade
#   memscale   empreinte en fonction de la concurrence (modèle fermé)
#   compare    échelle + courbe mémoire, les deux expériences comparatives
#   perimeter  assertions négatives de sécurité
#   all        soak + périmètre (la campagne courte)
#
#   bench/scripts/perf-run.sh full
#   RATE=300 DURATION=3h bench/scripts/perf-run.sh soak
#   RATES=50,100,200,400 STEP_DURATION=2m bench/scripts/perf-run.sh ladder
#   VUS_STEPS=8,16,32,64 bench/scripts/perf-run.sh memscale
#   LADDER_WORKLOADS=rescue MEMSCALE_SUBJECTS='rescue legacy' bench/scripts/perf-run.sh full
#
#   # Sur deux machines, depuis le générateur (docker-compose.client.yml sur l'autre) :
#   CLIENT=ubuntu@10.0.0.10 TARGET=http://10.0.0.10:8099 LEGACY_TARGET=http://10.0.0.10:8098 \
#     DURATION=3h bench/scripts/perf-run.sh full
#
#   # Puis le monolithe qui garde sa connexion PostgreSQL ouverte, sur la machine cliente et d'ici (~27 min) :
#   LEGACY_DB_PERSISTENT=1 docker compose … up -d --no-deps legacy-fpm
#   LADDER_WORKLOADS=legacydb MEMSCALE_SUBJECTS=legacydb CLIENT=… TARGET=… LEGACY_TARGET=… \
#     bench/scripts/perf-run.sh compare
#
# Un run, un dossier : `bench/results/<RUN_ID>/` (la date UTC par défaut), ou `OUT`.
# Le script refuse un dossier qui porte déjà une campagne.
#
# `TRIAL=1` essaie le harnais là où d'autres conteneurs tournent (un portable) : le
# rapport s'ouvre alors sur « essai, rien à publier ».
#
# Durée indicative de `full` avec les défauts : ~60 min
#   soak 4 min · échelle 25 min (2 charges) · courbe mémoire 28 min · périmètre <1 min
# Un soak de qualité publication (DURATION=3h) porte le total à ~4 h.
#
# La campagne complète suppose le monolithe Symfony en place — sans quoi le
# stand-in synthétique répond, ce qui reste valide mais ne mesure pas la même
# chose (voir bench/legacy-symfony/bootstrap.sh) :
#
#   bench/legacy-symfony/bootstrap.sh
#   docker compose -f docker-compose.yml -f docker-compose.perf.yml \
#                  -f docker-compose.symfony.yml up -d --build
# =============================================================================
set -euo pipefail

cd "$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"

MODE="${1:-all}"

# La machine qui porte la pile, `utilisateur@machine` ; vide, celle-ci.
CLIENT="${CLIENT:-}"
TARGET="${TARGET:-http://localhost:${GATEWAY_PORT:-8099}}"
LEGACY_TARGET="${LEGACY_TARGET:-http://localhost:${LEGACY_PORT:-8098}}"

RATE="${RATE:-300}"
DURATION="${DURATION:-3m}"
WARMUP="${WARMUP:-30s}"
SETTLE="${SETTLE:-45}"
REPEATS="${REPEATS:-20}"

# Échelle de débit (modèle ouvert) et courbe mémoire (modèle fermé).
RATES="${RATES:-50,100,200,400,800}"
STEP_DURATION="${STEP_DURATION:-2m}"
STEP_WARMUP="${STEP_WARMUP:-15s}"
VUS_STEPS="${VUS_STEPS:-8,16,32,64,128}"

# Les charges des deux expériences comparatives, et pourquoi CE défaut.
#
# `rescue` et `legacy` servent une charge utile STATIQUE : la passerelle ne
# consulte rien, le monolithe reconstruit son noyau puis répond de mémoire. La
# comparaison contient alors un déséquilibre — un camp fait une entrée-sortie,
# l'autre non — qui est précisément ce que l'ajout d'une base a corrigé.
#
# Le défaut porte donc sur `dbread` / `legacydb` : MÊME requête, MÊME base, MÊME
# ligne. Deux choses subsistent dans l'écart : le démarrage du framework, et la
# connexion à PostgreSQL, que le monolithe rouvre à chaque requête quand le worker
# garde la sienne. `LEGACY_DB_PERSISTENT=1` retire la seconde, ce qui les sépare.
# C'est aussi la seule charge qui tienne réellement la concurrence
# ouverte, ce dont la courbe mémoire a besoin : une route qui répond en
# microsecondes n'occupe pas un enfant PHP-FPM assez longtemps pour que le
# nombre d'enfants reflète la concurrence demandée.
#
# Les charges statiques restent disponibles pour isoler le coût du CHEMIN seul :
#   LADDER_WORKLOADS=rescue MEMSCALE_SUBJECTS='rescue legacy' …
LADDER_WORKLOADS="${LADDER_WORKLOADS:-dbread legacydb}"
MEMSCALE_SUBJECTS="${MEMSCALE_SUBJECTS:-dbread legacydb}"

RUN_ID="${RUN_ID:-$(date -u +%Y%m%dT%H%M%SZ)}"
export OUT="${OUT:-bench/results/$RUN_ID}"
if compgen -G "$OUT/perf-*" >/dev/null; then
  echo "$OUT porte déjà une campagne : une série ne se réécrit pas (RUN_ID ou OUT)" >&2
  exit 1
fi
mkdir -p "$OUT"

GATEWAY_CT='ecoshield-gateway'
FPM_CT='ecoshield-legacy-fpm'
BASE_CT='ecoshield-postgres'
STARTED="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

say() { printf '\n\033[1m→ %s\033[0m\n' "$*"; }

# ---------------------------------------------------------------------------
# La machine cliente
# ---------------------------------------------------------------------------
# Une seule connexion, partagée par tous les relevés : en ouvrir une à chaque fois
# chargerait la machine qu'on mesure.
SSH=(ssh -o BatchMode=yes -o ConnectTimeout=10 -o ServerAliveInterval=15 -o ServerAliveCountMax=3
  -o ControlMaster=auto -o ControlPersist=300 -o 'ControlPath=~/.ssh/ecoshield-%C')

on_client() {
  if [[ -n "$CLIENT" ]]; then
    "${SSH[@]}" "$CLIENT" "$(printf '%q ' "$@")"
  else
    "$@"
  fi
}

# Un relevé en arrière-plan : `sample <generator|client> <script> <sortie.csv> [arguments…]`.
# Le script part sur l'entrée standard, donc rien n'est installé chez le client.
SAMPLERS=()
sample() {
  local where="$1" script="bench/scripts/$2" csv="$3"
  shift 3
  if [[ "$where" == client && -n "$CLIENT" ]]; then
    "${SSH[@]}" "$CLIENT" "bash -s -- $(printf '%q ' "$@")" < "$script" > "$csv" &
  else
    bash "$script" "$@" > "$csv" &
  fi
  SAMPLERS+=("$!")
}

stop_samplers() {
  if ((${#SAMPLERS[@]})); then
    kill "${SAMPLERS[@]}" 2>/dev/null || true
    wait "${SAMPLERS[@]}" 2>/dev/null || true
  fi
  SAMPLERS=()
}
trap stop_samplers EXIT

# Les connexions PostgreSQL ouvertes au bout d'une phase, contre la limite du serveur. Un relevé par phase, jamais
# pendant la charge : un enfant PHP-FPM vit encore dix secondes après elle, avec la connexion qu'il garde. Une base
# sur une autre machine ne se lit pas d'ici, et la campagne s'en passe.
connections() {
  local open
  open="$(on_client docker exec "$BASE_CT" psql -U bench -d bench -Atc "SELECT count(*) || ',' ||
    current_setting('max_connections') FROM pg_stat_activity
    WHERE backend_type = 'client backend' AND pid <> pg_backend_pid()" 2>/dev/null)" || return 0
  [[ "$open" =~ ^[0-9]+,[0-9]+$ ]] || return 0
  [[ -f "$OUT/perf-connections.csv" ]] || echo 'phase,open,max' > "$OUT/perf-connections.csv"
  echo "$1,$open" >> "$OUT/perf-connections.csv"
}

# Et celles que la base a refusées depuis le début de la campagne, qui sont des erreurs chez le sujet.
refused_connections() {
  [[ -f "$OUT/perf-connections.csv" ]] || return 0
  local refused
  refused="$(on_client docker logs --since "$STARTED" "$BASE_CT" 2>&1 | grep -c 'too many clients already' || true)"
  echo "refused,$refused," >> "$OUT/perf-connections.csv"
}

load() { k6 run -e TARGET="$TARGET" -e LEGACY_TARGET="$LEGACY_TARGET" -e RESULTS="$OUT" "$@"; }

# k6 sort en 99 quand un seuil est franchi : c'est un résultat, que le rapport donne,
# pas une raison d'abandonner la suite de la campagne.
measure() { load "$@" || [[ $? -eq 99 ]]; }

warm_up() {
  say "préchauffe (${WARMUP})"
  # Scénario DÉDIÉ, qui n'écrit aucun résumé : voir l'en-tête de `bench/k6/lib/warmup.js`.
  load --quiet -e RATE=100 -e DURATION="$WARMUP" bench/k6/lib/warmup.js >/dev/null 2>&1 || true
}

# ---------------------------------------------------------------------------
# Préambule — refuser de mesurer plutôt que publier un chiffre faux
# ---------------------------------------------------------------------------
preflight() {
  say 'contrôles préalables'

  command -v k6 >/dev/null || { echo 'k6 absent de l hôte (brew install k6)' >&2; exit 1; }
  echo "  k6            $(k6 version 2>&1 | head -1)"

  # k6 dans un conteneur sur macOS repasserait par la pile réseau de la VM :
  # c'est exactement le biais que cette campagne corrige.
  echo '  générateur    natif, jamais conteneurisé'
  # Le périmètre est la dernière phase : son outil doit manquer maintenant, pas dans 4 h.
  command -v nc >/dev/null || { echo 'nc absent (paquet netcat-openbsd)' >&2; exit 1; }

  # Aucun conteneur étranger : un voisin bruyant sur les mêmes vCPU invalide
  # silencieusement toute la campagne.
  local running strangers
  running="$(on_client docker ps --format '{{.Names}}')" \
    || { echo "Docker ne répond pas sur ${CLIENT:-cette machine}" >&2; exit 1; }
  strangers="$(grep -v '^ecoshield-' <<<"$running" || true)"
  if [[ -n "$strangers" && -n "${TRIAL:-}" ]]; then
    printf '%s\n' "$strangers" > "$OUT/perf-trial.txt"
    echo "  voisinage     ESSAI : $(wc -l <<<"$strangers" | tr -d ' ') conteneurs étrangers tournent, rien à publier"
  elif [[ -n "$strangers" ]]; then
    echo "  ✗ conteneurs étrangers en cours d exécution :" >&2
    printf '      %s\n' $strangers >&2
    echo '    Les arrêter avant de mesurer — ils disputent les mêmes vCPU.' >&2
    exit 1
  else
    echo "  voisinage     seuls les conteneurs ecoshield tournent sur ${CLIENT:-cette machine}"
  fi

  curl -fsS -H 'Host: localhost' "${TARGET}/__ecoshield/health" >/dev/null \
    || { echo "passerelle injoignable sur ${TARGET}" >&2; exit 1; }
  echo "  passerelle    ${TARGET} vivante"

  # La sonde mémoire DOIT être ouverte, sinon le soak tournerait et l'invariant
  # mémoire ne serait mesuré qu'au RSS — soit deux ordres de grandeur trop gros.
  [[ "$(curl -fsS -H 'Host: localhost' "${TARGET}/__ecoshield/memory")" == *heap_bytes* ]] \
    || { echo 'sonde mémoire fermée : lancer la pile avec docker-compose.perf.yml' >&2; exit 1; }
  echo '  sonde mémoire ouverte'
}

environment_snapshot() {
  # La topologie est un résultat, pas un détail d'exécution : un chiffre de
  # latence sans la capacité des deux camps n'est pas reproductible.
  on_client python3 -I - --stack < bench/scripts/machine-record.py > "$OUT/perf-machine-client.json"
  if [[ -n "$CLIENT" ]]; then
    python3 -I bench/scripts/machine-record.py > "$OUT/perf-machine-generator.json"
  fi
  k6 version > "$OUT/perf-k6-version.txt"
  echo "  machines      -> $OUT/perf-machine-*.json"

  # La capacité du sujet, relevée sur le pool qui tourne et non supposée.
  python3 -I -c '
import json, sys
pool = json.load(open(sys.argv[1])).get("threads") or {}
print("  FrankenPHP    {total} threads PHP : {workers} workers + {regular} ordinaires".format(**pool) if pool
      else "  FrankenPHP    pool inconnu")
' "$OUT/perf-machine-client.json"
}

# ---------------------------------------------------------------------------
# Le soak
# ---------------------------------------------------------------------------
run_soak() {
  warm_up

  say "repos (${SETTLE}s) avant le premier relevé"
  # Voir l'en-tête : sans ce repos, la fenêtre démarre sur le pic de la
  # préchauffe et la régression mesure une décrue, pas une dérive.
  sleep "$SETTLE"

  say 'démarrage des relevés mémoire'
  sample client sample-memory.sh "$OUT/perf-rss-gateway.csv" "$GATEWAY_CT" 5
  sample client sample-memory.sh "$OUT/perf-rss-fpm.csv" "$FPM_CT" 5
  # Le tas se lit par HTTP, d'ici : un `docker exec` par relevé chargerait la machine mesurée.
  sample generator sample-worker-heap.sh "$OUT/perf-heap.csv" "${TARGET}/__ecoshield/memory" 2

  say "soak : ${RATE} req/s pendant ${DURATION} (modèle ouvert)"
  measure -e RATE="$RATE" -e DURATION="$DURATION" \
    bench/k6/scenarios/soak.js 2>&1 | tee "$OUT/perf-soak-k6.txt"

  stop_samplers

  # Le compte des sockets en TIME_WAIT tranche empiriquement la question de
  # l'épuisement des ports éphémères, plutôt que de la supposer réglée.
  local tw
  if command -v ss >/dev/null; then
    tw="$(ss -Htan state time-wait | wc -l | tr -d ' ')"
  else
    tw="$(netstat -an 2>/dev/null | grep -c 'TIME_WAIT' || true)"
  fi
  echo "  sockets TIME_WAIT sur le générateur après la charge : ${tw}" | tee "$OUT/perf-sockets.txt"
}

# ---------------------------------------------------------------------------
# Échelle de débit — où la latence se dégrade, et où le GÉNÉRATEUR décroche
# ---------------------------------------------------------------------------
run_ladder() {
  warm_up

  # UNE charge à la fois, avec un repos entre les deux : l'échelle de la
  # passerelle et celle du monolithe ne doivent jamais tourner ensemble, sinon
  # chacune mesure la contention causée par l'autre.
  local workload
  for workload in $LADDER_WORKLOADS; do
    say "repos (${SETTLE}s) avant l'échelle « ${workload} »"
    sleep "$SETTLE"

    sample client sample-memory.sh "$OUT/perf-ladder-${workload}-rss-gateway.csv" "$GATEWAY_CT" 5
    sample client sample-memory.sh "$OUT/perf-ladder-${workload}-rss-fpm.csv" "$FPM_CT" 5
    # Qui a cédé, du sujet ou du générateur : le rapport le lit ici.
    sample client sample-cpu.sh "$OUT/perf-ladder-${workload}-cpu-client.csv" 2
    if [[ -n "$CLIENT" ]]; then
      sample generator sample-cpu.sh "$OUT/perf-ladder-${workload}-cpu-generator.csv" 2
    fi

    say "échelle : [${RATES}] req/s x ${STEP_DURATION}, préchauffe ${STEP_WARMUP} par marche, charge « ${workload} »"
    # Une seule exécution k6 par charge : les marches sont découpées par
    # ÉTIQUETTE, pas par horodatage, donc aucun redécoupage n'est nécessaire.
    measure -e RATES="$RATES" -e STEP_DURATION="$STEP_DURATION" -e STEP_WARMUP="$STEP_WARMUP" \
      -e WORKLOAD="$workload" \
      bench/k6/scenarios/ladder.js 2>&1 | tee "$OUT/perf-ladder-${workload}-k6.txt"
    stop_samplers
    connections "ladder-${workload}"
  done
}

# ---------------------------------------------------------------------------
# Courbe mémoire — l'empreinte en fonction de la CONCURRENCE
# ---------------------------------------------------------------------------
run_memscale() {
  warm_up

  # UNE marche à la fois, et UN sujet à la fois.
  #
  # Les deux sujets ne sont jamais chargés ensemble : ils se disputeraient les
  # cœurs, et la courbe mesurerait la contention au lieu de l'empreinte. Chaque
  # marche est aussi une exécution k6 distincte, avec son propre relevé RSS —
  # ce qui évite d'avoir à retrouver les frontières des marches dans un CSV
  # continu, exercice d'horodatage où une erreur ne se voit pas.
  local subject vus label container
  for subject in $MEMSCALE_SUBJECTS; do
    # Le conteneur RELEVÉ est celui qui sert la charge : mesurer le RSS de la
    # passerelle pendant qu'on charge le monolithe rendrait une courbe plate qui
    # ne décrit rien.
    case "$subject" in
      legacy | legacydb) container="$FPM_CT" ;;
      *) container="$GATEWAY_CT" ;;
    esac

    for vus in ${VUS_STEPS//,/ }; do
      label="memscale-${subject}-c${vus}"

      say "repos (${SETTLE}s) avant la marche ${subject} c=${vus}"
      # Le repos AVANT chaque marche est ce qui rend les points comparables :
      # sans lui, chaque marche démarrerait sur le pic laissé par la précédente
      # et la courbe monterait toute seule.
      sleep "$SETTLE"

      sample client sample-memory.sh "$OUT/perf-${label}-rss.csv" "$container" 3

      printf '  %-10s c=%-4s ' "$subject" "$vus"
      load --quiet -e SUBJECT="$subject" -e VUS_STEPS="$vus" \
        -e STEP_DURATION="$STEP_DURATION" -e LABEL="$label" \
        bench/k6/scenarios/memscale.js 2>&1 | grep -E 'latence|requêtes' || true

      stop_samplers
      connections "$label"
    done
  done
}

# ---------------------------------------------------------------------------
# Le périmètre
# ---------------------------------------------------------------------------
run_perimeter() {
  say "périmètre : assertions négatives (${REPEATS} répétitions)"
  load -e REPEATS="$REPEATS" \
    bench/k6/scenarios/perimeter.js 2>&1 | tee "$OUT/perf-perimeter-k6.txt" || VERDICT=1

  say 'périmètre : cadrage des messages (socket brute)'
  local address="${TARGET#*://}"
  address="${address%%/*}"
  bench/scripts/perimeter-raw.sh "${address%:*}" "${address##*:}" || VERDICT=1
}

# ---------------------------------------------------------------------------
VERDICT=0
preflight
environment_snapshot

case "$MODE" in
  soak)      run_soak ;;
  perimeter) run_perimeter ;;
  ladder)    run_ladder ;;
  memscale)  run_memscale ;;
  compare)   run_ladder; run_memscale ;;
  all)       run_soak; run_perimeter ;;
  # La campagne complète, dans l'ordre où les phases doivent tomber : le soak en
  # premier (c'est lui qui exige l'état le plus reposé), puis l'échelle, puis la
  # courbe mémoire, et le périmètre en dernier — il est le seul dont le résultat
  # ne dépend pas de l'état thermique ni de la mémoire de la machine.
  full)      run_soak; run_ladder; run_memscale; run_perimeter ;;
  *) echo "usage: $0 [full|all|soak|ladder|memscale|compare|perimeter]" >&2; exit 2 ;;
esac
refused_connections

# Ember, quand la pile le porte (docker-compose.client.yml) : son relevé suit la campagne et ne décide d'aucun chiffre.
if grep -qx ecoshield-ember <<<"$(on_client docker ps --format '{{.Names}}')"; then
  on_client docker logs ecoshield-ember > "$OUT/perf-ember.jsonl" 2>/dev/null \
    || echo '  Ember : relevé non récupéré' >&2
fi

say 'analyse'
python3 -I bench/scripts/perf-report.py "$OUT" > "$OUT/PERF-REPORT.md"
echo "  rapport -> $OUT/PERF-REPORT.md"
exit "$VERDICT"
