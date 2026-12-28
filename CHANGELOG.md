# Journal des modifications — EcoShield Gateway

Toutes les évolutions notables de ce projet sont consignées ici.
Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet applique le
[versionnage sémantique](https://semver.org/lang/fr/).

EcoShield est une **application autonome**, versionnée et publiée indépendamment du framework
qu'elle consomme. Son numéro de version décrit **la passerelle et rien d'autre** : il ne recopie pas
celui de `waffle-commons`, parce qu'une version doit parler de l'artefact qu'elle étiquette. Une
publication du framework ne provoque donc pas de version ici, et réciproquement.

La version du framework sur laquelle chaque release a été construite et vérifiée est indiquée dans
l'entrée correspondante, et fait foi dans `composer.json`.

La trajectoire suit la maturité de la passerelle, pas le calendrier du framework :

| Version | Étape | Framework de référence |
|---|---|---|
| `0.1.0` | Preuve de concept | `0.1.0-beta6` |
| `0.2.0` | Alpha — bac de test Strangler Fig | `0.1.0-beta7` |
| `0.3.0` | Bêta — campagne FinOps complète | `0.1.0-beta8` |
| `1.0.0` | Production, après la période de soak | `1.0.0` |

---

## [Non publié]

En cours de construction sur `waffle-commons` `0.1.0-beta8`, avant sa publication
(`bin/framework-local.sh`).

### Ajouté

- **Les sondes de l'orchestrateur** : `/healthz` (le worker répond) et `/readyz` (l'instance peut recevoir du
  trafic). Aucune dépendance n'est indispensable par défaut, et aucune n'est alors interrogée : la passerelle
  relaie sans Redis ni base, et une dépendance que toutes les instances partagent les retirerait toutes à la fois.
  `READINESS_REQUIRED` nomme celles dont un déploiement ne se passe pas (`cache`, `db.pool`).
- **L'arrêt propre** : à `SIGTERM`, `/readyz` répond 503 pendant `CADDY_SHUTDOWN_DELAY` (5 s dans le compose)
  avant que les ports ne ferment, puis les requêtes en cours ont `CADDY_GRACE_PERIOD` (25 s) pour finir. Docker
  attend 35 s avant de tuer le conteneur. Sous Kubernetes, le hook `preStop` crée `/tmp/waffle-draining`
  (`README.md`).
- **Les métriques, au format Prometheus** : `/waffle-metrics` donne le trafic sous le statut que le client a
  reçu, les verdicts du Shield, l'état du disjoncteur de l'amont, les refus du limiteur et la mémoire du worker.
  Fermée par défaut : `METRICS_TOKEN` l'ouvre, et le rapport détaillé de `/readyz` avec elle. L'image embarque
  APCu, dont la mémoire partagée porte les compteurs.
- **`CADDY_GLOBAL_OPTIONS`** ajoute des options globales à Caddy sans changer l'image : une mesure y met
  `metrics` pour lire la file d'attente de FrankenPHP.
- **`bin/export-image.sh`** construit et contrôle l'image de production sur un framework non publié : la liste
  des paquets vient du `composer.json`, plus de la documentation.
- **La pile d'endurance** (`bench/soak/`) : deux passerelles durcies comme en production derrière un
  répartiteur, le monolithe Symfony, Redis et PostgreSQL. L'outil du monorepo la conduit, avec ses pannes
  (monolithe, Redis, base, connexions épuisées, redémarrage progressif), et signale toute requête qu'une panne ne
  devait pas toucher. `bench/legacy-symfony/image.sh` construit l'image du monolithe depuis le code commité.
- **La campagne de mesure sur deux machines** : `CLIENT=utilisateur@machine bench/scripts/perf-run.sh full` charge la
  pile depuis une autre machine et relève la première par SSH. `docker-compose.client.yml` y lance les images déjà
  construites, sans borne de processeur ni de mémoire, avec le pool livré. Chaque marche de l'échelle a sa
  préchauffe, exclue des chiffres, et le processeur des deux machines : le rapport y lit laquelle a cédé. Ember y
  consigne l'état des threads de FrankenPHP. Une campagne écrit dans son propre dossier et n'en réécrit jamais une.
  Les outils ont leurs tests, en CI (`bench/tests/`).
- **Le monolithe qui garde sa connexion PostgreSQL ouverte**, troisième sujet de la campagne. `LEGACY_DB_PERSISTENT=1`
  règle `persistent` dans Doctrine, sur la même image ; sans elle, chaque requête ouvre une connexion, le réglage par
  défaut. `bench/scripts/perf-run.sh compare` lance l'échelle et la courbe mémoire seules, sur le sujet qu'on lui nomme.
  La campagne relève les connexions ouvertes au bout de chaque phase et celles que la base a refusées.
- **`FPM_MAX_CHILDREN`** règle le nombre d'enfants PHP-FPM du monolithe de démonstration (64 par défaut).
- **L'image de production sur un framework non publié** (D1 a) : l'étage `builder-export` du
  `docker/Dockerfile` installe les paquets `waffle-commons` depuis un export propre du monorepo (les commits
  qu'il enregistre, exportés par son `bench/scripts/clean-export.py`), le reste depuis `composer.lock`. L'image
  ne diffère que par là de celle du compose, qui reste le défaut, et porte les deux commits en étiquettes ; la
  surcharge `docker-compose.export.yml` lance la pile sur elle. Les mesures de la `0.3.0` et l'endurance de la
  beta8 tournent ainsi sur une image de production avant la publication du framework. Commandes :
  `CONTRIBUTING.md`.
- **La sonde Redis TLS du laboratoire** (GW-10) : `bench/scripts/redis-tls-probe.sh` démarre un Redis TLS
  jetable (l'image épinglée du compose, des certificats valables un jour) et y connecte les deux clients Redis
  de la passerelle depuis l'image de production, en six cas : le bon certificat, un mauvais nom, une CA
  inconnue, une CA privée face au seul magasin de l'image, la même CA ajoutée par une image dérivée, et un
  Redis en clair. `SECURITY.md` décrit le magasin de CA de l'image et les deux façons d'y faire connaître une
  CA privée.
- **La borne d'un client lent, dans `SECURITY.md`** (GW-11) : les en-têtes sont lus par Caddy avant qu'un
  worker ne soit pris (10 s) ; un corps envoyé lentement garde son worker jusqu'à 30 s, et aucun délai ne borne
  l'écriture de la réponse. Seize clients lents occupent donc les 16 workers de la production ; le limiteur,
  qui compte les requêtes et non les connexions, n'y change rien. Une borne déduite de la configuration, non
  mesurée : la limite par connexion revient au frontal.

### Sécurité

- S-A01-09.
- S-A08-01.
- S-A02-05.
- S-A03-04 (LOW, ecoshield-gateway).
- S-A04-06 (MEDIUM, ecoshield-gateway).
- M-gateway-03 (LOW, ecoshield-gateway).
- Deuxième audit : S-A03-01 (MEDIUM, skeleton), S-A08-01 (MEDIUM, routing), S-A09-01 (MEDIUM, runtime) et
  S-A09-02 (LOW, auth).
- S-A02-02 (MEDIUM, ecoshield-gateway).
- S-A02-03 (LOW, ecoshield-gateway).
- S-A02-10 (MEDIUM, ecoshield-gateway).
- S-A03-03 (MEDIUM, ecoshield-gateway).
- S-A02-06 (MEDIUM, ecoshield-gateway).
- S-A06-04 (LOW, ecoshield-gateway).
- S-A03-02 (LOW, ecoshield-gateway).
- **L'image tourne sur FrankenPHP 1.14.3 et PHP 8.5.14** (au lieu de 1.13.2 et de 8.5.12), avec Caddy 2.11.9
  et l'image de base toujours épinglée par digest. PHP 8.5.13 et 8.5.14 sont des versions de sécurité
  (2026-11-19 et 2026-12-17). FrankenPHP 1.13.3 à 1.14.3 corrige des failles du mode worker, où l'état d'une
  requête atteignait la suivante (GHSA-8qcf-v46r-g2mc, GHSA-75j9-f38w-7vc9, GHSA-8386-64gm-3m8q,
  GHSA-pmvg-8483-mw84 et GHSA-6ch7-hcgm-ch56). `PHP_VERSION` vaut désormais `8.5`, plus `8` : depuis
  FrankenPHP 1.14.0, l'étiquette `php8` désigne PHP 8.6.
- **`X-Forwarded-For` ne garde la chaîne reçue que d'un proxy de confiance** (`TRUSTED_PROXIES`) :
  d'un autre pair, le monolithe ne reçoit que ce pair. Derrière un répartiteur de charge, renseigner
  `TRUSTED_PROXIES` pour que sa chaîne arrive au monolithe.
- **La passerelle de production tourne sur une racine en lecture seule** : seuls `/tmp`, `/config`,
  `/data` et `var/` restent inscriptibles (tmpfs), sans escalade de privilèges ni autre capacité que
  celle de lier le port 80. La surcouche de développement lève ce durcissement ; les surcouches de
  mesure le gardent.
- **L'image ne donne à son utilisateur d'exécution que ce qu'il écrit** : `var/`, `/config` et `/data`.
  Le code (`vendor/`, `src/`, `config/`, `public/`) reste à root : même dans un conteneur lancé sans le
  compose, donc sans sa racine en lecture seule, cet utilisateur ne peut pas le réécrire. Un test le
  vérifie.
- **Le pool Redis de l'état partagé borne chaque lecture à une seconde** (RFC-023 §3.2) : sa fabrique
  redevient celle du squelette du framework.
- **Le client amont garde le garde SSRF du framework**, actif par défaut depuis `0.1.0-beta8` : seul
  l'amont configuré (`gateway.upstream`) en est exempté, par son nom ou, pour une adresse littérale, par
  la plage qui ne contient qu'elle. Toute autre adresse non publique est refusée avant la connexion.
- **Le disjoncteur ne compte plus que les pannes de l'amont** (502, 503, 504 et les échecs de
  transport ; `waffle-commons/http-client` `0.1.0-beta8`, S-A06-03) : un 500 que provoque un client
  n'ouvre plus le circuit pour tous les autres.
- **Le monolithe Symfony du banc est consigné comme legacy volontairement figé**
  (`bench/legacy-symfony/README.md`) : son verrou garde des avis de sécurité connus, acceptés pour le
  banc et le laboratoire seuls. Les surcharges de mesure ne le publient plus que sur la boucle locale
  (`LEGACY_BIND`, par défaut `127.0.0.1`), et un test vérifie que seule la passerelle est publiée
  au-delà.
- **La CI ne garde pas son jeton** : chaque `actions/checkout` porte `persist-credentials: false`, et le
  jeton du workflow ne fait que lire le dépôt (`permissions: contents: read`), comme dans les composants
  du framework. Un test le vérifie.
- **`SECURITY.md` décrit le Shield tel qu'il s'applique** : ce qu'il refuse de mutualiser, ce que sa
  clé distingue, sa durée de vie et son plafond de taille. Il énonce la limite acceptée : une réponse
  qui dépend d'un en-tête d'identité que le filtre ne reconnaît pas, ou de l'adresse du client, doit le
  déclarer (`Cache-Control: private` ou `no-store`, ou `Vary` sur cet en-tête).
- **Hors production, la passerelle n'est publiée que sur la boucle locale** : les surcharges de
  développement, du laboratoire, du banc et de mesure remplacent la publication de la base par
  `${GATEWAY_BIND:-127.0.0.1}`, et une machine de mesure règle `GATEWAY_BIND` sur son interface privée.
  Le compose de production ne change pas. Un test le vérifie.
- **`public/index.php` refuse de servir la passerelle avec `APP_ENV=test`** : cet environnement est
  réservé à la suite de tests, qui assemble la passerelle sans ce fichier, et il accepte le debug et une
  liste d'hôtes de confiance vide. Le contrôleur frontal s'arrête avant d'assembler quoi que ce soit
  (`FrontControllerGuard`, la même garde que celle du squelette du framework) ; un test lance le vrai
  fichier dans un processus à part.

### Modifié

- M-gateway-01 (LOW, ecoshield-gateway).
- M-gateway-10 (INFO, ecoshield-gateway).
- M-gateway-04 (LOW, ecoshield-gateway).
- M-gateway-02 (LOW, ecoshield-gateway).
- M-gateway-08 (INFO, ecoshield-gateway).
- M-gateway-09 (INFO, ecoshield-gateway).
- M-gateway-05 (LOW, ecoshield-gateway).
- M-gateway-07 (LOW, ecoshield-gateway).
- **`AppKernelFactory::create()` reçoit la racine et le registre d'environnement** que `public/index.php`
  a déjà construits, et ne relit plus ni `APP_ROOT`, ni `APP_CONFIG`, ni le `.env`, ni l'environnement
  du processus. Le test de fumée lui passe un registre explicite. La fabrique transmet la racine au
  kernel par la configuration (`waffle.paths.root`) : la constante `APP_ROOT` n'est plus définie, ni par
  `public/index.php`, ni par l'amorce des tests. L'assemblage tient en trois étapes (`buildContainer`,
  `buildMiddleware`, `buildKernel`).
- **Chaque refus du limiteur laisse un avertissement au journal** : le client, lu derrière les proxys de
  confiance (`TRUSTED_PROXIES`), l'adresse de la connexion, et le chemin avec les seuls noms des paramètres.
  Le journal du runtime s'ajoute à celui de la passerelle, sur le canal `core`.
- **Les routes viennent toujours du code**, plus du cache partagé : la passerelle démarre aussi sans Redis.
- **PHP 8.5.14 ou plus récent est exigé** (`^8.5.14`, au lieu de `^8.5`) : la version de sécurité de
  décembre 2026, celle de l'image.
- **La CI prend le Composer de l'image, par condensat**, et ses deux outils d'analyse par un script qui vérifie
  l'archive de la version avant de la lancer : igor-php 0.11.0 par `scripts/igor-pinned.sh`, Mago 1.61.0 (au lieu
  de 1.59.0) par `scripts/mago-pinned.sh`. `composer igor` et `composer mago` passent par eux aussi.
- **La route reprise `/api/users/{id}` ne répond 503 que pour une base indisponible** (l'exception de
  contrat du composant data, ou une erreur du pilote PDO), et le consigne en avertissement dans le
  journal, que le conteneur lui fournit désormais. Toute autre erreur remonte au gestionnaire d'erreurs.
- **Une requête que la base refuse répond 500, plus 503** : un SQLSTATE de classe 42 (la syntaxe, une table
  ou une colonne absente, les droits ; 42P01 compris) est un défaut du déploiement, pas une base
  indisponible. Il remonte au gestionnaire d'erreurs, qui le journalise avec sa trace et ne rend au client
  que le titre du statut.
- **Un DSN Redis qui porte un chemin, une query ou un fragment est refusé au démarrage** : rien de tout cela
  n'était lu, et un `redis://redis:6379/2` servait en silence la base 0. Une barre finale seule reste
  acceptée, et le message ne reprend jamais le DSN.
- **La taille du pool PDO n'est passée que réglée** (`DB_POOL_SIZE`) : absente ou fautive, le pool garde son
  propre défaut, que la passerelle ne recopie plus.
- **La passerelle répond elle-même à `/healthz` et à `/readyz`**, qui partaient vers le monolithe : un monolithe
  qui sert ces deux chemins ne les reçoit plus à travers elle.
- **Les sondes ne comptent pas dans le quota du trafic.** Quand `READINESS_REQUIRED` lui fait interroger une
  dépendance, `/readyz` a son propre seau (`waffle.security.rate_limit.probes.*` : 300 requêtes par minute, par
  source et par instance). La sonde du compose passe de `/__ecoshield/health` à `/healthz`.
- **Une base arrêtée, lente ou injoignable ne garde plus un worker** : la route reprise rend 503 quand une
  connexion ne s'ouvre pas en 2 s (`DB_CONNECT_TIMEOUT` ; PDO attendait 30 s), quand une requête dépasse 5 s
  (`DB_STATEMENT_TIMEOUT_MS`) ou quand la base n'acquitte plus un envoi pendant 5 s
  (`DB_TCP_USER_TIMEOUT_MS`). Une reprise dont une requête légitime dure plus longtemps relève la valeur. Une
  base figée qui acquitte encore les paquets reste sans borne : `SECURITY.md` donne la mesure et le remède.
- **Une machine arrêtée n'emporte plus les routes reprises avec elle.** Chaque requête relayée garde un worker
  jusqu'à l'ouverture du circuit : à 200 requêtes par seconde sur deux instances de 16 workers, un monolithe arrêté
  les gardait tous pendant 12 s. Le circuit s'ouvre maintenant après dix échecs d'affilée (`waffle-commons/data`), le
  disjoncteur juge sur 10 secondes au lieu de 60, et la connexion au monolithe a 250 ms au lieu d'une seconde. Dans la
  même mesure, à 200 comme à 400 requêtes par seconde, aucune route reprise n'échoue ni ne dépasse 0,5 s. Un monolithe
  distant demande un `connect_timeout_ms` plus long.
- **Un transfert qui a épuisé ses 10 secondes n'est plus repris** (`budget_ms` : 10 000 au lieu de 15 000) : il gardait
  son worker dix secondes de plus. Un monolithe figé, qui accepte la connexion et se tait, fait encore échouer les
  routes reprises pendant 10 s, au lieu de 23 : le `README.md` dit pourquoi, et quels délais régler.
- **L'image seule démarre 16 workers, comme le compose, au lieu de 4** (`WORKER_COUNT`). Avec moins de 10, un
  monolithe figé ne donnerait jamais assez d'échecs pour ouvrir le circuit. Un test tient ces valeurs ensemble.
- **`SECURITY.md` et le `README.md` décrivent la garde SSRF telle qu'elle est** depuis la mise à niveau : active,
  et l'amont configuré est le seul hôte exempté. Ils la disaient encore absente. La table des versions
  supportées suit la `0.2.0`, publiée.
- **Le Shield se répartit autour de `ResponseCache`** : `CachePolicy` (ce qui se mutualise), `CacheKey`
  (ce que la clé distingue), `CachedEntry` (la forme d'une entrée, seule vérification d'une valeur
  relue) et `CacheVerdict` (l'en-tête `X-EcoShield-Cache`). `store()` porte `#[\NoDiscard]` : son
  résultat est la réponse à émettre.
- **Le proxy confie la cible et la piste de transfert à deux collaborateurs** (`UpstreamTarget`,
  `ForwardedHeaders`) ; ses invariants restent vérifiés de bout en bout, chaque cas passant par
  `ProxyController::proxy()`.
- **Composer 2.11.2**, au lieu de 2.10.3, dans l'image et dans l'installation du monolithe du banc
  (`bench/legacy-symfony/bootstrap.sh`) : la version et le digest du squelette du framework. Un test
  vérifie que les deux épinglages restent identiques.
- **Redis et PostgreSQL prennent les images du squelette du framework** (`redis:7-alpine` et
  `postgres:17-alpine`, à ses digests) : dans la pile, le laboratoire, le banc et la CI. Un test vérifie
  que chaque image tirée d'un registre est épinglée par digest, et qu'elle porte le même partout.
- **Dependabot ne suit pas les images, par choix** : épinglées par digest sur celles du squelette du
  framework, elles se mettent à jour à la main, dans tous les fichiers à la fois (`CONTRIBUTING.md`
  décrit la marche à suivre). Un test vérifie que Dependabot ne suit que les actions et Composer.
- **Les reprises et le disjoncteur prennent les bornes des contrats `0.1.0-beta8`** : 1 à 10 tentatives,
  des délais de 1 à 60000 ms et un budget de 1 à 120000 ms (`base_delay_ms` ≤ `max_delay_ms` ≤
  `budget_ms`) ; 1 à 100 % d'échecs, 1 à 3600 s de fenêtre et de refroidissement, 1 à 10 appels
  d'essai. Une valeur hors bornes fait échouer le démarrage, pour le disjoncteur quand il est actif ;
  les valeurs livrées y tiennent, et `config/app.yaml` rappelle les bornes.
- **La porte Mago applique la règle Kan-defect**, à son seuil par défaut : le code la tenait déjà ; le test
  du compose, au-dessus, se répartit en trois classes (le durcissement, la publication, les images
  épinglées) autour d'une lecture commune des fichiers compose.

### Corrigé

- **Ce que mesure l'écart avec le monolithe** (`README.md`, `BENCHMARK_RESULTS.md`) : les deux pages l'attribuaient au
  mode worker, et disaient qu'un monolithe mieux réglé ne le rattraperait pas. C'est faux. Le monolithe mesuré ouvre une
  connexion PostgreSQL à chaque requête, le réglage par défaut ; s'il la garde ouverte, les écarts se réduisent
  nettement sur cette lecture. Les ÷5.2 et ×10.5 de la `0.1.1` restent exacts, avec cette condition désormais écrite à
  côté.
- **Le contrôle du cadrage des messages exige sa requête témoin** (`bench/scripts/perimeter-raw.sh`) : une passerelle
  muette, ou un mauvais port, passait pour « aucun désync », puisque zéro réponse n'en est pas un.
- **Le banc de mesure tourne de nouveau sur 4 threads PHP, 2 workers et 2 ordinaires** (GW-15) : depuis
  FrankenPHP 1.13, `num_threads` (`PHP_NUM_THREADS`) ne compte plus les workers, qui s'y ajoutent. La valeur 4
  de la campagne publiée (« 4 threads / 2 workers », vérifiée sur 1.12.2) faisait donc tourner 6 threads :
  `docker-compose.perf.yml` passe à 2. Le harnais relève désormais le pool qui tourne (`/frankenphp/threads` de
  l'API d'admin) et non la configuration déclarée, dans la fiche de la machine comme dans le rapport. La
  production (16 workers et les 4 threads ordinaires du défaut, soit 20 threads) ne change pas ; un test fige les
  deux piles.

### Vérifié

- **Les groupes de circuits du framework, à l'essai** (`CircuitBreakerClient::withCircuitGroup()`) : un
  test compose la pile de la passerelle, ses politiques et son stockage Redis, avec un groupe par préfixe
  de chemin, et la fait traverser par le proxy contre un vrai Redis. Les échecs d'un groupe n'ouvrent que
  son circuit : ses requêtes répondent 503 sans appeler le monolithe, les autres routes passent toujours.
  La passerelle garde un circuit par origine : c'est un essai, pas un changement de comportement.
- **L'image de l'export, construite et lancée** (2026-12-11, sur un ordinateur portable) : depuis le monorepo
  `8ec4f44` et la passerelle `4419c48`, Composer installe les quinze paquets `waffle-commons` en `0.1.0-beta8`
  et predis 3.8.0, comme l'arbre local qu'ont vérifié les tests ; l'image ne contient aucun chemin interdit
  (`clean-export.py check-image`, 14 590 entrées), et la pile de production répond sur sa sonde de santé.
- **Le pool de threads, relevé par l'API d'admin de Caddy** (2026-12-11, FrankenPHP 1.13.6, l'image de
  l'export) : la production tourne sur 20 threads (16 workers, 4 ordinaires) ; le banc de mesure sur 6 avant la
  correction, sur 4 après (2 workers, 2 ordinaires).
- **L'image de l'export et son pool de threads, sur FrankenPHP 1.14.3 et PHP 8.5.14** (2026-12-28, sur un
  ordinateur portable) : construite depuis le monorepo `72d312b` et la passerelle `3729f68`, l'image ne contient
  aucun chemin interdit (14 484 entrées), les deux piles répondent sur la sonde de santé, et le décompte n'a pas
  changé : 20 threads en production (16 workers, 4 ordinaires), 4 sur le banc de mesure (2 et 2).
- **Les sondes, l'arrêt propre et les métriques, sur l'image de production** (2026-12-28, sur un ordinateur
  portable ; monorepo `f89f877`, passerelle `136d4f3`, aucun chemin interdit dans 14 533 entrées) : `/healthz` et
  `/readyz` répondent 200 ; sans jeton, ou avec un mauvais, `/waffle-metrics` part au monolithe comme tout chemin ;
  120 requêtes parallèles réparties sur 16 workers sont comptées une à une. À `docker stop`, `/readyz` passe à 503
  pendant que le trafic est encore servi, les ports ferment après 5 s environ, un envoi de 10 s commencé avant
  l'arrêt reçoit son 200, et le conteneur sort en 0 après 7,4 s.
- **Une base figée, sur la même image** (2 workers, base suspendue) : ce que `SECURITY.md` rapporte sous « Une base
  figée n'est pas bornée ». L'effet du `query_timeout` d'un PgBouncer reste à mesurer.
- **La pile d'endurance, répétée avec ses cinq pannes** (2026-12-28, sur un ordinateur portable, images de
  production) : le redémarrage de Redis et le redémarrage progressif des deux instances ne perdent aucune requête.
  Le même redémarrage sans l'arrêt propre en perd 85 : le contrôle voit donc une perte. Le redémarrage de PostgreSQL
  fait échouer 10 requêtes et ses connexions épuisées 182, toutes sur la route qui lit la base.
- **Redis en TLS, par la sonde du laboratoire** (2026-12-11, l'image de l'export) : 6 cas sur 6 conformes, pour
  phpredis comme pour Predis. Le bon certificat et la CA ajoutée par une image dérivée passent ; un mauvais nom
  (« subjectAltName did not match »), une CA inconnue et une CA privée face au seul magasin de l'image
  (« certificate verify failed ») sont refusés, comme un Redis en clair, où la négociation TLS expire sans
  repli en clair. Le magasin de l'image : `/etc/ssl/certs/ca-certificates.crt` (148 certificats, Debian
  trixie, `ca-certificates` 20250419+deb13u1), `openssl.cafile` et `openssl.capath` non réglés.

---

## [0.2.0] — 2026-11

_Alpha, construite et vérifiée sur les paquets `waffle-commons` **`0.1.0-beta7`** publiés sur Packagist
(`composer.lock`), dans l'image de production._

### Ajouté

- **Client amont résilient** (`[NET-02]`, `[NET-03]` du framework) : le proxy passe désormais par
  `RetryingClient(CircuitBreakerClient(Client))` de `waffle-commons/http-client`.
  - **Délais bornés** : 1 s pour la connexion, 10 s au total par défaut, jamais infinis. Une réponse plus
    longue à transférer que le délai total est coupée.
  - **Reprises des seules méthodes idempotentes** (GET, HEAD, OPTIONS, PUT, DELETE), sur échec réseau ou
    429/502/503/504, avec un recul exponentiel à gigue complète. La passerelle ne rejoue jamais un POST ni
    un PATCH, quelle que soit la configuration : elle ignore la sémantique de l'amont, et une requête
    rejouée peut dupliquer une commande.
  - **Disjoncteur** dont l'état est partagé dans Redis par tous les workers et toutes les instances.
    Circuit ouvert, la passerelle répond **503** sans appeler le monolithe ; une panne de l'amont reste un
    **502**. Redis indisponible, le disjoncteur laisse passer, avec un avertissement dans le journal.
  - Réglages dans `config/app.yaml`, sous `waffle.http_client.*` : les clés du squelette du framework.
- **Limitation de débit de tout le trafic** (`[NET-01]`) : un seau à jetons par IP cliente, partagé dans
  Redis. Par défaut 600 requêtes par minute, rafales comprises ; au-delà, **429** avec `Retry-After` et
  les en-têtes `RateLimit-*`.
  - Le limiteur se place après le contrôle d'hôte, si bien qu'un `Host` forgé ne consomme aucun jeton, et
    avant le routage : un client au-delà de son quota n'atteint ni le Shield, ni la base, ni le monolithe.
  - L'adresse n'est lue dans `X-Forwarded-For` que derrière les proxys de `TRUSTED_PROXIES`. Un en-tête
    forgé par le client n'ouvre pas de nouveau seau.
  - Redis indisponible, le trafic passe (`on_storage_failure: open`), avec un avertissement dans le journal.
- **Le Shield sert aussi la route reprise** `/api/users/{id}` (`gateway.rescue.cache`) : un hit ne touche
  pas la base, et une réponse 503 (base indisponible) n'est jamais mise en cache.
- **Laboratoire Strangler Fig** (`docker-compose.lab.yml`) : la passerelle devant le vrai monolithe
  Symfony 5.4 du banc, avec la base PostgreSQL que les deux camps lisent. On y observe la route reprise
  derrière le Shield, une route proxyfiée mise en cache, une route proxyfiée privée, le limiteur, et le
  disjoncteur quand le monolithe tombe. Aucune borne CPU : c'est un terrain d'essai, pas une mesure.
- **Le monolithe de banc est versionné et s'installe depuis son verrou.** `bench/legacy-symfony/app/` est
  suivi, sans `vendor/`, `var/` ni `.env`. `bootstrap.sh` installe ses dépendances depuis `composer.lock`,
  avec des images PHP 8.3 et Composer épinglées par digest. Jusqu'ici, le script recréait le monolithe à
  chaque exécution (`create-project`, `composer require` sans contrainte, recettes Flex lues sur le
  réseau, installeur Composer exécuté sans vérification de signature). C'est le monolithe que la campagne
  0.1.1 a mesuré (Symfony 5.4.45, doctrine/dbal 4.4.4) ; les stubs, désormais redondants, disparaissent.
- **`bin/framework-local.sh`** : construire la passerelle sur une version non publiée de
  `waffle-commons`, depuis le monorepo, sans rien versionner (procédure dans `CONTRIBUTING.md`). C'est
  ainsi que l'alpha a été construite et vérifiée sur `0.1.0-beta7` avant sa publication ; la `0.2.0`
  elle-même est construite sur les paquets publiés.

### Modifié

- **Documentation de l'alpha.**
  - README : architecture, laboratoire, routes, configuration, état du projet.
  - `SECURITY.md` : limiteur, résilience amont, panne de Redis, cadrage des messages.
  - `BENCHMARK_RESULTS.md` : une note de portée en tête dit que ses chiffres sont ceux de la `0.1.1`.
  - Le README ne prétend plus que la passerelle n'importe que des interfaces PSR : c'était faux depuis
    la `0.1.0`, ses fabriques assemblent des classes publiées du framework. Ce qui tient, et qu'il dit
    désormais, c'est qu'elle ne passe que par la surface publique.
- **Sonde du pool espacée** (`[CARRY-01]` du framework) : une connexion qui a fait ses preuves depuis
  moins de 500 ms est prêtée sans `SELECT 1`, soit un aller-retour de moins par lecture reprise
  (`DB_PING_FRESHNESS_MS` ; 0 rétablit la sonde à chaque emprunt).
- **Banc : `APP_ENV=bench` charge `config/app_bench.yaml`**, qui ne coupe que ce qui fausserait une mesure.
  Le limiteur est coupé, parce que k6 tire depuis une seule adresse. Le Shield de la route reprise l'est
  aussi, pour que la lecture comparée reste la même requête des deux côtés. `MAX_REQUESTS` passe à
  10 000 000 : la campagne 0.1.1 contenait un recyclage de worker.

- **`ext-redis` est requis** : l'état partagé du disjoncteur et du limiteur passe par le pool phpredis de
  `waffle-commons/data`. Les tests du pool, du disjoncteur et du limiteur tournent contre un vrai Redis
  (`ECOSHIELD_TEST_REDIS_DSN`), et la CI démarre le sien, à la même image et au même digest que la pile.
- **Chaîne d'outils alignée sur l'écosystème beta7** : `carthage-software/mago` `^1.59` (1.59.0),
  `igor-php/igor-php` `^0.10.1` et PHPUnit 12.5.43. La CI épingle l'auditeur igor en **0.10.1**, avec la
  vérification stricte de l'écosystème : binaire en cache supprimé, puis correspondance exacte de la ligne
  de version. L'ancien contrôle `grep -qF` pouvait valider la bannière de téléchargement au lieu du binaire
  réellement exécuté.
- **Actions GitHub alignées sur le modèle de composant** : `actions/checkout` v7, `actions/cache` v6, et
  TruffleHog épinglé en `v3.99.7` au lieu de suivre `main`.

### Sécurité

- **FrankenPHP 1.13.2 sur PHP 8.5.12**, au lieu de FrankenPHP 1.12.2 : ce sont les publications de
  sécurité du 2026-10-21 contre PHP2Shell (CVE-2026-109618 et CVE-2026-109619).
- **Toutes les images sont épinglées par digest** : FrankenPHP, Composer (`composer:latest` jusqu'ici),
  Nginx, PHP-FPM 8.3 (le stand-in comme le monolithe Symfony), Redis et PostgreSQL. Une étiquette bouge,
  un digest non : deux constructions de la même révision donnent désormais la même image. Redis et
  PostgreSQL reprennent les digests de l'écosystème `waffle-commons`.

### Corrigé

- **Les requêtes avec corps atteignent enfin le monolithe.** Depuis la 0.1.0, tout POST, PUT ou PATCH
  relayé vers un monolithe derrière nginx recevait **400**.
  - Le client HTTP du framework envoyait à la fois `Transfer-Encoding: chunked` et le `Content-Length` du
    client : deux cadrages dans une même requête, ce que la RFC 9112 §6.1 interdit. C'est corrigé dans
    `waffle-commons/http-client` 0.1.0-beta7.
  - Côté passerelle, une requête sans corps part désormais sans corps. Jusqu'ici, chaque GET relayé
    emportait un corps vide en `chunked` et une poignée de main `Expect: 100-continue`.
  - Le corps se lit depuis son début, parce que la fabrique de requête du framework a déjà lu un POST JSON
    pour l'analyser.
  - Vérifié sur le fil puis dans le laboratoire : POST, PUT, PATCH et DELETE en JSON, un formulaire, un envoi
    `chunked` et 1 Mio atteignent le monolithe Symfony.
- **Une panne de Redis ne fait plus tomber la passerelle.** Le Shield laissait remonter l'indisponibilité
  de son stockage : Redis arrêté, toute route mise en cache répondait 500, et chaque requête était
  journalisée en `critical`. Le cache est une optimisation, l'amont reste la source : une lecture devient
  un miss, une écriture n'a pas lieu (`X-EcoShield-Cache: BYPASS`), avec un avertissement. Vérifié dans le
  laboratoire : Redis arrêté, toutes les routes répondent 200, et le limiteur comme le disjoncteur
  laissent passer en le journalisant. Au retour de Redis, le cache reprend (MISS puis HIT) sans redémarrer
  la passerelle.

Deux constats du passage à igor 0.9.7 :

- Le contrôleur frontal lit `MAX_REQUESTS` dans le registre d'environnement (processus > `.env`), comme
  `APP_ENV`, et non plus dans la superglobale `$_SERVER` — même correctif que le squelette du framework.
- `ResponseCache::store()` porte un `#[WorkerSafe]` motivé. igor 0.9.7 signale toute écriture *à travers*
  un service injecté. Ici, l'écriture part vers le backend PSR-16 : Redis dans la configuration livrée, ou
  le cache fichier. L'adaptateur `array` implémente `ResettableInterface` et `Container::reset()` le vide
  après chaque requête. Motif vérifié dans le code, pas supposé ; l'audit rend 12 OK, 0 KO, 0 WARN.
  Avec igor 0.10.1, il rend 15 OK, 0 KO, 0 WARN.

### Vérifié

Sur les paquets publiés et l'image de production, dans le laboratoire. Ce sont des contrôles, pas des
mesures publiées.

- **Portes** : mago sans aucune sortie, OK (85 tests, 253 assertions), 99.50 % des lignes, igor 0.10.1
  15/15 sans état, `composer audit` sans avis.
- **Image** : les 15 paquets `waffle-commons` en `0.1.0-beta7`, aucun paquet de développement, FrankenPHP
  1.13.2 sur PHP 8.5.12.
- **Routes** : la route reprise passe de MISS à HIT, le catalogue proxyfié aussi ; les commandes, privées,
  ne sont jamais mises en cache (BYPASS) ; la sonde mémoire reste fermée (404).
- **Corps** : un POST en JSON, un formulaire, un envoi `chunked`, un PUT de 1 Mio et un PATCH atteignent le
  monolithe, qui répond lui-même 405 sur ses routes GET.
- **Reprises** : le monolithe arrêté, un GET et un PUT font 3 tentatives, un POST exactement 1.
- **Disjoncteur** : circuit ouvert, la passerelle répond 503 sans appeler le monolithe, et le circuit se
  referme une trentaine de secondes après son retour.
- **Pannes** : Redis arrêté, toutes les routes répondent 200, et le cache reprend à son retour (MISS puis
  HIT) ; PostgreSQL arrêté, une lecture en cache répond 200 et une lecture absente 503, jamais mise en
  cache.
- **Limiteur** : 700 requêtes d'un même client, 32 à la fois : 621 × 200, puis 79 × 429 portant
  `RateLimit-*` et `Retry-After`.
- **Périmètre** : k6 280/280 assertions ; à la socket brute, une seule réponse par message, aucun désync,
  et un double `Content-Length` refusé par Caddy.

---

## [0.1.1] — 2026-09

_Construite et vérifiée sur `waffle-commons` **`0.1.0-beta6`**, installé depuis Packagist._

Version de **correction de mesure**. Elle ne change pas l'étape de la trajectoire — la passerelle
reste une preuve de concept sur beta6 — mais elle corrige des chiffres publiés qui ne résistaient
pas à un banc honnête, et livre le harnais qui permet de les rejouer.

### Corrigé — les chiffres du README

Le monolithe de démonstration servant de référence était un **stand-in synthétique** : il simulait
un bootstrap avec 3 000 `stdClass` et une attente de 15 ms, **sans opcache** — l'image
`php:8.3-fpm-alpine` ne l'active pas par défaut, si bien qu'il recompilait chaque fichier PHP à
chaque requête. Il était donc environ **cinq fois plus lent qu'un Symfony réel correctement réglé**,
et la comparaison le flattait dans un sens tout en le handicapant dans l'autre.

La campagne de référence mesure désormais contre un **vrai Symfony 5.4 LTS** (PHP 8.3, opcache,
cache applicatif de production) lisant **la même ligne de la même base PostgreSQL** avec la même
requête. Une seule variable sépare les deux camps.

| Indicateur | Annoncé en 0.1.0 | Mesuré en 0.1.1 |
|---|---:|---:|
| Latence, route reprise | ÷13.8 | **÷5.2** (3.82 contre 19.90 ms à 100 req/s) |
| Croissance mémoire, passerelle | +0.18 Mio/req concurrente | **+0.0015 Mio** |
| Croissance mémoire, legacy | +4.14 Mio/req concurrente | **+1.3149 Mio** |
| Croisement mémoire | 16–32 concurrentes | **~44 concurrentes** |
| Endurance | ~1 h, ±0.26 Mio/h | **3 h, 3 239 963 requêtes, 0 échec, +0.00 Mio/h (±0.03)** |
| Débit | *« non mesurable sur ce banc »* | **~1 165 contre ~111 req/s** |

L'affirmation « ~80 % d'économie de RAM » est **retirée définitivement** : la forme publiable est la
pente accompagnée du croisement, jamais un pourcentage isolé.

### Ajouté

- **Harnais de mesure à générateur natif** — `bench/k6/` (scénarios soak, échelle, courbe mémoire,
  périmètre) et `bench/scripts/` (orchestrateur, échantillonneurs, analyse). k6 tourne sur l'hôte et
  non dans un conteneur, et chaque conteneur est borné en CPU : c'est ce que
  `bench/BENCH-RESULT.md` désignait comme sa limite principale.
- **Monolithe Symfony 5.4 de référence** — `bench/legacy-symfony/`, généré par `bootstrap.sh` et non
  versionné (seule la recette l'est), avec base PostgreSQL amorcée de 10 000 lignes déterministes.
- **`BENCHMARK_RESULTS.md`** — protocole, résultats, réserves, et les pièges de méthode rencontrés.
- **Sonde de diagnostic mémoire** `/__ecoshield/memory`, publiant le tas PHP à l'octet.
  **Fermée par défaut** : elle ne s'ouvre que si `ECOSHIELD_DIAGNOSTICS` est vrai, parce que
  l'empreinte mémoire d'une passerelle exposée renseigne un attaquant sur l'effet de ses requêtes.
- **Route reprise servant de la vraie donnée** — `GET /api/users/{id}`, une lecture indexée via le
  pool relationnel de `waffle-commons/data`. C'est ce que `RescueController` annonçait depuis
  l'origine (« une reprise réelle irait chercher la donnée via `waffle-commons/data` »), et c'est ce
  qui rend la comparaison avec le monolithe honnête : sans elle, un camp interrogeait une base et
  l'autre non.
  > **Route de démonstration**, au même titre que `/api/products/{id}` : elle lit une table `users`
  > que seul le jeu d'amorçage du banc alimente. Sans base configurée, le pool étant paresseux, elle
  > répond **503** et la passerelle continue de proxyfier et de servir son cache exactement comme
  > avant. Le README liste désormais **toutes les routes livrées** avec leur statut — les deux
  > routes de démonstration sont à supprimer lorsqu'on reprend ses propres routes.
- **Pilote `pdo_pgsql`** dans l'image de production, seul moteur ajouté.
- **`num_threads` déclaré** dans la Caddyfile plutôt que déduit de la machine : la capacité du sujet
  ne doit pas changer avec l'hôte qui l'exécute.
- **`pcov` dans l'étage `dev`** de l'image — et uniquement là. Sans pilote de couverture, PHPUnit
  12.5 charge la suite puis **sort en erreur sans exécuter un seul test** : l'image de développement
  ne pouvait pas faire tourner sa propre suite.

### Corrigé

- **Nginx résolvait `legacy-fpm` une seule fois, au démarrage.** Toute reconstruction de l'image FPM
  changeait l'IP du conteneur et Nginx continuait d'appeler l'ancienne : **502 sur toutes les
  routes**, sans rapport apparent avec la modification. La résolution se fait désormais à
  l'exécution, via le résolveur intégré de Docker.
- **PHP-FPM vidait l'environnement de ses enfants** (`clear_env` implicite) : aucune variable
  d'environnement du conteneur n'atteignait PHP.
- **Les étages `dev` et `prod` partageaient un nom d'image**, si bien qu'une construction en mode
  mesure écrasait l'image de développement.

### Portes de qualité

`composer mago` sans aucune sortie · **52 tests, 162 assertions, 99.29 %** de couverture ·
`igor-php` **0 KO** · **280/280** assertions de périmètre, aucun contournement.

---

## [0.1.0] — 2026-09

_Construite et vérifiée sur `waffle-commons` **`0.1.0-beta6`**, installé depuis Packagist._

Première version publiée en tant qu'**application déployable**. Les itérations précédentes ne
livraient qu'une classe de proxy inverse ; celle-ci est la passerelle décrite par le README — une
pile que l'on démarre avec `docker compose up -d` et que l'on place devant un monolithe.

### Ajouté — les trois piliers

- **Pilier 1 — Interception (Rescue).** `RescueController` sert les routes reprises depuis le worker
  résident, sans jamais atteindre le monolithe. `/__ecoshield/health` rend compte de **la passerelle
  seule** : une sonde qui échouerait parce que l'amont est tombé conduirait un orchestrateur à
  redémarrer le seul composant encore capable de servir du cache.
- **Pilier 2 — Proxy transparent.** `GatewayController` est une route attrape-tout de priorité
  `-1000` : toute route native, présente ou future, est préférée sans configuration. Reprendre une
  route consiste à en ajouter une ; le routage du legacy et les URL vues par les clients ne changent
  pas. C'est ce qui rend la migration incrémentale plutôt qu'un basculement.
- **Pilier 3 — Bouclier (Shield).** `ResponseCache` mutualise les réponses de l'amont via PSR-16
  (Redis en production). Il **refuse bien plus qu'il n'accepte**, délibérément : méthodes autres que
  `GET`/`HEAD`, requêtes portant `Authorization` ou `Cookie`, réponses autres que `200` ou portant
  `Set-Cookie`, `no-store` ou `private`. Servir la réponse privée d'un client à un autre est la
  fuite classique des caches de passerelle : elle coûte moins cher à empêcher qu'à détecter.

### Ajouté — l'application

- Point d'entrée FrankenPHP en mode worker, fabrique de kernel, configuration YAML, préchargement
  OPcache, `.env.example`.
- `docker compose up -d` monte l'ensemble de la démonstration : la passerelle, un monolithe legacy
  derrière Nginx + PHP-FPM qui reconstruit son framework à chaque requête, et Redis.
- Banc de mesure versionné : `ladder.sh` (échelle de concurrence), `soak.sh` + `drift.py`
  (endurance), `stress.js` (genou de saturation), `report.py`.
- Documentation autonome : politique de sécurité, guide de contribution et code de conduite propres
  au dépôt, en français — les redirections vers le framework ont été remplacées par du contenu réel.

### Mesuré

Chiffres issus du banc, rejouables. Protocole complet et **limites** dans
[`bench/BENCH-RESULT.md`](bench/BENCH-RESULT.md).

- **Latence : ÷13.8 sur une route reprise** (1.42 ms contre 19.62 ms) et **÷11.3 sur une réponse en
  cache**. Le README annonçait ÷5 ; la mesure dépasse l'objectif.
- **Mémoire : +0.18 Mio par requête concurrente**, contre **+4.14 Mio** pour PHP-FPM — une croissance
  **23× plus lente**.
- **Endurance : pente compatible avec zéro**, sur deux fenêtres indépendantes — −0.08 ± 0.26 Mio/h
  sur 1.16 h, et +0.23 ± 0.45 sur 0.50 h. Aucune fuite décelable. La campagne de 3 h visée a échoué
  sur une contention de la machine hôte, et n'est pas publiée : une fuite plus lente que
  0.26 Mio/h resterait invisible sur les fenêtres retenues.

### Corrigé — deux annonces qui n'ont pas survécu à la mesure

- **« ~80 % d'économie de RAM » est faux comme chiffre général.** Sous le croisement (16 à 32
  requêtes simultanées), un worker résident coûte **plus** cher qu'un PHP-FPM au repos : 129.8 Mio
  contre 18.7 à une requête concurrente. L'économie réelle est de **49 % à 64 requêtes simultanées**,
  et 80 % en exigeraient environ 166. L'affirmation défendable est la **pente**, ce qui est aussi la
  conclusion à laquelle `BENCH-05` était parvenu pour le framework lui-même en beta6.
- **Le README annonçait un protocole de mesure « à venir ».** Il est livré, exécuté et publié.

### Consigné — trois erreurs de méthode

Conservées plutôt que corrigées en silence : chacune a invalidé une campagne entière, et les mêmes
pièges attendent quiconque refera la mesure.

- Le défaut de l'image, `pm.max_children = 5`, plafonnait le monolithe à cinq requêtes simultanées :
  sa mémoire paraissait excellente et sa latence catastrophique. On mesurait une file d'attente.
- Les premières séries ont tourné sur l'image de développement — sources montées, opcache revalidant
  chaque fichier — ce qui, sur macOS, mesure virtiofs et non PHP.
- Le premier relevé d'endurance a rendu une pente négative que `drift.py` a signalée comme un défaut.
  Deux bugs à la fois : la fenêtre démarrait sur le pic laissé par la campagne précédente, et
  l'analyse traitait `|pente|` comme une anomalie — alors qu'une fuite est une pente **positive**.

Les séries invalidées restent dans `bench/results/`.

### Limite assumée

**Ce banc ne mesure pas la capacité.** Le générateur de charge partage les 12 vCPU de la machine avec
la passerelle et le monolithe : au-delà de 16 requêtes simultanées, les chiffres décrivent la
contention de l'hôte. Quadrupler le nombre de workers n'a d'ailleurs changé le débit que de moins de
5 %, ce qui établit que le plafond n'a jamais été le nombre de workers. Un chiffre de débit exige un
générateur sur une machine distincte.

### Périmètre non couvert

Pooling de connexions vers l'amont, reprise sur erreur et coupe-circuit, passthrough WebSocket,
répartition sur plusieurs amonts, authentification de bord. Ces briques relèvent du framework
(`resilience-net`, beta7) plutôt que de la passerelle.

### Portes de qualité

`composer mago` sans aucune sortie · **42 tests, 99.15 %** de couverture d'instructions ·
`igor-php` **0 KO** (11 fichiers audités, 10 sans état, 1 avertissement documenté) ·
`composer validate --strict` conforme.

---

## Versions antérieures

Les itérations `poc/*` antérieures ne publiaient qu'une bibliothèque contenant le contrôleur de
proxy. Elles n'ont pas fait l'objet d'une publication et ne sont pas documentées ici.
