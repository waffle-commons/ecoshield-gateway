# syntax=docker/dockerfile:1
#
# EcoShield Gateway — image FrankenPHP (mode worker).
#
# FrankenPHP 1.14.3 sur PHP 8.5.14 (Caddy 2.11.9) : la version du squelette et des
# moteurs du banc de l'écosystème.
ARG FRANKEN_VERSION='1.14.3'
# 8.5, jamais `8` : depuis FrankenPHP 1.14.0, l'étiquette `php8` désigne PHP 8.6 ; la v1 du
# framework reste sur 8.5.
ARG PHP_VERSION='8.5'
ARG OS='trixie'
# Digest de l'image de base : une étiquette bouge, un digest non (construction
# reproductible). À changer AVEC FRANKEN_VERSION : Docker résout
# `étiquette@digest` par le seul digest, donc un digest oublié construit
# l'ancienne image. Le nouveau : `docker pull dunglas/frankenphp:<version>-php8.5-trixie`,
# puis `docker image inspect --format '{{index .RepoDigests 0}}'` sur la même étiquette.
ARG FRANKEN_DIGEST='@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb'
# Composer, épinglé de la même façon : `composer:latest` changeait d'installeur
# d'une construction à l'autre, sans que rien ne le signale. La version et le
# digest sont ceux du squelette du framework, et ceux qu'installe le monolithe du
# banc (`bench/legacy-symfony/bootstrap.sh`) : un test vérifie que les deux
# épinglages restent identiques.
ARG COMPOSER_VERSION='2.11.2'
ARG COMPOSER_DIGEST='@sha256:919efe8e62179c71dfd31fad035fd671fe7454211c6b2aa30a10af0ab4acedba'
# L'étage qui fournit vendor/ et le code à l'image de production. `builder` installe le
# framework publié, depuis composer.lock : c'est le défaut, celui du compose. `builder-export`
# (D1 a) l'installe depuis un export propre du monorepo, entre deux publications du
# framework : CONTRIBUTING.md, « L'image de production sur un framework non publié ».
ARG APP_BUILDER='builder'

FROM composer:${COMPOSER_VERSION}${COMPOSER_DIGEST} AS composer-bin

FROM dunglas/frankenphp:${FRANKEN_VERSION}-php${PHP_VERSION}-${OS}${FRANKEN_DIGEST} AS base

# Pas de FRANKENPHP_CONFIG : le mode worker est déclaré dans la Caddyfile,
# qui est la seule à être lue dès lors qu'on en fournit une.
ENV APP_ENV=prod \
    SERVER_NAME=":80" \
    WORKER_COUNT=16

# Un SEUL pilote de base de données, et il est arrivé tard.
#
# La passerelle n'en ouvrait aucun, et l'argument tenait : ce qui n'est pas
# installé ne peut pas être exploité. Il ne tient plus dès lors qu'une route
# « reprise » sert de la vraie donnée — ce que `RescueController` annonçait
# depuis le début (« une reprise réelle irait chercher la donnée via
# waffle-commons/data »), et ce qu'un Strangler Fig finit toujours par faire :
# reprendre une route sans reprendre ses données ne reprend rien.
#
# La surface reste donc minimale et délibérée : `pdo_pgsql` seul, aucun autre
# moteur. Le pool est par ailleurs PARESSEUX — sans `DB_HOST`, aucune connexion
# n'est jamais ouverte et la démonstration par défaut garde exactement son
# empreinte d'avant.
#
# `apcu` : les compteurs de `/waffle-metrics` vivent dans sa mémoire partagée, commune à
# tous les workers de l'instance.
RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libyaml-dev libpq-dev \
    && install-php-extensions opcache intl yaml redis pdo_pgsql apcu \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY docker/frankenphp/Caddyfile /etc/caddy/Caddyfile
COPY docker/frankenphp/conf.d/app.ini $PHP_INI_DIR/conf.d/

WORKDIR /app

# -----------------------------------------------------------------------------
FROM base AS dev

ENV APP_ENV=dev

# Pilote de couverture — indispensable, et absent jusqu'ici.
#
# `phpunit.xml` déclare un rapport clover. Sans pilote, PHPUnit 12.5 ne se
# contente pas d'un avertissement : il charge la suite, signale « No code
# coverage driver available » et SORT EN ERREUR sans exécuter un seul test. La
# sortie « No tests executed! » ressemble alors à une suite vide, alors que les
# 45 tests avaient bien été trouvés — l'image de développement était incapable
# de faire tourner sa propre suite.
#
# pcov plutôt que xdebug : il ne fait que la couverture, pour une fraction du
# coût, et le débogage pas-à-pas n'est pas ce que cette image sert.
#
# Dans l'étage `dev` UNIQUEMENT : l'étage `prod` ne doit embarquer aucun
# instrument de mesure de code — c'est de la surface d'attaque et du ralentissement.
RUN install-php-extensions pcov

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile" ]

# -----------------------------------------------------------------------------
FROM base AS builder

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-progress --no-interaction --optimize-autoloader
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

# -----------------------------------------------------------------------------
# D1 (a) : l'étage `builder`, avec le framework d'un export propre du monorepo au
# lieu de Packagist.
#
# Entre deux publications, la passerelle tourne sur un framework que Packagist n'a
# pas encore (bin/framework-local.sh en développement), alors qu'une mesure publiée
# vient toujours d'une image de production. Celle-ci ne diffère de l'autre que par
# la source des paquets waffle-commons : l'ensemble de commits qu'enregistre un
# commit du monorepo, exporté par bench/scripts/clean-export.py et passé comme
# contexte nommé `framework`. Comme bin/framework-local.sh, chaque paquet
# waffle-commons du composer.json vient d'un dépôt « path » en copie (composer.json
# et src/), et Composer ne met à jour qu'eux et leurs dépendances (la beta8 de
# `cache` exige predis 3) : le reste suit composer.lock.
FROM base AS builder-export

ARG FRAMEWORK_VERSION='0.1.0-beta8'
ENV COMPOSER=composer.local.json

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN --mount=type=bind,from=framework,target=/export \
    set -eu; \
    php -r '$version = (string) getenv("FRAMEWORK_VERSION"); $composer = json_decode((string) file_get_contents("composer.json"), false, 512, JSON_THROW_ON_ERROR); $names = []; foreach (["require", "require-dev"] as $section) { foreach (array_keys(get_object_vars($composer->{$section} ?? new stdClass())) as $name) { if (str_starts_with($name, "waffle-commons/")) { $composer->{$section}->{$name} = "^" . $version; if ($section === "require") { $names[] = $name; } } } } $composer->repositories = [["type" => "path", "url" => "/framework/*", "options" => ["symlink" => false, "versions" => array_fill_keys($names, $version)]]]; file_put_contents("composer.local.json", json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"); foreach ($names as $name) { echo substr($name, strlen("waffle-commons/")), "\n"; }' > /tmp/framework-packages; \
    while read -r package; do \
        if [ ! -f "/export/${package}/composer.json" ]; then echo "paquet absent de l'export : ${package}" >&2; exit 1; fi; \
        mkdir -p "/framework/${package}"; \
        cp "/export/${package}/composer.json" "/framework/${package}/composer.json"; \
        cp -R "/export/${package}/src" "/framework/${package}/src"; \
    done < /tmp/framework-packages; \
    cp composer.lock composer.local.lock; \
    composer update 'waffle-commons/*' --with-all-dependencies --no-dev --no-scripts --prefer-dist --no-progress --no-interaction; \
    if find vendor -type l | grep -q .; then echo "un lien symbolique reste dans vendor/" >&2; find vendor -type l >&2; exit 1; fi
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

# -----------------------------------------------------------------------------
# La source de vendor/ et du code de l'image de production : `builder` par défaut.
FROM ${APP_BUILDER} AS app-build

# -----------------------------------------------------------------------------
FROM base AS prod

ARG USER=ecoshield
ARG UID=1000
ARG GID=1000

# Caddy écrit son état (autosave, CA locale) : on le déplace hors du rootfs pour
# qu'il puisse rester en lecture seule.
ENV APP_ENV=prod \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=app-build --link /app/vendor /app/vendor
COPY --from=app-build --link /app/src /app/src
COPY --from=app-build --link /app/config /app/config
COPY --from=app-build --link /app/public /app/public

RUN mkdir -p var/cache/shield var/log /config /data

# Exécution sans privilèges. L'image de base accorde déjà
# CAP_NET_BIND_SERVICE au binaire frankenphp, donc :80 reste liable.
#
# L'utilisateur d'exécution ne possède que ce qu'il écrit : var/ (le cache
# fichier du Shield, la racine des envois, les journaux) et l'état de Caddy
# (/config, /data). Le code (vendor/, src/, config/, public/) reste à root : lancée
# sans le compose et sa racine en lecture seule, l'image ne laisse pas non plus un
# worker réécrire ce qu'il exécute.
RUN groupadd -g ${GID} ${USER} \
    && useradd -u ${UID} -g ${USER} -d /app -s /usr/sbin/nologin ${USER} \
    && chown -R ${USER}:${USER} /app/var /config /data
USER ${USER}

CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile" ]
