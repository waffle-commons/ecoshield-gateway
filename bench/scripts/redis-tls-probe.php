<?php

declare(strict_types=1);

/**
 * GW-10 : le client de la sonde Redis TLS (`redis-tls-probe.sh`), lancé DANS l'image de
 * production, pour vérifier avec le magasin de CA de cette image.
 *
 * Sans argument, il se connecte au DSN `PROBE_DSN` par chacun des deux clients Redis de la
 * passerelle, par leur vrai chemin de connexion :
 *
 *  - phpredis, le pool de l'état partagé (limiteur, disjoncteur) : `RedisPoolFactory` ;
 *  - Predis, le cache du Shield : la `CacheFactory` du framework.
 *
 * Une ligne par client, en champs séparés par des tabulations : le client, `ok` ou `refus`, et
 * le détail d'un refus. Le détail nomme l'exception et sa cause première, puis les
 * avertissements de PHP : ce sont eux qui disent si le certificat ou le nom a été refusé.
 *
 * Avec `--magasin`, il décrit le magasin de CA que PHP lit dans l'image, et s'arrête.
 */

use App\Factory\RedisPoolFactory;
use Waffle\Commons\Cache\Factory\CacheFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * Tente une connexion : `ok`, ou `refus` et son détail.
 *
 * @param Closure(): void $attempt
 */
function probe(Closure $attempt): string
{
    /** @var list<string> $warnings */
    $warnings = [];
    set_error_handler(static function (int $_level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $attempt();

        return "ok\t";
    } catch (Exception $failure) {
        $cause = $failure;
        for ($previous = $failure->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            $cause = $previous;
        }
        $detail = $failure::class . ' ; cause : ' . $cause::class . ' : ' . $cause->getMessage();
        foreach (array_unique($warnings) as $warning) {
            $detail .= ' ; avertissement : ' . $warning;
        }

        return "refus\t" . (string) preg_replace('/\s+/', ' ', $detail);
    } finally {
        restore_error_handler();
    }
}

/** Le magasin de CA que PHP lit : son fichier, son dossier, et les réglages qui le remplaceraient. */
function store(): string
{
    $locations = openssl_get_cert_locations();
    $bundle = realpath($locations['default_cert_file']);
    $directory = realpath($locations['default_cert_dir']);
    $count = $bundle === false ? 0 : substr_count((string) file_get_contents($bundle), 'BEGIN CERTIFICATE');
    $setting = static fn(string $value): string => $value === '' ? '(non réglé)' : $value;

    return sprintf(
        "fichier %s → %s (%d certificats) · dossier %s → %s · openssl.cafile %s · openssl.capath %s · %s %s\n",
        $locations['default_cert_file'],
        $bundle === false ? '(absent)' : $bundle,
        $count,
        $locations['default_cert_dir'],
        $directory === false ? '(absent)' : $directory,
        $setting($locations['ini_cafile']),
        $setting($locations['ini_capath']),
        $locations['default_cert_file_env'],
        $setting((string) getenv($locations['default_cert_file_env'])),
    );
}

if (($argv[1] ?? null) === '--magasin') {
    fwrite(STDOUT, store());
    exit(0);
}

$dsn = getenv('PROBE_DSN');
if (!is_string($dsn) || $dsn === '') {
    fwrite(STDERR, "PROBE_DSN is not set.\n");
    exit(2);
}

$phpredis = probe(static function () use ($dsn): void {
    $pool = RedisPoolFactory::create($dsn);
    $connection = $pool->acquire();
    $client = $connection->client();
    if (!$client instanceof Redis || $client->ping() === false) {
        throw new RuntimeException('The PING after the connection failed.');
    }
    $pool->release($connection);
});

$predis = probe(static function () use ($dsn): void {
    $cache = new CacheFactory()->create('redis', ['dsn' => $dsn, 'prefix' => 'ecoshield:tls-probe:']);
    if (!$cache->set('probe', 'ok', 10) || $cache->get('probe') !== 'ok') {
        throw new RuntimeException('A SET then a GET did not return the value written.');
    }
});

fwrite(STDOUT, "phpredis\t" . $phpredis . "\npredis\t" . $predis . "\n");
