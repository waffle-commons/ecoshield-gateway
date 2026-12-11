#!/usr/bin/env bash
# =============================================================================
# bench/scripts/redis-tls-probe.sh — GW-10 : la sonde Redis TLS du laboratoire.
#
# La vérification du certificat et du nom d'hôte de Redis (`rediss://`) n'était
# testée que contre un serveur en clair. Cette sonde la montre contre un vrai
# Redis TLS (l'image épinglée du compose), avec le magasin de CA de l'image de
# production : chaque cas démarre un Redis sur un réseau interne jetable, puis le
# client (redis-tls-probe.php) s'y connecte par les deux clients Redis de la
# passerelle, phpredis (limiteur, disjoncteur) et Predis (le cache du Shield).
#
#   cas            certificat du serveur          confiance du client              attendu
#   bon            redis-tls, CA du labo          SSL_CERT_FILE : la CA du labo    ok
#   mauvais-nom    autre-nom.invalid, CA du labo  SSL_CERT_FILE : la CA du labo    refus
#   ca-inconnue    redis-tls, une autre CA        SSL_CERT_FILE : la CA du labo    refus
#   magasin-image  redis-tls, CA du labo          le magasin de l'image, tel quel  refus
#   magasin-ajout  redis-tls, CA du labo          une image dérivée qui ajoute     ok
#                                                 la CA du labo à son magasin
#   clair          aucun : Redis sans TLS         SSL_CERT_FILE : la CA du labo    refus
#
# Les certificats sont jetables : valables un jour, générés par l'OpenSSL de
# l'image dans un dossier temporaire, supprimés à la fin avec le réseau, le Redis
# et l'image dérivée. Rien n'est publié.
# Sortie : 0 si chaque client fait ce que son cas attend, 1 sinon, 2 si la sonde
# n'a pas pu tourner.
#
#   GATEWAY_IMAGE=ecoshield-gateway:prod-export bench/scripts/redis-tls-probe.sh
# =============================================================================
set -euo pipefail

GATEWAY="$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
IMAGE="${GATEWAY_IMAGE:?GATEWAY_IMAGE : une image de production à sonder (CONTRIBUTING.md)}"
REDIS_IMAGE="$(sed -n 's/^ *image: \(redis:[^ ]*\)$/\1/p' "$GATEWAY/docker-compose.yml" | head -n 1)"
[ -n "$REDIS_IMAGE" ] || { echo "image Redis introuvable dans docker-compose.yml" >&2; exit 2; }

RUN="ecoshield-tls-probe-$$"
DERIVED="$RUN:magasin-ajout"
CLIENT=/app/bench/scripts/redis-tls-probe.php
WORK="$(mktemp -d)"
FAILED=0

cleanup() {
  docker rm -f "$RUN-redis" >/dev/null 2>&1 || true
  docker network rm "$RUN" >/dev/null 2>&1 || true
  docker rmi -f "$DERIVED" >/dev/null 2>&1 || true
  rm -rf "$WORK"
}
trap cleanup EXIT

# Deux CA (celle du labo, et une autre que le client ne connaît pas), et trois
# certificats de serveur. Les clés restent lisibles par l'utilisateur de Redis.
docker run --rm --user "$(id -u):$(id -g)" -v "$WORK:/work" -w /work --entrypoint sh "$IMAGE" -c '
  set -eu
  ca() {
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=$2" \
      -addext basicConstraints=critical,CA:TRUE -addext keyUsage=critical,keyCertSign,cRLSign \
      -keyout "$1.key" -out "$1.crt" 2>/dev/null
  }
  server() {
    mkdir -p "$1"
    printf "subjectAltName=DNS:%s\nextendedKeyUsage=serverAuth\n" "$2" > "$1/ext.cnf"
    openssl req -newkey rsa:2048 -nodes -subj "/CN=$2" -keyout "$1/server.key" -out "$1/server.csr" 2>/dev/null
    openssl x509 -req -in "$1/server.csr" -CA "$3.crt" -CAkey "$3.key" -CAcreateserial -days 1 \
      -extfile "$1/ext.cnf" -out "$1/server.crt" 2>/dev/null
    cp "$3.crt" "$1/ca.crt"
    chmod a+r "$1/server.key"
  }
  ca ca-labo "EcoShield labo CA"
  ca ca-autre "Autre CA"
  server bon redis-tls ca-labo
  server mauvais-nom autre-nom.invalid ca-labo
  server ca-inconnue redis-tls ca-autre
'

# L'image dérivée du cas magasin-ajout : la CA du labo ajoutée au magasin de
# l'image, comme le conseille SECURITY.md pour une CA privée.
docker build -q -t "$DERIVED" -f - "$WORK" >/dev/null <<EOF
FROM $IMAGE
USER root
COPY ca-labo.crt /usr/local/share/ca-certificates/ecoshield-labo.crt
RUN update-ca-certificates
USER ecoshield
EOF

docker network create --internal "$RUN" >/dev/null

# Le Redis d'un cas : en TLS avec les certificats d'un dossier, ou en clair sans dossier.
start_redis() {
  docker rm -f "$RUN-redis" >/dev/null 2>&1 || true
  if [ -n "$1" ]; then
    docker run -d --name "$RUN-redis" --network "$RUN" --network-alias redis-tls \
      -v "$WORK/$1:/tls:ro" "$REDIS_IMAGE" redis-server --port 0 --tls-port 6379 \
      --tls-cert-file /tls/server.crt --tls-key-file /tls/server.key --tls-ca-cert-file /tls/ca.crt \
      --tls-auth-clients no --save '' --appendonly no >/dev/null
  else
    docker run -d --name "$RUN-redis" --network "$RUN" --network-alias redis-tls \
      "$REDIS_IMAGE" redis-server --port 6379 --save '' --appendonly no >/dev/null
  fi
  for _ in $(seq 1 50); do
    if docker logs "$RUN-redis" 2>&1 | grep 'Ready to accept connections' >/dev/null; then
      return 0
    fi
    sleep 0.2
  done
  echo "le Redis du cas n'a pas démarré :" >&2
  docker logs "$RUN-redis" >&2
  exit 2
}

# Le client, dans l'image de production : avec SSL_CERT_FILE sur la CA du labo
# (fichier), avec le magasin de l'image tel quel (image), ou dans l'image dérivée
# (ajout).
probe() {
  local image="$IMAGE" trust=()
  case "$1" in
    fichier) trust=(-e SSL_CERT_FILE=/trust/ca-labo.crt -v "$WORK/ca-labo.crt:/trust/ca-labo.crt:ro") ;;
    ajout) image="$DERIVED" ;;
  esac
  docker run --rm --network "$RUN" ${trust[@]+"${trust[@]}"} \
    -v "$GATEWAY/bench/scripts/redis-tls-probe.php:$CLIENT:ro" \
    -e PROBE_DSN=rediss://redis-tls:6379 "$image" php "$CLIENT"
}

# Un cas : son nom, le dossier de ses certificats ('' : Redis en clair), la
# confiance du client, et ce que chacun des deux clients doit faire.
run_case() {
  start_redis "$2"
  local out
  if ! out="$(probe "$3")"; then
    printf '%-14s ÉCART : le client a échoué\n' "$1"
    FAILED=1
    return
  fi
  local seen=0 client verdict detail mark
  while IFS=$'\t' read -r client verdict detail; do
    seen=$((seen + 1))
    if [ "$verdict" = "$4" ]; then mark='conforme'; else mark='ÉCART'; FAILED=1; fi
    printf '%-14s %-9s %-7s %-9s %s\n' "$1" "$client" "$verdict" "$mark" "$detail"
  done <<< "$out"
  if [ "$seen" -ne 2 ]; then
    printf '%-14s ÉCART : %s ligne(s) au lieu de 2\n' "$1" "$seen"
    FAILED=1
  fi
}

echo "image : $IMAGE ($(docker images --no-trunc --format '{{.ID}}' "$IMAGE" | head -n 1)) · Redis : $REDIS_IMAGE"
echo "magasin de l'image : $(docker run --rm -v "$GATEWAY/bench/scripts/redis-tls-probe.php:$CLIENT:ro" "$IMAGE" php "$CLIENT" --magasin)"
printf '%-14s %-9s %-7s %-9s %s\n' 'cas' 'client' 'verdict' 'attendu' 'détail'
run_case bon bon fichier ok
run_case mauvais-nom mauvais-nom fichier refus
run_case ca-inconnue ca-inconnue fichier refus
run_case magasin-image bon image refus
run_case magasin-ajout bon ajout ok
run_case clair '' fichier refus
exit "$FAILED"
