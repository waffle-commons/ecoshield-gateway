<?php

declare(strict_types=1);

use App\Factory\AppKernelFactory;
use App\Factory\FrontControllerGuard;
use Waffle\Commons\Config\DotEnv;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Http\Emitter\ResponseEmitter;
use Waffle\Commons\Http\Factory\GlobalsFactory;
use Waffle\Commons\Log\Channel\LogChannel;
use Waffle\Commons\Log\StreamLogger;
use Waffle\Commons\Runtime\WaffleRuntime;

require_once __DIR__ . '/../vendor/autoload.php';

// La racine de l'application. La fabrique du kernel la reçoit en paramètre et la
// transmet au kernel par la configuration (`waffle.paths.root`) : aucune
// constante globale.
$root = dirname(path: __DIR__);

// DotEnv ne mute pas l'environnement global : son retour DOIT être capté, sinon
// $env et $debug retombent silencieusement sur leurs défauts quel que soit le
// contenu réel du .env ou des variables Docker. L'environnement du processus
// l'emporte, pour que la configuration du conteneur ait le dernier mot.
$envRegistry = array_merge(new DotEnv(path: $root)->load(), getenv());
$env = $envRegistry[Constant::APP_ENV] ?? Constant::ENV_PROD;
$debug = filter_var($envRegistry[Constant::APP_DEBUG] ?? false, FILTER_VALIDATE_BOOL);

// GW-06 : l'environnement `test` est réservé à la suite PHPUnit, qui assemble la
// passerelle en mémoire sans passer par ce fichier. Servi, il accepterait le debug
// et une liste d'hôtes de confiance vide : le contrôleur frontal refuse de démarrer.
FrontControllerGuard::assertServable($env);

$kernel = AppKernelFactory::create(root: $root, envRegistry: $envRegistry, env: $env, debug: $debug);

// La boucle worker : le kernel reste en mémoire, seule la requête change.
// C'est toute la thèse FinOps du projet — le coût de démarrage est payé une
// fois par worker, pas une fois par requête comme sous PHP-FPM.
// MAX_REQUESTS : lu dans le registre d'environnement (processus > .env), comme
// APP_ENV, jamais dans une superglobale depuis le contrôleur frontal.
$maxRequests = (int) ($envRegistry['MAX_REQUESTS'] ?? 500);

// Le journal du runtime est la seule trace des pannes hors du gestionnaire d'erreurs :
// requête malformée, kernel ou émetteur en échec, travail d'après réponse.
new WaffleRuntime(
    new GlobalsFactory(uploadBaseDir: $root . '/var/uploads'),
    new ResponseEmitter(),
    new StreamLogger(channel: LogChannel::CORE),
)->loop(kernel: $kernel, maxRequests: $maxRequests);
