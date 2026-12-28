<?php

declare(strict_types=1);

namespace AppTests;

use AppTests\Helper\ComposeFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Ce que les fichiers compose publient : en production, la passerelle seule, sur
 * toutes les interfaces ; partout ailleurs, la boucle locale par défaut.
 */
#[CoversNothing]
final class ComposePublishingTest extends TestCase
{
    /** Une adresse de publication sur la boucle locale : littérale, ou une variable qui y revient par défaut. */
    private const string LOOPBACK = '/^(127\.0\.0\.1|\$\{[A-Z_]+:-127\.0\.0\.1\}):/';

    /**
     * Seule la passerelle est publiée au-delà de la boucle locale, dans tous les
     * fichiers compose du dépôt. Le monolithe du banc est un legacy figé, avec ses
     * avis de sécurité connus (bench/legacy-symfony/README.md) : ni lui ni une base
     * ne se retrouvent sur un réseau partagé par défaut.
     */
    #[Test]
    public function only_the_gateway_is_published_beyond_loopback(): void
    {
        $published = 0;
        foreach (ComposeFiles::all() as $file) {
            foreach (array_filter(ComposeFiles::services($file), is_array(...)) as $name => $service) {
                if ($name === 'gateway' || !is_array($service['ports'] ?? null)) {
                    continue;
                }

                // La syntaxe courte seulement : l'adresse de publication se lit dans l'entrée.
                $ports = array_filter($service['ports'], is_string(...));
                self::assertCount(count($service['ports']), $ports, $file . ' ' . $name);
                foreach ($ports as $port) {
                    self::assertMatchesRegularExpression(self::LOOPBACK, $port, $file . ' ' . $name);
                    ++$published;
                }
            }
        }

        // Les surcharges de mesure publient le monolithe : sans elles, le test ne prouverait rien.
        self::assertGreaterThanOrEqual(2, $published);
    }

    /**
     * GW-03 : hors production, la passerelle elle-même n'est publiée que sur la
     * boucle locale (`GATEWAY_BIND`). Chaque surcharge remplace la publication de la
     * base : sans `!override`, Compose ajouterait la sienne à celle de la base, sur
     * toutes les interfaces. La surcharge de la machine cliente se compose par-dessus
     * celle de mesure et garde sa publication. Le compose de production ne change pas.
     */
    #[Test]
    public function outside_production_the_gateway_is_published_on_loopback_only(): void
    {
        $overlays = [
            'docker-compose.dev.yml',
            'docker-compose.lab.yml',
            'docker-compose.bench.yml',
            'docker-compose.perf.yml',
        ];
        foreach ($overlays as $file) {
            self::assertSame(
                ['!override' => ['${GATEWAY_BIND:-127.0.0.1}:${GATEWAY_PORT:-8099}:80']],
                ComposeFiles::gateway($file)['ports'] ?? null,
                $file,
            );
        }

        self::assertArrayNotHasKey('ports', ComposeFiles::gateway('docker-compose.client.yml'));
        self::assertSame(['${GATEWAY_PORT:-8099}:80'], ComposeFiles::gateway('docker-compose.yml')['ports'] ?? null);
    }
}
