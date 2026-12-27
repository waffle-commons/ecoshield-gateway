#!/usr/bin/env bash
# =============================================================================
# igor-pinned.sh — lance la version d'igor-php épinglée ici, une fois son archive
# vérifiée.
#
# Le paquet Composer igor-php/igor-php est un amorceur : quand le binaire de la
# version manque, vendor/bin/igor-php le télécharge et le lance tel quel. Ce
# script met d'abord ce binaire en place, tiré de l'archive de la version, dont
# le SHA-256 est écrit plus bas, puis le lance. Un binaire qui n'est pas celui de
# l'archive est remplacé, jamais lancé. L'archive reste à côté de lui : seul le
# premier lancement a besoin du réseau.
#
# Usage, depuis la racine du projet :   bash scripts/igor-pinned.sh [arguments d'igor-php]
# Code de sortie : celui d'igor-php, ou 1 quand il n'y a rien de sûr à lancer.
#
# Pour changer de version, modifiez VERSION et les quatre sommes : elles sont
# dans le checksums.txt de la version. Pour en essayer une sans l'épingler,
# donnez IGOR_VERSION et IGOR_SHA256, la somme de son archive pour cette machine.
# =============================================================================
set -euo pipefail

VERSION='0.11.0'

note() { printf '· %s\n' "$*" >&2; }
fail() { printf '✗ %s\n' "$*" >&2; exit 1; }

case "$(uname -s) $(uname -m)" in
  'Linux x86_64')                platform='linux_amd64'  sha256='c799c02830eeb3e91cb9fcfeb6a2ec8da34ebcade27d6d55496f93253cc866c5' ;;
  'Linux aarch64'|'Linux arm64') platform='linux_arm64'  sha256='ccc6347a05ec5430a97d98c728550517bbe5ce128f7b952a12df9775e91cd8b6' ;;
  'Darwin x86_64')               platform='darwin_amd64' sha256='14debaaadddd250df478b8c8e2e70cc3b681072a6eca440e79bd00f862aa759b' ;;
  'Darwin arm64')                platform='darwin_arm64' sha256='4f174b28aa7885b15dc30f136285428ea56860df127785a242cb72a02fd697bb' ;;
  *) fail "aucune version d'igor-php n'est épinglée pour $(uname -s) $(uname -m) : lancez-le dans le conteneur de développement" ;;
esac

if [ "${IGOR_VERSION:-$VERSION}" != "$VERSION" ]; then
  [[ "$IGOR_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || fail "IGOR_VERSION n'est pas une version : $IGOR_VERSION"
  [[ "${IGOR_SHA256:-}" =~ ^[0-9a-f]{64}$ ]] || fail "igor-php $IGOR_VERSION n'est pas la version épinglée ($VERSION) : donnez aussi sa somme $platform dans IGOR_SHA256"
  VERSION="$IGOR_VERSION" sha256="$IGOR_SHA256"
fi

package='vendor/igor-php/igor-php'
[ -d "$package" ] || fail "$package est absent : lancez composer install, puis ce script depuis la racine du projet"
folder="$package/resources/bin/${VERSION//./-}_$platform"
archive="$folder/igor-php_${VERSION}_$platform.tar.gz"

sum_of() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1"; else shasum -a 256 "$1"; fi | cut -d ' ' -f 1
}

mkdir -p "$folder"
scratch="$(mktemp -d "$folder/.scratch.XXXXXX")"
trap 'rm -rf "$scratch"' EXIT

if [ ! -f "$archive" ] || [ "$(sum_of "$archive")" != "$sha256" ]; then
  note "téléchargement d'igor-php $VERSION ($platform)"
  url="https://github.com/igor-php/igor-php/releases/download/v$VERSION/${archive##*/}"
  curl -fsSL --retry 3 -o "$scratch/archive" "$url" || fail "téléchargement impossible : $url"
  got="$(sum_of "$scratch/archive")"
  [ "$got" = "$sha256" ] || fail "$url a le SHA-256 $got au lieu de $sha256, épinglé ici : rien n'a été lancé"
  mv -f "$scratch/archive" "$archive"
fi

# Toujours le binaire de l'archive, quel que soit celui qui était à sa place. Par
# renommage : un audit déjà lancé garde le fichier qu'il a ouvert.
tar -xzf "$archive" -C "$scratch" igor-php
mv -f "$scratch/igor-php" "$folder/igor-php"

rm -rf "$scratch"
trap - EXIT
exec "$folder/igor-php" "$@"
