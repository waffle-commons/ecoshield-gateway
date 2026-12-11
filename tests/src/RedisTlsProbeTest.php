<?php

declare(strict_types=1);

namespace AppTests;

use AppTests\Helper\ComposeFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * GW-10 : la sonde Redis TLS du laboratoire (`bench/scripts/redis-tls-probe.sh`). Elle
 * tourne contre Docker, hors de cette suite ; ces tests gardent ce qu'elle attend de
 * chaque cas, et qu'elle passe par les vrais clients de la passerelle.
 */
#[CoversNothing]
final class RedisTlsProbeTest extends TestCase
{
    /**
     * Chaque cas : son nom, les certificats du serveur (`''` : Redis en clair), la confiance
     * du client et le verdict attendu des deux clients. Un mauvais nom, une CA inconnue, une
     * CA privée face au seul magasin de l'image et un Redis en clair sont refusés.
     */
    #[Test]
    public function each_case_keeps_its_expected_verdict(): void
    {
        $driver = file_get_contents(ComposeFiles::root() . '/bench/scripts/redis-tls-probe.sh');
        self::assertIsString($driver);

        $isCase = static fn(string $line): bool => str_starts_with($line, 'run_case ');
        $cases = array_values(array_filter(explode("\n", $driver), $isCase));

        self::assertSame(
            [
                'run_case bon bon fichier ok',
                'run_case mauvais-nom mauvais-nom fichier refus',
                'run_case ca-inconnue ca-inconnue fichier refus',
                'run_case magasin-image bon image refus',
                'run_case magasin-ajout bon ajout ok',
                "run_case clair '' fichier refus",
            ],
            $cases,
        );
    }

    /** Le client se connecte en `rediss://` par la fabrique du pool et par celle du cache, pas par un client à part. */
    #[Test]
    public function the_client_connects_through_the_gateways_own_factories(): void
    {
        $driver = file_get_contents(ComposeFiles::root() . '/bench/scripts/redis-tls-probe.sh');
        $client = file_get_contents(ComposeFiles::root() . '/bench/scripts/redis-tls-probe.php');
        self::assertIsString($driver);
        self::assertIsString($client);

        self::assertStringContainsString('-e PROBE_DSN=rediss://redis-tls:6379', $driver);
        self::assertStringContainsString('RedisPoolFactory::create($dsn)', $client);
        self::assertStringContainsString("new CacheFactory()->create('redis', ['dsn' => \$dsn", $client);
    }
}
