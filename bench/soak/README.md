# L'endurance de la passerelle

La pile et la charge de l'endurance : 72 heures avant la `0.3.0`, puis au moins quatre semaines avant
la `1.0.0`. Deux passerelles derrière un répartiteur, le monolithe Symfony du banc, Redis et
PostgreSQL, sur des images de production.

L'outil qui la conduit n'est pas ici : c'est celui du monorepo du framework (`bench/soak/soak.py`),
qui éprouve aussi l'application de démonstration du framework. Il prépare un run, démarre la pile sur
la machine mesurée, envoie la charge depuis le générateur, provoque les pannes à leur heure, relève
mémoire, connexions et journaux, calcule les pentes et prévient. `subject.json` lui décrit cette pile.

| Fichier | Rôle |
|---|---|
| `subject.json` | Ce que l'outil doit savoir : les services, ceux qu'il surveille, les pannes possibles |
| `docker-compose.soak.yml` | La pile. Ses écarts avec la production sont énumérés en tête |
| `lb/Caddyfile` | Le répartiteur, qui retire une passerelle dont `/readyz` ne répond plus 2xx |
| `postgres/10-role-applicatif.sh` | Le rôle de l'application : jamais le superutilisateur |
| `../k6/scenarios/endurance.js` | La charge : 90 % de réponses servies par la passerelle, 10 % relayées |
| `../../config/app_soak.yaml` | Un seul réglage : le seuil du limiteur, au-dessus du débit envoyé |

## Construire les deux images

Depuis le code commité, jamais depuis l'arbre de travail. Les dossiers donnés ne doivent pas exister.

```bash
export="$(mktemp -d)"
bin/export-image.sh "$export/passerelle"                       # ecoshield-gateway:prod-export
bench/legacy-symfony/image.sh "$export/monolithe"              # ecoshield-legacy:prod
```

Une machine mesurée ne construit rien : elle reçoit les images du générateur
(`docker save … | ssh … docker load`).

## Répéter, puis tenir

Une répétition de quelques minutes sur sa propre machine, avec chaque panne une fois :

```bash
soak=../../bench/soak/soak.py
run="$(mktemp -d)/repetition"
"$soak" prepare --run-dir "$run" --shakedown --subject bench/soak/subject.json \
  --image GATEWAY_IMAGE=ecoshield-gateway:prod-export --image LEGACY_IMAGE=ecoshield-legacy:prod \
  --rate 60 --duration 10m --warmup 30s --rest 10s \
  --faults upstream@1m,redis@3m,db@4m,pool@5m,rolling@7m --ember 5s
"$soak" up --run-dir "$run"
"$soak" run --run-dir "$run" --no-alerts
"$soak" down --run-dir "$run"
```

`prepare --ladder` puis `ladder` cherchent le point de rupture ; `--half-of` règle ensuite
l'endurance à la moitié de ce débit. Les options, les machines et les alertes : la documentation de
l'outil (`bench/soak/README.md` du monorepo).

Le monolithe a une adresse fixe : sa panne est une machine qui ne répond plus, jamais un nom que
Docker vient de retirer. Deux piles sur une même machine prennent donc chacune leur réseau :
`--set SOAK_NET=172.16.214` pour la seconde.

## Le témoin du redémarrage progressif

Un redémarrage qui ne perd aucune requête ne prouve quelque chose que si la même pile, sans l'arrêt
propre, en perd :

```bash
"$soak" prepare … --set CADDY_SHUTDOWN_DELAY=0s --faults rolling@1m
```
