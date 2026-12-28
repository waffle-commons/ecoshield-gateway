# Politique de sécurité — EcoShield Gateway

Une passerelle est, par construction, le premier composant exposé d'une architecture : tout le
trafic entrant la traverse avant d'atteindre l'application protégée. Sa surface d'attaque est donc
la surface d'attaque de ce qu'elle protège. Ce document décrit ce qu'elle **applique**, ce qu'elle
ne couvre pas, et comment signaler une faille.

Le vocabulaire est délibéré : ce sont des mesures techniques implémentées et testées, pas des
garanties contractuelles. La licence MIT exclut toute garantie, et ce document ne la contredit pas.

---

## 📮 Signaler une vulnérabilité

**N'ouvrez pas d'issue publique pour une faille de sécurité.**

Utilisez les [avis de sécurité GitHub](https://github.com/waffle-commons/ecoshield-gateway/security/advisories/new)
(canal privé), ou à défaut écrivez à **contact@waffle-commons.cloud** avec `[SECURITY]` en objet.

Merci d'inclure, dans la mesure du possible : la version concernée, les étapes de reproduction,
l'impact estimé, et toute suggestion de correction.

**Engagement de traitement :**

| Étape | Délai visé |
|---|---|
| Accusé de réception | 72 heures |
| Évaluation initiale et qualification | 7 jours |
| Correctif ou plan de contournement (faille critique) | 30 jours |
| Publication coordonnée | après correctif, en accord avec le rapporteur |

Le crédit est donné au rapporteur dans l'avis publié, sauf demande contraire.

---

## 🔖 Versions supportées

Ce projet est en **alpha** : la dernière version publiée est la `0.2.0`, construite sur
`waffle-commons` `0.1.0-beta7` ; la `0.3.0` (bêta) est en préparation. Seule la dernière version publiée
reçoit des correctifs ; il n'y a ni version LTS ni rétroportage. Le numéro de version décrit la
passerelle, pas le framework.

| Version | Supportée |
|---|---|
| `0.2.x` (dernière publiée) | ✅ — remplacée par la `0.3.x` à sa publication |
| Antérieures | ❌ |

Le framework sous-jacent suit son propre cycle : voir la politique de
[`waffle-commons`](https://github.com/waffle-commons).

---

## 🛡️ Ce que la passerelle applique

Ces propriétés sont implémentées et couvertes par des tests. Elles ne sont pas des intentions.

### Traitement des en-têtes saut par saut

Les en-têtes qui décrivent la *connexion* et non le *message* sont retirés dans les deux sens :
l'ensemble fixe des RFC 9110/9112, **et tout champ nommé par l'en-tête `Connection` du message
lui-même**. C'est ce second point qui est habituellement manqué : une requête portant
`Connection: X-Internal-Auth` s'attend à ce que cet en-tête meure au saut, et un proxy qui le relaie
le fuite vers l'amont.

### Refus des messages à cadrage ambigu

Un message portant à la fois `Content-Length` et `Transfer-Encoding`, ou deux `Content-Length`
contradictoires, peut être lu de deux façons. Quand la passerelle et l'amont le lisent différemment,
**une requête en devient deux** — c'est la matière première du *request smuggling*. La passerelle
**refuse (400)** plutôt que de deviner.

Dans la pile livrée, ce refus est un garde-fou : Caddy tranche avant PHP (il retire `Content-Length`
dès qu'un `Transfer-Encoding` est présent, et refuse un double `Content-Length` en 400), si bien que
la passerelle ne voit jamais les deux ensemble — mesuré, [`BENCHMARK_RESULTS.md`](./BENCHMARK_RESULTS.md)
§6. Dans l'autre sens, **la passerelle n'émet jamais de requête au cadrage ambigu** : depuis la
`0.2.0`, une requête amont porte un seul cadrage (vérifié sur le fil). Jusqu'à la `0.1.1`, un corps
relayé partait avec `Transfer-Encoding: chunked` et le `Content-Length` du client, et nginx le
refusait.

### Maîtrise de la destination

L'amont est fixé par l'exploitant (`UPSTREAM_URL`). Du message entrant, la passerelle ne reprend
**que le chemin et la chaîne de requête** ; le schéma, l'hôte et le port viennent toujours de la
configuration. Un client ne peut pas rediriger le trafic.

Les tentatives de traversée (`..`, y compris ré-encodées `%2e%2e` ou `%252e%252e`) sont refusées
après décodage jusqu'à point fixe, et comparées **segment par segment** — un fichier nommé
`notes..bak` reste légitime, `..` seul ne l'est pas.

### En-têtes de transfert non falsifiables

`X-Forwarded-For`, `-Proto` et `-Host` sont **ajoutés, jamais repris tels quels**. Un client qui
envoie sa propre chaîne de transfert tente de forger son origine ; le pair réellement observé est
ajouté en dernier, là où un consommateur correct le lit.

### Cache fail-safe

Le bouclier **refuse de mutualiser bien plus qu'il n'accepte** — c'est délibéré, car servir la
réponse privée d'un client à un autre est la fuite classique des caches de passerelle. Il ne
mutualise jamais :

- une méthode autre que `GET`/`HEAD` ;
- **une requête portant `Authorization`, `Cookie`, ou un en-tête dont le nom désigne un secret** :
  un nom qui contient `auth`, `cookie`, `token`, `apikey` ou `api-key`, `session`, `secret`,
  `signature`, `credential`, `password`, `jwt` ou `bearer` (`X-Api-Key`, `X-Auth-Token`…). Une telle
  requête ne consulte ni n'alimente le cache ;
- une réponse autre que `200`, ou portant `Set-Cookie`, `Cache-Control: no-store` ou `private` ;
- une réponse dont `Vary` nomme `*`, ou un en-tête que la clé ne distingue pas.

**Deux requêtes ne partagent une entrée que si elles demandent la même représentation** : la clé
distingue la méthode, le schéma, l'hôte, le port, le chemin, la chaîne de requête, et les en-têtes
`Accept`, `Accept-Encoding`, `Accept-Language` et `Origin`. Une réponse est gardée pendant la durée
que fixe la passerelle (`gateway.shield.ttl`, 30 s par défaut), pas celle qu'annonce l'amont, et
seulement si son corps tient dans `gateway.shield.max_body_bytes` (256 Kio par défaut) : au-delà, ou
de taille inconnue, elle traverse en flux sans être gardée.

**Limite acceptée : une réponse personnalisée doit le déclarer.** Le bouclier reconnaît un en-tête
d'identité à son nom, et la passerelle relaie à l'amont tous les autres en-têtes de bout en bout.
Une réponse `200` qui dépend d'un en-tête que ce filtre ne reconnaît pas (`X-User-Id`, `X-Tenant`,
un certificat client qu'un proxy transmet) ou de l'adresse du client (`X-Forwarded-For`, hors de la
clé) est donc mutualisée si l'amont ne dit rien. Un amont dont les réponses varient ainsi les marque
`Cache-Control: private` ou `no-store`, ou nomme l'en-tête dans `Vary` : le bouclier ne les garde
alors pas.

### Limitation de débit de tout le trafic

Un seau à jetons par adresse cliente, partagé dans Redis par tous les workers et toutes les
instances : 600 requêtes par minute par défaut, rafales comprises (`config/app.yaml`). Au-delà, la
passerelle répond **429** avec `Retry-After`, avant le routage : ni le Shield, ni la base, ni le
monolithe ne voient la requête. Le contrôle d'hôte passe avant, si bien qu'un `Host` forgé ne
consomme aucun jeton.

L'adresse n'est lue dans `X-Forwarded-For` que si la connexion vient d'un proxy déclaré dans
`TRUSTED_PROXIES`. Un client ne peut donc pas s'ouvrir un seau neuf en forgeant cet en-tête.

### Résilience vers l'amont

- **Aucun délai infini** : 1 s pour la connexion, 10 s au total par défaut, 120 s au plus. Un
  monolithe qui ne répond plus ne bloque pas un worker indéfiniment ; en contrepartie, un transfert
  plus long que le délai total est coupé.
- **Reprises des seules méthodes idempotentes.** Un `POST` ou un `PATCH` n'est jamais rejoué, quelle
  que soit la configuration : la passerelle ignore la sémantique de l'amont, et une requête rejouée
  peut dupliquer une écriture.
- **Disjoncteur partagé.** Quand l'amont échoue en série, la passerelle cesse de l'appeler et répond
  **503** en quelques millisecondes, jusqu'à un essai après la période de refroidissement.

### Garde SSRF du client amont : un seul hôte exempté

Le client HTTP du framework refuse toute adresse non publique, avant d'ouvrir la connexion (depuis
`waffle-commons` `0.1.0-beta8`). Le monolithe est par nature une adresse interne : **l'amont configuré
(`UPSTREAM_URL`) est le seul exempté**, par son nom ou, pour une adresse littérale, par la plage qui ne
contient qu'elle. Le garde reste strict pour tout le reste.

La première protection reste la conception : **la destination n'est jamais dérivée d'une donnée fournie
par le client.** `UPSTREAM_URL` est une donnée d'exploitation ; la rendre modifiable par une entrée
utilisateur choisirait du même coup l'hôte exempté, et transformerait la passerelle en relais.

### Panne de Redis : la disponibilité d'abord

Redis porte le Shield, le circuit du disjoncteur et les seaux du limiteur. S'il tombe, la passerelle
**continue de servir** : le Shield laisse passer, le disjoncteur se comporte comme fermé, le limiteur
laisse passer (`on_storage_failure: open`), et chacun le journalise en avertissement. C'est un choix
documenté : **pendant une panne de Redis, il n'y a plus de limitation de débit.** `closed` refuse
plutôt le trafic (503) ; il convient à des points d'entrée d'authentification, pas à une passerelle
dont le rôle est de servir.

### Redis en TLS : certificat et nom vérifiés

Avec un `REDIS_DSN` en `rediss://` (ou `tls://`), les deux clients Redis de la passerelle, phpredis pour
le limiteur et le disjoncteur, Predis pour le Shield, vérifient la chaîne du certificat et le nom
d'hôte, et ne retombent jamais en clair. La CA ne passe pas par le DSN : le pool refuse un DSN qui porte
une query, et les deux clients lisent la même variable.

**Le magasin de CA est celui de l'image** : le paquet `ca-certificates` de Debian, soit
`/etc/ssl/certs/ca-certificates.crt` et le dossier `/etc/ssl/certs`, qu'OpenSSL lit par défaut ; l'image
ne règle ni `openssl.cafile` ni `openssl.capath`. Un Redis dont le certificat remonte à l'une de ces CA
publiques est donc accepté tel quel ; un Redis signé par une CA privée est refusé tant que la passerelle
ne la connaît pas. Deux façons de la lui faire connaître :

- **une image dérivée**, qui ajoute la CA au magasin sans rien en retirer (la racine du conteneur est en
  lecture seule : l'ajout se fait à la construction) :

  ```dockerfile
  FROM ecoshield-gateway:<version>
  USER root
  COPY ca-interne.crt /usr/local/share/ca-certificates/
  RUN update-ca-certificates
  USER ecoshield
  ```

- **`SSL_CERT_FILE`**, la variable d'OpenSSL qui nomme le fichier de CA par défaut, sur un fichier monté
  en lecture seule. Elle **remplace** le fichier du magasin : celui qu'elle nomme doit donc porter aussi
  les CA publiques dont le processus a besoin par ailleurs.

La sonde du laboratoire, `bench/scripts/redis-tls-probe.sh`, le vérifie contre un vrai Redis TLS, avec
les deux clients, dans l'image de production : le bon certificat passe, et la CA privée ajoutée par une
image dérivée aussi ; un mauvais nom, une CA inconnue, une CA privée face au seul magasin de l'image et
un Redis en clair sont refusés.

### Absence de fuite d'état entre requêtes

Le mode worker garde les services en mémoire d'une requête à l'autre : un état résiduel devient une
fuite de données entre clients. L'audit `igor-php` vérifie cette propriété et **bloque la
publication à la moindre alerte** : actuellement **28 fichiers de services audités, 28 sans état,
0 KO, 0 avertissement** (igor 0.11.0).

### Métriques et sondes : rien sans le jeton

La page des métriques (`/waffle-metrics`) et le rapport détaillé de `/readyz` décrivent la passerelle :
son débit, ses refus, l'état des dépendances déclarées indispensables. Ils ne se donnent qu'au jeton porteur
`METRICS_TOKEN`, comparé en temps constant, ou à une adresse de connexion exacte de
`waffle.telemetry.metrics.allowed_ips`, vide par défaut. **Sans jeton configuré, la page est fermée à
tous.** Un jeton faible refuse le démarrage, dans tout environnement.

Un appel refusé ne révèle pas la page : il suit son chemin, comme toute autre requête, vers le
monolithe. Quand il présentait un mauvais jeton, un avertissement au journal nomme le client. L'adresse
n'est pas le bon choix derrière un répartiteur de charge, où toutes les connexions ont la sienne.

`/healthz` et `/readyz` répondent à tous, avec leur seul statut, et avant le contrôle d'hôte : une sonde
d'orchestrateur porte l'adresse du conteneur en `Host`. Par défaut, elles n'interrogent aucune dépendance.
Quand `READINESS_REQUIRED` en déclare une, chaque appel de `/readyz` l'interroge : la sonde a alors son
propre seau (300 requêtes par minute, par source et par instance).

### Erreurs sans divulgation

Une panne amont devient un `502`, un circuit ouvert un `503` ; aucun des deux messages ne nomme la
topologie interne. Le détail diagnostique reste dans les journaux.

---

## ⚠️ Ce que la passerelle ne couvre PAS

Ces limites sont des choix documentés, pas des oublis. Les ignorer serait plus dangereux que de les
énoncer.

### Aucune authentification de bord

EcoShield **ne vérifie aucune identité**. Elle relaie les en-têtes d'authentification vers l'amont,
qui reste seul juge. Le `SecurityContext` de la passerelle est explicitement anonyme.

**Conséquence :** la passerelle ne remplace ni un WAF, ni un fournisseur d'identité, ni un contrôle
d'accès applicatif. L'authentification de bord relève du framework (`waffle-commons/auth`), que la
passerelle n'intègre pas.

### Aucune protection contre le déni de service distribué

Le limiteur borne le débit **par adresse**. Une attaque volumétrique venue de milliers d'adresses
reste sous le quota de chacune et atteint la passerelle ; derrière un répartiteur de charge non
déclaré dans `TRUSTED_PROXIES`, tous les clients partagent au contraire le seau du répartiteur.

**Conséquence :** la protection volumétrique reste celle d'un CDN, d'un WAF ou de l'ingress. Le
limiteur protège le monolithe des rafales d'un client, pas l'infrastructure d'une attaque.

### Un client lent est borné, pas arrêté

Caddy lit les en-têtes d'une requête avant de la confier à un worker, en 10 s au plus
(`CADDY_READ_HEADER_TIMEOUT`). Le corps, lui, est lu par le worker qui traite la requête, puisque la
passerelle le relaie en flux : un client qui l'envoie lentement garde ce worker jusqu'à 30 s, comptées
depuis le début de la requête (`CADDY_READ_BODY_TIMEOUT`), puis la lecture échoue. Aucun délai ne borne
l'écriture de la réponse (ni Caddy par défaut, ni la Caddyfile) : un client qui lit lentement une longue
réponse garde le worker qui la lui envoie aussi longtemps qu'il la lit.

La pile de production compte 16 workers (`WORKER_COUNT`). Seize clients qui envoient lentement leur
corps les occupent donc tous, jusqu'à 30 s chacun, et les requêtes suivantes attendent qu'un worker se
libère ; seize clients qui lisent lentement de longues réponses, aussi longtemps qu'ils lisent. Le
limiteur n'y change rien : il compte les requêtes d'une adresse, pas ses connexions en cours. C'est une
borne déduite de la configuration : aucune campagne de clients lents n'a tourné contre la passerelle.

**Conséquence :** la limite par connexion et par adresse revient au frontal : un CDN, un WAF, l'ingress,
ou un proxy inverse qui reçoit la requête entière avant de la transmettre et garde la réponse en mémoire
tampon.

### Une base figée n'est pas bornée

Une base arrêtée, lente ou injoignable rend un 503 en quelques secondes : la connexion, la requête et
l'acquittement du réseau ont chacun leur délai (`DB_CONNECT_TIMEOUT`, `DB_STATEMENT_TIMEOUT_MS`,
`DB_TCP_USER_TIMEOUT_MS`). Une base **figée dont la machine acquitte encore les paquets** (stockage
bloqué, processus suspendu) n'en déclenche aucun : le pilote PostgreSQL de PHP n'a pas de délai de
lecture, et une requête sur une connexion déjà ouverte garde son worker jusqu'à ce que la base réponde.
La limite de 30 s de PHP (`max_execution_time`) n'agit qu'à ce moment-là, et relance alors le worker.

Mesuré sur l'image de production, base suspendue : une lecture attendait encore après 80 s, pendant que
les autres requêtes passaient ; quand chaque worker tenait une connexion ouverte et que
`READINESS_REQUIRED` déclarait `db.pool`, deux appels de `/readyz` ont suffi à occuper les deux workers,
et la passerelle ne répondait plus, `/healthz` compris. Tout est reparti dès que la base a répondu.

**Conséquence :** la sonde de vivacité doit pouvoir redémarrer l'instance (sous Kubernetes,
`livenessProbe` sur `/healthz`) : les connexions neuves, elles, échouent en 2 s. Un PgBouncer devant la
base, avec son `query_timeout`, borne ce cas. Les routes relayées au monolithe ne touchent pas la base.

### Redis est un composant sensible

Il garde des réponses mises en cache, dont celles de la route reprise `/api/users/{id}` (adresses
électroniques comprises dans le laboratoire), et l'état du disjoncteur et du limiteur. Le traiter
comme la base de données : réseau privé, jamais exposé. La pile livrée ne publie aucun port Redis.
Un Redis hors du réseau de la passerelle, un service géré par exemple, se joint en `rediss://` (voir
*Redis en TLS* plus haut).

### Aucun chiffrement de bout en bout imposé

La liaison passerelle → amont suit `UPSTREAM_URL`. En `http://`, le trafic circule en clair sur le
réseau interne.

**Conséquence :** dans un réseau non maîtrisé, utiliser `https://` ou un maillage chiffré.

---

## 🔍 Posture de vérification

| Contrôle | Statut |
|---|---|
| Analyse statique (Mago : lint, analyse, périmètre) | 0 diagnostic, aucune ligne de base tolérée |
| Tests | 236 tests, **100 %** de couverture des lignes ; ceux du pool Redis, du disjoncteur et du limiteur contre un vrai Redis, les délais de la base contre un vrai PostgreSQL |
| Sûreté en mode worker (`igor-php` 0.11.0) | **0 KO** sur 28 fichiers · 28 sans état · 0 avertissement |
| Périmètre (k6 + socket brute) | **280/280** assertions, aucun désync (laboratoire, image de production de la `0.2.0`) |
| Redis en TLS (`bench/scripts/redis-tls-probe.sh`) | **6 cas sur 6** conformes pour les deux clients (laboratoire, image de production sur la `0.1.0-beta8` non publiée, décembre 2026) |
| Audit des dépendances (`composer audit`) | intégré à la CI |
| Recherche de secrets (TruffleHog) | intégrée à la CI |
| SBOM (CycloneDX) | produit à chaque exécution de CI |

L'auditeur `igor-php` est **épinglé et vérifié** partout où il tourne, en CI comme en local :
`composer igor` lance `scripts/igor-pinned.sh`, qui compare l'archive de la version à son empreinte
SHA-256 avant d'en lancer le binaire. Le paquet Composer n'est qu'un amorceur : `vendor/bin/igor-php`
télécharge ce binaire et le lance sans rien vérifier. Mago suit la même règle, par `scripts/mago-pinned.sh`.
