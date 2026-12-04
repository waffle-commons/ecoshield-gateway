<?php

declare(strict_types=1);

// This is the bootstrap file for PHPUnit.

// Set error reporting to the highest level
error_reporting(E_ALL);

// Set default timezone (optional, but good practice for consistency)
date_default_timezone_set('UTC');

// Include the Composer autoloader
$autoloader = require dirname(__DIR__) . '/vendor/autoload.php';

if (!$autoloader) {
    echo "Composer autoloader not found. Please run 'composer install'." . PHP_EOL;
    exit(1);
}

// Aucune constante globale : la fabrique du kernel reçoit la racine et le
// registre d'environnement en paramètres, et transmet la racine au kernel par la
// configuration (voir BootSmokeTest).

// Valeurs d'environnement du test. L'amont n'est jamais joint ; Redis l'est, parce
// que le limiteur de débit voit TOUT le trafic, sondes comprises : le test de
// fumée le prouve dans le vrai pipeline.
putenv('APP_ENV=dev');
putenv('APP_DEBUG=true');
putenv('UPSTREAM_URL=http://legacy.invalid:80');
putenv('CACHE_ADAPTER=array');
putenv('REDIS_DSN=' . AppTests\Helper\TestRedis::dsn());
