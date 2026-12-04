<?php

declare(strict_types=1);

namespace AppTests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Le compose par défaut est la production : la passerelle y tourne sur une racine
 * en lecture seule, sans escalade de privilèges, avec pour seule capacité celle de
 * lier le port 80. Un worker compromis ne peut écrire que dans des tmpfs
 * éphémères. La surcouche de développement, qui monte le code de l'hôte, lève ce
 * durcissement ; les surcouches de mesure le gardent, pour mesurer ce qui est
 * déployé.
 */
#[CoversNothing]
final class ProductionComposeTest extends TestCase
{
    #[Test]
    public function the_gateway_runs_read_only_without_privileges(): void
    {
        $gateway = self::gateway('docker-compose.yml');

        self::assertTrue($gateway['read_only'] ?? null);
        self::assertSame(['no-new-privileges:true'], $gateway['security_opt'] ?? null);
        // Le binaire frankenphp de l'image officielle porte cap_net_bind_service :
        // le noyau refuse de l'exécuter si l'ensemble borné ne la contient plus.
        self::assertSame(['ALL'], $gateway['cap_drop'] ?? null);
        self::assertSame(['NET_BIND_SERVICE'], $gateway['cap_add'] ?? null);
    }

    #[Test]
    public function the_only_writable_paths_are_ephemeral_tmpfs(): void
    {
        $volumes = self::gateway('docker-compose.yml')['volumes'] ?? null;
        self::assertIsArray($volumes);

        $targets = [];
        foreach ($volumes as $volume) {
            self::assertIsArray($volume);
            self::assertSame('tmpfs', $volume['type'] ?? null);
            // Compose lit le YAML 1.2 : `0o1777` est l'octal attendu, un `1777` nu
            // serait lu en décimal et l'utilisateur de l'image n'y écrirait rien.
            self::assertSame(['mode' => '0o1777'], $volume['tmpfs'] ?? null);
            $targets[] = $volume['target'] ?? null;
        }

        self::assertSame(['/tmp', '/config', '/data', '/app/var'], $targets);
    }

    #[Test]
    public function the_development_overlay_lifts_the_hardening(): void
    {
        $gateway = self::gateway('docker-compose.dev.yml');

        // Sans `!reset` ni `!override`, Compose fusionnerait ces listes avec celles
        // de la base au lieu de les remplacer.
        self::assertFalse($gateway['read_only'] ?? null);
        self::assertSame(['!reset' => []], $gateway['security_opt'] ?? null);
        self::assertSame(['!reset' => []], $gateway['cap_drop'] ?? null);
        self::assertSame(['!reset' => []], $gateway['cap_add'] ?? null);
        self::assertSame(['!override' => ['./:/app']], $gateway['volumes'] ?? null);
    }

    #[Test]
    public function the_measurement_overlays_keep_the_hardening(): void
    {
        foreach (['docker-compose.perf.yml', 'docker-compose.bench.yml', 'docker-compose.lab.yml'] as $file) {
            $gateway = self::gateway($file);

            foreach (['read_only', 'security_opt', 'cap_drop', 'cap_add', 'volumes', 'tmpfs'] as $key) {
                self::assertArrayNotHasKey($key, $gateway, $file);
            }
        }
    }

    /**
     * Le service `gateway` d'un fichier compose, les étiquettes de fusion de Compose
     * (`!reset`, `!override`) gardées dans la valeur lue.
     *
     * @return array<array-key, bool|int|string|array<array-key, string|array<array-key, string|array<array-key, string>>>>
     */
    private static function gateway(string $file): array
    {
        $tagged = static fn(string $tag): Closure => static fn(array|string $value): array => [$tag => $value];
        // Arguments positionnels : l'extension ne déclare pas ses valeurs par défaut,
        // un argument nommé ne peut donc pas sauter `pos` et `ndocs`.
        $documents = 0;
        $compose = yaml_parse_file(dirname(__DIR__, 2) . '/' . $file, 0, $documents, [
            '!reset' => $tagged('!reset'),
            '!override' => $tagged('!override'),
        ]);
        self::assertSame(1, $documents);
        self::assertIsArray($compose);
        $services = $compose['services'] ?? null;
        self::assertIsArray($services);
        $gateway = $services['gateway'] ?? null;
        self::assertIsArray($gateway);

        /** @var array<array-key, bool|int|string|array<array-key, string|array<array-key, string|array<array-key, string>>>> $gateway */
        return $gateway;
    }
}
