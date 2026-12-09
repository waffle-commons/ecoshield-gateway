# syntax=docker/dockerfile:1
#
# EcoShield Gateway — image FrankenPHP (mode worker).
#
# FrankenPHP 1.13.6 sur PHP 8.5.13 (Caddy 2.11.9) : la version du squelette et des
# moteurs du banc de l'écosystème.
ARG FRANKEN_VERSION='1.13.6'
ARG PHP_VERSION='8'
ARG OS='trixie'
# Digest de l'image de base : une étiquette bouge, un digest non (construction
# reproductible). À changer AVEC FRANKEN_VERSION : Docker résout
# `étiquette@digest` par le seul digest, donc un digest oublié construit
# l'ancienne image. Le nouveau : `docker pull dunglas/frankenphp:<version>-php8-trixie`,
# puis `docker image inspect --format '{{index .RepoDigests 0}}'` sur la même étiquette.
ARG FRANKEN_DIGEST='@sha256:16459935c294791b28d6895cc4b155b99c0bdbb61c7cacc63ac96785db12ca57'
# Composer, épinglé de la même façon : `composer:latest` changeait d'installeur
# d'une construction à l'autre, sans que rien ne le signale. La version et le
# digest sont ceux du squelette du framework, et ceux qu'installe le monolithe du
# banc (`bench/legacy-symfony/bootstrap.sh`) : un test vérifie que les deux
# épinglages restent identiques.
ARG COMPOSER_VERSION='2.11.2'
ARG COMPOSER_DIGEST='@sha256:919efe8e62179c71dfd31fad035fd671fe7454211c6b2aa30a10af0ab4acedba'

FROM composer:${COMPOSER_VERSION}${COMPOSER_DIGEST} AS composer-bin

FROM dunglas/frankenphp:${FRANKEN_VERSION}-php${PHP_VERSION}-${OS}${FRANKEN_DIGEST} AS base

# Pas de FRANKENPHP_CONFIG : le mode worker est déclaré dans la Caddyfile,
# qui est la seule à être lue dès lors qu'on en fournit une.
ENV APP_ENV=prod \
    SERVER_NAME=":80" \
    WORKER_COUNT=4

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
RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libyaml-dev libpq-dev \
    && install-php-extensions opcache intl yaml redis pdo_pgsql \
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

COPY --from=builder --link /app/vendor /app/vendor
COPY --from=builder --link /app/src /app/src
COPY --from=builder --link /app/config /app/config
COPY --from=builder --link /app/public /app/public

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
