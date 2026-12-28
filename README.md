# 🛡️ EcoShield Gateway

**Passerelle d'API FinOps pour monolithes PHP legacy.**
_Moderniser, sécuriser et réduire la facture d'hébergement — sans réécrire l'application._

[![Licence MIT](https://img.shields.io/badge/licence-MIT-green.svg)](./LICENSE)
[![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777bb4.svg)](https://www.php.net/)
[![FrankenPHP](https://img.shields.io/badge/runtime-FrankenPHP%20worker-blue.svg)](https://frankenphp.dev/)
[![Mesures](https://img.shields.io/badge/mesures-rapport%20reproductible-blue.svg)](./BENCHMARK_RESULTS.md)

---

## 🎯 Le problème : le mur de la dette

Une application PHP traditionnelle (Nginx + PHP-FPM) **reconstruit son framework à chaque requête
HTTP**. Conteneur d'injection, routeur, configuration, autoloading : tout est rejoué, puis jeté.

Sous charge, la conséquence est financière avant d'être technique. La mémoire consommée croît avec le
nombre de requêtes simultanées — **+1.31 Mio par requête concurrente, mesurés** sur un Symfony 5.4
de production (§ Résultats) —
ce qui oblige à surdimensionner les serveurs pour absorber les pics : Black Friday, campagne
marketing, pic saisonnier. Le reste de l'année, cette capacité est payée sans être utilisée.

Les deux issues habituelles sont mauvaises :

| Option | Coût | Risque |
|---|---|---|
| Surdimensionner l'infrastructure | Récurrent, et croissant avec le trafic | Aucun gain fonctionnel en contrepartie |
| Réécrire l'application | Engagé en totalité avant le premier bénéfice | Élevé — aucun gain tant que le périmètre existant n'est pas reproduit à l'identique |

**EcoShield propose une troisième voie**, incrémentale et réversible.

---

## 💡 La solution : le pattern « Strangler Fig »

EcoShield se déploie **en amont** de l'application existante, qui n'est pas modifiée. Construit sur
le framework [Waffle-Commons](https://github.com/waffle-commons) (PHP 8.5 strict, exécuté en mémoire
résidente via FrankenPHP), il intercepte le trafic entrant et le traite en trois temps :

```
                    ┌──────────────────────────────────────┐
   Trafic  ──────►  │           EcoShield Gateway          │
                    │        (FrankenPHP, mode worker)     │
                    ├──────────────────────────────────────┤
                    │ 1. RESCUE  route reprise ──► réponse │  3.82 ms
                    │ 2. SHIELD  cache partagé  ──► réponse│  1.51 ms
                    │ 3. PROXY   tout le reste             │
                    └───────────────────┬──────────────────┘
                                        ▼
                            ┌───────────────────────┐
                            │  Monolithe Symfony    │ 19.90 ms
                            │  (Nginx + PHP-FPM)    │  intact, non modifié
                            └───────────────────────┘
```

_Lectures en base indexée, à 100 req/s tenus des deux côtés ; la même requête sur la même ligne de la
même base, le monolithe ouvrant une connexion à chaque requête. Le chemin SHIELD sert depuis le cache et
n'atteint pas le monolithe (mesuré sous endurance, 300 req/s)._

1. **Interception (Rescue).** Les routes critiques ou coûteuses sont reprises une à une et servies
   nativement depuis le worker, sans jamais atteindre le monolithe. Reprendre une route consiste à en
   ajouter une dans la passerelle : **ni le routage du legacy ni les URL vues par les clients ne
   changent.**
2. **Proxy transparent.** Tout le trafic non repris est relayé vers l'application existante, en flux,
   sans mise en mémoire tampon du corps des messages.
3. **Bouclier (Shield).** Les réponses mutualisables du legacy sont mises en cache, ce qui décharge
   la base de données sous-jacente — le poste le plus difficile à dimensionner.

La migration est donc **progressive, mesurable et réversible** : chaque route reprise est un gain
constaté, et retirer la passerelle rétablit l'état initial.

---

## 📊 Résultats mesurés

Ces chiffres ne sont pas des objectifs : ils sortent du banc versionné dans [`bench/`](./bench),
rejouable en une commande. Le protocole complet — **y compris ce que ce banc ne permet PAS de
conclure** — est dans **[`BENCHMARK_RESULTS.md`](./BENCHMARK_RESULTS.md)**.

**Le sujet de comparaison est un vrai monolithe Symfony 5.4 LTS**, sur PHP 8.3 avec opcache, lisant
la même ligne de la même base PostgreSQL que la passerelle, avec la même requête. Deux choses séparent
les deux camps : le framework, qui reste en mémoire d'un côté et se reconstruit à chaque requête de
l'autre ; et la connexion à la base, que le worker garde ouverte et que PHP-FPM rouvre à chaque requête,
son réglage par défaut.

| Indicateur | Mesure | Lecture |
|---|---|---|
| **Latence, lecture en base** à 100 req/s tenus des deux côtés | **3.82 ms** contre 19.90 ms | **÷5.2** |
| **Débit maximal** (2 vCPU par camp) | **~1 165 req/s** contre ~111 req/s | **×10.5** |
| **Croissance mémoire** | **+0.0015 Mio** par requête concurrente, contre **+1.31 Mio** pour PHP-FPM | empreinte plate contre linéaire |
| **Stabilité dans le temps** | **+0.00 Mio/h (±0.03)** sur 3 h et 3 239 963 requêtes, **0 erreur** | fuite exclue au-delà de ~0.7 Mio/jour |
| **Latence sous endurance** | p95 **1.74 ms**, p99 **2.05 ms** sur 3 h à 300 req/s | budget de 15 ms tenu avec un facteur 8,6 |

_Les deux premières lignes valent contre un monolithe qui ouvre une connexion PostgreSQL à chaque requête.
Un monolithe qui la garde ouverte (`persistent: true` dans Doctrine) réduit les deux écarts : la campagne de
la `0.3.0` le mesure à côté de l'autre._

Sous saturation, l'écart change de nature : au-delà de 200 req/s demandés, le monolithe en sert
toujours ~111 et sa latence passe de 20 ms à **14 secondes**, quand la passerelle tient 800 req/s à
2.59 ms sans perdre une requête. Aucun des deux ne rend d'erreur HTTP — PHP-FPM met en file.

### Ce que ces chiffres ne disent pas

Un banc qui ne publie que ses bons résultats n'est pas un banc. Cinq réserves, toutes documentées :

- **En dessous d'environ 44 requêtes simultanées, la passerelle coûte PLUS cher** en mémoire qu'un
  PHP-FPM : 84.8 Mio contre 37.7 Mio à 8 requêtes en vol, soit 2,2× plus. Un worker résident garde le
  framework en mémoire en permanence, là où le monolithe ne garde rien. **EcoShield est pertinent
  pour un trafic soutenu, pas pour une application peu sollicitée** — et le seuil se mesure, il ne
  se devine pas.
- **L'écart n'est pas seulement le coût du framework, et un réglage du monolithe le réduit.** Chaque
  processus PHP-FPM ouvre SA connexion PostgreSQL à chaque requête, là où le worker en réutilise une du
  pool, et ce coût pèse lourd dans le résultat. C'est le réglage par défaut, pas une limite du monolithe :
  s'il garde sa connexion ouverte, des essais hors campagne voient disparaître l'essentiel de l'écart de
  latence sur cette lecture, et une bonne part de l'écart de débit. Cette page disait le contraire
  jusqu'en décembre 2026.
- **Ces chiffres remplacent ceux publiés précédemment, et les contredisent dans les deux sens.** Le
  monolithe de démonstration d'alors était un stand-in synthétique, sans opcache et portant une
  attente simulée de 15 ms : environ cinq fois plus lent qu'un Symfony réel correctement réglé. Les
  écarts de latence annoncés (÷13.8) étaient flattés d'autant ; l'économie mémoire, elle, était
  sous-estimée. Le détail est dans [`BENCHMARK_RESULTS.md`](./BENCHMARK_RESULTS.md).
- **La fenêtre d'endurance de 3 h contient un recyclage de worker.** Elle établit l'absence de dérive
  sur la fenêtre, pas sur une durée de vie continue de worker de 3 h.
- **Le plafond de débit est mesuré sur une machine partagée.** Le générateur de charge tourne
  nativement sur l'hôte et les conteneurs sont bornés en CPU, mais ils se partagent le même
  silicium. Le banc refuse mécaniquement de publier toute marche où le générateur n'a pas tenu sa
  cadence — aucune ne l'a été ici — ce qui rend les chiffres exploitables sans les rendre absolus.
- **Ces chiffres sont ceux de la `0.1.1`**, construite sur `waffle-commons` `0.1.0-beta6` : sans
  limiteur de débit, sans reprises ni disjoncteur, sans Shield sur la route reprise. Le banc garde
  cette configuration pour que sa méthode reste rejouable (`config/app_bench.yaml`). En `0.1.1`,
  chaque GET relayé partait en outre avec un corps vide en `chunked` et une poignée de main
  `Expect: 100-continue` (corrigé en `0.2.0`) ; les chiffres du chemin proxyfié en portent le coût.
  La campagne de la `0.3.0` remesurera la passerelle dans sa configuration de production.

---

## 🏢 Positionnement — pour qui, et quand

**EcoShield s'adresse à une application PHP en production, rentable, que personne ne veut réécrire.**

**Pertinent si :**
- le trafic est soutenu (au-delà de ~20 requêtes simultanées en pointe) ;
- la facture d'hébergement est dimensionnée par les pics ;
- quelques routes concentrent l'essentiel du coût (recherche, catalogue, API mobile) ;
- une réécriture est exclue à court terme — pour des raisons de risque, de budget ou de calendrier.

**Peu pertinent si :**
- l'application est peu sollicitée : le worker résident coûterait plus qu'il n'économise ;
- le goulet est la base de données seule et le cache HTTP n'y change rien ;
- la réécriture est déjà lancée et financée.

**Trajectoire type d'un engagement :**

| Étape | Objet | Livrable |
|---|---|---|
| **1. Audit** | Mesurer l'existant, identifier les routes coûteuses | Rapport chiffré, courbe mémoire, routes candidates |
| **2. Pilote** | Passerelle en proxy + 1 à 2 routes reprises | Gain constaté en préproduction |
| **3. Déploiement** | Mise en production progressive, reprise route par route | Mesure de l'écart avant/après sur les routes reprises |
| **4. Exploitation** | Nouvelles reprises au fil du besoin | Dette contenue, pas éliminée — assumé |

---

## 🏗️ Architecture technique

| Brique | Choix | Raison |
|---|---|---|
| Moteur HTTP | **FrankenPHP 1.14.3** (Caddy 2.11.9), PHP 8.5.14 | Mode worker : le framework reste en mémoire entre les requêtes |
| Framework | **[Waffle-Commons](https://github.com/waffle-commons) `0.1.0-beta7`** (`0.2.0`) | PHP 8.5 strict, sans dette, audité |
| Standards | **PSR-7 / PSR-15 / PSR-16 / PSR-17 / PSR-18** | Aucun couplage propriétaire : le proxy accepte tout client conforme |
| Résilience | **Limiteur de débit, reprises, disjoncteur** (`waffle-commons` NET-01/02/03) | État partagé dans Redis entre workers et instances |
| Cache | **PSR-16** (Redis en production) | Partagé entre workers et entre instances ; une panne de Redis le contourne |
| Exploitation | **Sondes, arrêt propre, métriques Prometheus** (`waffle-commons` OPS-01/02, OBS-01) | Une instance se retire du répartiteur avant de s'arrêter, et dit ce qu'elle fait |
| Qualité | **Mago** 0 diagnostic · **236 tests, 100 %** · **igor-php 0 KO** | Portes bloquantes, pas indicatives |

**La passerelle ne passe que par la surface publique du framework.** Le proxy et le Shield ne
connaissent que des interfaces PSR et des contrats `waffle-commons/contracts` ; les fabriques
assemblent des classes publiées. Aucune ne va chercher une classe interne d'un composant : c'est la
démonstration recherchée, une infrastructure réellement utile écrite contre une surface publique.

---

## 🚀 Démarrage

### Pré-requis

- Docker et Docker Compose
- PHP 8.5.14 ou plus récent en CLI (développement local uniquement)

```bash
git clone https://github.com/waffle-commons/ecoshield-gateway.git
cd ecoshield-gateway

composer install
docker compose up -d
```

La pile démarre trois rôles : la passerelle (`:8099`), un monolithe legacy de démonstration
(Nginx + PHP-FPM, qui reconstruit son framework à chaque requête) et Redis.

**Seule la passerelle publie un port.** Le monolithe n'est joignable qu'à travers elle — un amont
accessible en direct se contourne, et le bouclier ne protège alors plus rien. Le défaut démarre
l'image de **production** : la première commande du README doit lancer ce qui est réellement
déployé, pas un mode développement dont les traces et les performances ne ressemblent à rien de
livrable.

Le compose de production publie la passerelle sur toutes les interfaces : c'est son rôle. Les
surcharges de développement, du laboratoire, du banc et de mesure ne la publient que sur la boucle
locale (`GATEWAY_BIND`, par défaut `127.0.0.1`) ; une machine de mesure que joint un générateur de
charge la publie sur son interface privée (`GATEWAY_BIND=<adresse privée>`).

```bash
curl localhost:8099/__ecoshield/health   # sonde : la PASSERELLE seule, pas l'amont
curl localhost:8099/api/products/42      # route de démonstration : fermée par défaut, relayée au monolithe
curl -i localhost:8099/api/catalogue     # proxyfiée + cache (en-tête X-EcoShield-Cache)
```

### Le laboratoire Strangler Fig

La démonstration par défaut tourne devant un stand-in synthétique. Le **laboratoire** place la
passerelle devant le vrai monolithe Symfony 5.4 du banc, avec la base PostgreSQL que les deux camps
lisent. Le monolithe est versionné et s'installe depuis son verrou, et toutes les images sont
épinglées par digest : le laboratoire se reconstruit à l'identique.

```bash
bench/legacy-symfony/bootstrap.sh       # installe le monolithe depuis composer.lock
docker compose -f docker-compose.yml -f docker-compose.lab.yml up -d --build

curl -i localhost:8099/api/users/4d22fb9d-795f-469e-a357-6070878c2acb   # route reprise : MISS, puis HIT
docker compose -f docker-compose.yml -f docker-compose.lab.yml stop legacy-fpm
curl -i localhost:8099/api/orders/1     # 502 tant que le circuit est fermé, puis 503 immédiats
```

On y observe la route reprise derrière le Shield, une route proxyfiée mise en cache
(`/api/catalogue`), une route proxyfiée privée (`/api/orders/{id}`), le limiteur, et le disjoncteur
quand le monolithe tombe. Ce n'est pas un banc : aucune borne CPU, aucune mesure publiée.

### Les routes livrées

Une passerelle est faite pour qu'on y ajoute **ses** routes. Celles qui sont livrées sont donc peu
nombreuses, et leur statut est explicite — il faut savoir lesquelles retirer avant de déployer.

| Route | Statut | Comportement |
|---|---|---|
| `GET /healthz`, `GET /readyz` | **exploitation** | Les sondes de l'orchestrateur, vivacité et disponibilité (§ *Exploitation*). La passerelle y répond elle-même : elles ne sont jamais relayées. |
| `GET /waffle-metrics` | **exploitation, fermée par défaut** | Les métriques au format Prometheus, avec le jeton `METRICS_TOKEN`. Sans lui, un chemin comme un autre : relayé au monolithe. |
| `GET /__ecoshield/health` | **exploitation** | Rend compte de **la passerelle seule** : elle ne doit pas se déclarer malade parce que l'amont est tombé. |
| `GET /__ecoshield/memory` | **diagnostic, fermée par défaut** | Publie le tas PHP du worker. Ouverte uniquement si `ECOSHIELD_DIAGNOSTICS` est vrai ; répond 404 sinon. Publier son empreinte mémoire en permanence renseignerait un attaquant sur l'effet de ses requêtes. |
| `GET /api/products/{id}` | **démonstration, fermée par défaut** | Ouverte uniquement si `ECOSHIELD_RESCUE` est vrai (le banc, le laboratoire, `docker-compose.dev.yml`) ; fermée, la requête est relayée au monolithe comme toute autre. Route reprise à charge utile **statique**. Elle illustre le coût du chemin, pas un domaine métier. |
| `GET /api/users/{id}` | **démonstration, fermée par défaut** | Même drapeau que la précédente. Route reprise servant de la **vraie donnée**, via le pool relationnel, **derrière le Shield** : un hit ne touche pas la base. Elle lit une table `users` que **seul le jeu d'amorçage du banc** alimente : sans base configurée, le pool étant paresseux, elle répond **503**, jamais mis en cache, et le reste de la passerelle fonctionne normalement. |
| `{path}` *(toutes méthodes)* | **cœur du produit** | Attrape-tout de priorité minimale : Shield puis proxy vers le monolithe, par le client résilient (délais bornés, reprises des seules méthodes idempotentes, disjoncteur). C'est la route qui ne se retire pas. |

**Tout le trafic passe par le limiteur de débit** : 600 requêtes par minute et par adresse cliente
par défaut, puis `429` avec `Retry-After`. Les sondes et la page des métriques n'y comptent pas.

> **Les deux routes de démonstration sont à supprimer** quand vous reprenez vos propres routes.
> Elles existent pour que le banc et le laboratoire mesurent quelque chose de comparable, et pour
> montrer à quoi ressemble une reprise — l'une sans source de données, l'autre avec.

### Rejouer les mesures

Le banc s'exécute sur l'image de **production** — mesurer l'image de développement reviendrait à
mesurer un système de fichiers, ce que la première campagne a appris à ses dépens.

Les chiffres publiés viennent du harnais à **générateur natif** : k6 tourne sur l'hôte et non dans
un conteneur, et chaque conteneur est borné en CPU — sans quoi la VM Docker héberge à la fois les
sujets et le générateur, et la mesure décrit la contention de l'hôte plutôt qu'une architecture.

```bash
# Le monolithe Symfony du banc : versionné, installé depuis son verrou, un legacy
# volontairement figé (bench/legacy-symfony/README.md)
bench/legacy-symfony/bootstrap.sh

# La pile de mesure : conteneurs bornés, base amorcée, sonde mémoire ouverte
docker compose -f docker-compose.yml -f docker-compose.perf.yml \
               -f docker-compose.symfony.yml up -d --build

# Campagne complète : endurance + échelle + courbe mémoire + périmètre (~60 min)
bench/scripts/perf-run.sh full

# La même, sur une fenêtre de 3 h (~4 h). `caffeinate` empêche la veille de l'hôte de
# couper la fenêtre — c'est ce qui avait invalidé la campagne de 3 h précédente.
DURATION=3h caffeinate -i bench/scripts/perf-run.sh full
```

Chaque campagne écrit dans son dossier, `bench/results/<date>/`, et le script refuse d'en réécrire une.

k6 doit être installé **sur l'hôte** (`brew install k6`) : le lancer dans un conteneur sur macOS
ferait repasser la charge par la pile réseau de la VM, c'est-à-dire par le biais que ce harnais
corrige.

**Sur deux machines**, la pile est seule sur l'une, sans borne, comme chez un client qui loue un serveur ; k6
tourne sur l'autre et la joint par le réseau privé. La machine mesurée ne construit rien :

```bash
# Sur le générateur : les deux images, depuis le code versionné, puis leur envoi
bin/export-image.sh ~/export-passerelle
bench/legacy-symfony/image.sh ~/export-monolithe
docker save ecoshield-gateway:prod-export ecoshield-legacy:prod | ssh ubuntu@10.0.0.10 docker load

# Sur la machine cliente : la pile, publiée sur son adresse privée
GATEWAY_IMAGE=ecoshield-gateway:prod-export LEGACY_IMAGE=ecoshield-legacy:prod \
GATEWAY_BIND=10.0.0.10 LEGACY_BIND=10.0.0.10 \
docker compose -f docker-compose.yml -f docker-compose.perf.yml -f docker-compose.symfony.yml \
               -f docker-compose.client.yml up -d

# Sur le générateur : la campagne. Les relevés de la machine cliente passent par SSH
CLIENT=ubuntu@10.0.0.10 TARGET=http://10.0.0.10:8099 LEGACY_TARGET=http://10.0.0.10:8098 \
  DURATION=3h bench/scripts/perf-run.sh full
```

Le rapport lit le processeur des deux machines à chaque marche de l'échelle : une marche où le générateur dépasse
80 % ne dit rien de la passerelle, et il l'écrit. [Ember](https://github.com/alexandre-daubois/ember) consigne en
plus l'état des threads de FrankenPHP toutes les 5 secondes (`perf-ember.jsonl`), pour expliquer une marche.

L'endurance, 72 heures puis quatre semaines, a sa propre pile et son propre outil :
[`bench/soak/README.md`](./bench/soak/README.md).

Le harnais historique (`./bench/ladder.sh`, `./bench/soak.sh`, k6 dans le réseau compose) reste en
place : il a produit [`bench/BENCH-RESULT.md`](./bench/BENCH-RESULT.md), et le conserver permet de
vérifier les erreurs de méthode qu'il a coûtées plutôt que de les réécrire.

Pour développer, la surcharge inverse monte les sources depuis l'hôte :

```bash
docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d
```

### Configuration

Le déploiement passe par l'environnement (voir [`.env.example`](./.env.example)) :
`UPSTREAM_URL` (le monolithe à protéger), `CACHE_ADAPTER` et `REDIS_DSN` (Shield, disjoncteur et
limiteur), `TRUSTED_PROXIES` (les proxys devant la passerelle : **à renseigner derrière un
répartiteur de charge**, sinon tous les clients partagent un seau), `WORKER_COUNT` (16), `MAX_REQUESTS`,
et pour la route reprise `DB_*`, dont `DB_PING_FRESHNESS_MS` et les délais d'une base arrêtée, lente ou
injoignable (`DB_CONNECT_TIMEOUT`, `DB_STATEMENT_TIMEOUT_MS`, `DB_TCP_USER_TIMEOUT_MS`). Pour l'exploitation :
`READINESS_REQUIRED`, `METRICS_TOKEN`, `CADDY_SHUTDOWN_DELAY` et `CADDY_GRACE_PERIOD` (ci-dessous).

Le monolithe reçoit dans `X-Forwarded-For` l'adresse du pair que la passerelle a vu, précédée de la
chaîne reçue **seulement** quand ce pair est l'un des `TRUSTED_PROXIES` ; d'un autre pair, la chaîne
envoyée par le client est écartée. Pour connaître le client, le monolithe lit donc cette chaîne de
droite à gauche et retient la première adresse qui n'est pas l'un de ces proxys.

Les réglages de comportement vivent dans [`config/app.yaml`](./config/app.yaml), commentés :
quota du limiteur (`waffle.security.rate_limit.*`), délais, reprises et disjoncteur
(`waffle.http_client.*` — les clés du framework), durée de vie et taille maximale du Shield
(`gateway.shield.*`), Shield sur la route reprise (`gateway.rescue.cache`).

### Exploitation : sondes, arrêt propre, métriques

**Deux sondes.** `/healthz` dit que le worker répond : c'est la sonde de vivacité. `/readyz` dit que
l'instance peut recevoir du trafic : c'est celle du répartiteur.

```bash
curl localhost:8099/healthz      # {"status":"ok"}
curl localhost:8099/readyz       # {"status":"ok"}, ou 503 pendant l'arrêt
```

**Aucune dépendance n'est indispensable par défaut, et `/readyz` n'en interroge alors aucune.** La
passerelle relaie sans Redis ni base, et toutes les instances les partagent : une panne, ou une simple
lenteur, les retirerait toutes du répartiteur à la fois. Un déploiement qui ne se passe pas de l'une
d'elles la déclare : `READINESS_REQUIRED=cache` (Redis), `db.pool` (la base), ou les deux séparées par
une virgule. `/readyz` l'interroge alors à chaque appel, et donne son état au porteur du jeton
`METRICS_TOKEN`.

**Un arrêt qui ne perd aucune requête.** À `SIGTERM`, `/readyz` répond 503 pendant
`CADDY_SHUTDOWN_DELAY` (5 s dans le compose) alors que la passerelle sert encore : le répartiteur la
retire. Les ports ferment ensuite, et les requêtes en cours ont `CADDY_GRACE_PERIOD` (25 s) pour finir.
L'orchestrateur attend donc plus longtemps que la somme des deux avant de tuer le conteneur : 35 s
(`stop_grace_period`) dans le compose. Il faut au moins deux instances derrière un répartiteur qui suit
`/readyz` ; redémarrer la seule instance reste une coupure.

Sous Kubernetes, le hook `preStop` fait la bascule avant `SIGTERM`, et `CADDY_SHUTDOWN_DELAY` reste à
`0s` :

```yaml
terminationGracePeriodSeconds: 35
containers:
  - name: gateway
    livenessProbe: { httpGet: { path: /healthz, port: 80 } }
    readinessProbe: { httpGet: { path: /readyz, port: 80 }, periodSeconds: 5, timeoutSeconds: 3, failureThreshold: 1 }
    lifecycle:
      preStop: { exec: { command: ['sh', '-c', 'touch /tmp/waffle-draining && sleep 5'] } }
```

**Quand le monolithe tombe.** Le circuit s'ouvre après dix échecs d'affilée, ou quand la moitié des appels échoue
sur 10 secondes (`waffle.http_client.breaker.*`). Les routes relayées répondent alors 503 tout de suite, les routes reprises
continuent, et le Shield sert chaque réponse jusqu'à la fin de sa durée de vie. Jusqu'à cette ouverture, chaque
requête relayée garde un worker pendant qu'elle attend, et ce sont ces workers qui manquent aux routes reprises.
Mesuré sur un portable, avec deux instances de 16 workers et une requête sur dix relayée :

| Panne | Débit | Routes reprises en échec | Routes reprises au-delà de 0,5 s |
|---|---|---|---|
| Machine arrêtée (3 essais) | 200 req/s | aucune | aucune |
| Machine arrêtée (3 essais) | 400 req/s | aucune | aucune |
| Monolithe **figé**, qui accepte la connexion et se tait (2 essais) | 200 req/s | 795 à chaque essai, pendant 10 s | 162 et 149 |

- **Un monolithe figé coûte plus cher**, parce que chaque worker qui l'attend est pris jusqu'à `total_timeout_ms`
  (10 s) : le circuit ne s'ouvre qu'aux premiers délais dépassés. Ramener ce délai à la durée de la page la plus
  lente du monolithe, et `budget_ms` avec lui, raccourcit d'autant la coupure.
- **Garder au moins 10 workers**, toutes instances comprises, ou baisser `minimum_calls` à leur nombre : un
  monolithe figé ne donne qu'un échec par worker et par délai, et le circuit ne s'ouvrirait jamais.
- **Un monolithe distant** demande plus que les 250 ms de `connect_timeout_ms` : environ quatre allers-retours, avec
  la négociation TLS.

**Les métriques.** `/waffle-metrics` les donne au format Prometheus, pour toute l'instance : les
compteurs vivent dans la mémoire partagée d'APCu, que tous les workers lisent. La page est fermée tant
que `METRICS_TOKEN` est vide (`openssl rand -hex 32` ; un jeton faible refuse le démarrage).

| Métrique | Ce qu'elle dit |
|---|---|
| `waffle_http_requests_total{method,status}` | Le trafic, sous le statut que le client a reçu. Les sondes et cette page n'y comptent pas |
| `waffle_http_request_duration_seconds{method}` | La durée de traitement : somme et nombre |
| `ecoshield_shield_responses_total{verdict}` | Les réponses par verdict du Shield. `HIT` : servies sans le monolithe |
| `waffle_circuit_state{circuit}`, `waffle_circuit_transitions_total{circuit,to}` | Le disjoncteur de l'amont : son état, et chaque changement |
| `waffle_ratelimit_denials_total{mode}` | Les refus du limiteur |
| `waffle_circuit_storage_errors_total`, `waffle_ratelimit_storage_errors_total` | Redis injoignable : le disjoncteur et le limiteur laissent alors passer |
| `waffle_memory_usage_bytes`, `waffle_memory_peak_bytes`, `waffle_gc_*` | Le worker qui répond, et lui seul |

---

## 🗺️ État et périmètre

**Alpha (`0.2.0`)**, sur les paquets `waffle-commons` `0.1.0-beta7` publiés : les trois piliers, plus
la limitation de débit, les reprises et le disjoncteur du framework, éprouvés dans le laboratoire
(panne du monolithe, panne de Redis, rafales).

**Dans la `0.3.0` (bêta), en préparation :** les sondes `/healthz` et `/readyz`, l'arrêt propre et les
métriques sont là. Reste la campagne FinOps complète, dans la configuration de production.

**Volontairement absent, et documenté comme tel :** passthrough WebSocket, répartition sur
plusieurs amonts, authentification de bord.

Le détail des choix, et ce que la passerelle ne couvre pas, est dans [`SECURITY.md`](./SECURITY.md).

---

## 📚 Documentation

| Document | Contenu |
|---|---|
| [`BENCHMARK_RESULTS.md`](./BENCHMARK_RESULTS.md) | **Campagne de référence** : endurance 3 h, échelle de débit, courbe mémoire, périmètre — avec les limites et les pièges de méthode |
| [`bench/BENCH-RESULT.md`](./bench/BENCH-RESULT.md) | Campagne beta6, antérieure — conservée pour la traçabilité des chiffres qu'elle a publiés et des erreurs qu'elle a consignées |
| [`SECURITY.md`](./SECURITY.md) | Posture de sécurité, signalement de vulnérabilité |
| [`CONTRIBUTING.md`](./CONTRIBUTING.md) | Portes de qualité, conventions, cycle de contribution |
| [`CHANGELOG.md`](./CHANGELOG.md) | Historique des versions |

---

## 📄 Licence

**MIT** — voir [`LICENSE`](./LICENSE). Librement auditable, modifiable et intégrable dans une
infrastructure d'entreprise propriétaire, sans obligation de publication des modifications.
