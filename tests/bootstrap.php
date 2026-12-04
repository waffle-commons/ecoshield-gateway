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

// La racine de l'application, définie comme le fait public/index.php : le kernel
// du framework la lit dans APP_ROOT. La fabrique du kernel, elle, la reçoit en
// paramètre, avec le registre d'environnement (voir BootSmokeTest).
define('APP_ROOT', dirname(__DIR__));

// Valeurs d'environnement du test. L'amont n'est jamais joint ; Redis l'est, parce
// que le limiteur de débit voit TOUT le trafic, sondes comprises : le test de
// fumée le prouve dans le vrai pipeline.
putenv('APP_ENV=dev');
putenv('APP_DEBUG=true');
putenv('UPSTREAM_URL=http://legacy.invalid:80');
putenv('CACHE_ADAPTER=array');
putenv('REDIS_DSN=' . AppTests\Helper\TestRedis::dsn());
