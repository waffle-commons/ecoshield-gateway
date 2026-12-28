# Le monolithe legacy du banc

Un vrai Symfony 5.4 sur PHP-FPM 8.3 : le sujet « legacy » du banc FinOps et du laboratoire Strangler
Fig, celui que la passerelle protège et auquel elle reprend des routes. `app/` est versionné sans
`vendor/` ni `var/` ; `bootstrap.sh` l'installe depuis `composer.lock`, avec des images PHP et Composer
épinglées par digest.

## Un legacy volontairement figé

Son verrou n'est pas maintenu, et c'est délibéré : le banc compare la passerelle à un monolithe tel
qu'on en trouve en production, pas à une application tenue à jour. `composer audit` y relève donc des
avis de sécurité connus. Ils sont acceptés pour cet usage, et pour lui seul :

- **le banc et le laboratoire uniquement** : l'application n'est jamais déployée, et ne sert de base
  à aucune autre ;
- **jamais sur un réseau partagé** : les surcharges de mesure (`docker-compose.perf.yml`,
  `docker-compose.bench.yml`) ne publient son port que sur la boucle locale (`LEGACY_BIND`, par défaut
  `127.0.0.1`). Sur une machine de mesure dont le générateur la joint par le réseau privé,
  `LEGACY_BIND` prend l'adresse privée de l'hôte mesuré, jamais `0.0.0.0` ;
- partout ailleurs, en production comme au laboratoire, le monolithe n'est joignable que par la
  passerelle.

Un test (`tests/src/ComposePublishingTest.php`) vérifie qu'aucun fichier compose du dépôt ne publie
autre chose que la passerelle au-delà de la boucle locale.

Le laboratoire et le banc construisent son image depuis l'arbre de travail ; `image.sh` la construit
depuis le code commité, pour la pile d'endurance (`bench/soak/README.md`).

## Sa connexion à la base

Il ouvre une connexion PostgreSQL à chaque requête, le réglage par défaut de Doctrine sous PHP-FPM. Avec
`DB_PERSISTENT=1`, chaque processus garde la sienne ouverte d'une requête à l'autre : la même image, un autre
sujet. La campagne mesure les deux, `LEGACY_DB_PERSISTENT` passant le réglage au compose
(`docker-compose.client.yml`) ; le laboratoire et la pile d'endurance gardent le défaut.

## Le mettre à jour

Mettre le verrou à jour changerait le sujet mesuré : c'est une décision de banc, consignée avec la
campagne qui la suit (`BENCHMARK_RESULTS.md`).
