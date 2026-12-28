#!/usr/bin/env bash
# =============================================================================
# mago-pinned.sh — lance la version de Mago épinglée ici, une fois son archive
# vérifiée.
#
# Le paquet Composer carthage-software/mago est un amorceur : quand le programme
# de la version manque, vendor/bin/mago le télécharge et le lance tel quel. Ce
# script met d'abord ce programme en place, tiré de l'archive de la version, dont
# le SHA-256 est écrit plus bas, puis le lance. Un programme qui n'est pas celui
# de l'archive est remplacé, jamais lancé. L'archive reste à côté de lui : seul le
# premier lancement a besoin du réseau.
#
# Usage, depuis la racine du projet :   bash scripts/mago-pinned.sh [arguments de Mago]
# Code de sortie : celui de Mago, ou 1 quand il n'y a rien de sûr à lancer.
#
# Pour changer de version, modifiez VERSION et les six sommes : GitHub affiche
# l'empreinte de chaque archive sur la page de la version.
# =============================================================================
set -euo pipefail

VERSION='1.61.0'

note() { printf '· %s\n' "$*" >&2; }
fail() { printf '✗ %s\n' "$*" >&2; exit 1; }

# Le même choix que vendor/bin/mago : musl sur un Linux sans glibc.
libc='gnu'
if ! command -v ldd >/dev/null 2>&1 || [[ "$(ldd --version 2>&1 || true)" == *musl* ]]; then libc='musl'; fi

case "$(uname -s) $(uname -m) $libc" in
  'Linux x86_64 gnu')                      platform='x86_64-unknown-linux-gnu'   sha256='4a056c18855b7e68e981cb0d959cba25787c1f78f134e9b7605fedc507aba033' ;;
  'Linux x86_64 musl')                     platform='x86_64-unknown-linux-musl'  sha256='d515d29fcca5ec7fefef51019de788336ce610c2b38b28a18b9033042106bf74' ;;
  'Linux aarch64 gnu'|'Linux arm64 gnu')   platform='aarch64-unknown-linux-gnu'  sha256='db5d9c7479edce72c45ae0f9f33cf2aa51fa826e3a7075dbdd7ed262d8969b81' ;;
  'Linux aarch64 musl'|'Linux arm64 musl') platform='aarch64-unknown-linux-musl' sha256='8bff94ca1931394df743c7b68e7ec78f711c34ac2ec118b7df2cbfa2dcda2a91' ;;
  'Darwin x86_64 '*)                       platform='x86_64-apple-darwin'        sha256='6a6e0cb05e5720db24cf2086652e53d29a926a201ee0c50d442091974b6a9ee1' ;;
  'Darwin arm64 '*)                        platform='aarch64-apple-darwin'       sha256='b8eb1797f747316d27664195645f2847883365e976c39bad863dab94242e1d0b' ;;
  *) fail "aucune version de Mago n'est épinglée pour $(uname -s) $(uname -m) : lancez-le dans le conteneur de développement" ;;
esac

package='vendor/carthage-software/mago'
[ -d "$package" ] || fail "$package est absent : lancez composer install, puis ce script depuis la racine du projet"
name="mago-$VERSION-$platform"
folder="$package/composer/bin/$VERSION"
archive="$folder/$name.tar.gz"
program="$folder/$name/mago"

sum_of() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1"; else shasum -a 256 "$1"; fi | cut -d ' ' -f 1
}

scratch=''
trap '[ -z "$scratch" ] || rm -rf "$scratch"' EXIT
make_scratch() { [ -n "$scratch" ] || { mkdir -p "$folder"; scratch="$(mktemp -d "$folder/.scratch.XXXXXX")"; }; }

if [ ! -f "$archive" ] || [ "$(sum_of "$archive")" != "$sha256" ]; then
  make_scratch
  note "téléchargement de Mago $VERSION ($platform)"
  url="https://github.com/carthage-software/mago/releases/download/$VERSION/$name.tar.gz"
  curl -fsSL --retry 3 -o "$scratch/archive" "$url" || fail "téléchargement impossible : $url"
  got="$(sum_of "$scratch/archive")"
  [ "$got" = "$sha256" ] || fail "$url a le SHA-256 $got au lieu de $sha256, épinglé ici : rien n'a été lancé"
  mv -f "$scratch/archive" "$archive"
fi

# Le programme de l'archive, sinon il est remplacé. Par renommage : une analyse
# déjà lancée garde le fichier qu'elle a ouvert.
if [ ! -x "$program" ] || ! tar -xzOf "$archive" "$name/mago" | cmp -s - "$program"; then
  make_scratch
  tar -xzf "$archive" -C "$scratch" "$name/mago"
  mkdir -p "${program%/*}"
  mv -f "$scratch/$name/mago" "$program"
fi

[ -z "$scratch" ] || rm -rf "$scratch"
trap - EXIT
exec "$program" "$@"
