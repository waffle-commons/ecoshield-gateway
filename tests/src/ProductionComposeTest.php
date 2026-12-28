<?php

declare(strict_types=1);

namespace AppTests;

use AppTests\Helper\ComposeFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Le compose par défaut est la production : la passerelle y tourne sur une racine
 * en lecture seule, sans escalade de privilèges, avec pour seule capacité celle de
 * lier le port 80. Un worker compromis ne peut écrire que dans des tmpfs
 * éphémères. La surcouche de développement, qui monte le code de l'hôte, lève ce
 * durcissement ; les surcouches de mesure le gardent, pour mesurer ce qui est
 * déployé. La publication des ports : ComposePublishingTest ; les images
 * épinglées : PinnedImagesTest.
 */
#[CoversNothing]
final class ProductionComposeTest extends TestCase
{
    #[Test]
    public function the_gateway_runs_read_only_without_privileges(): void
    {
        $gateway = ComposeFiles::gateway('docker-compose.yml');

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
        $volumes = ComposeFiles::gateway('docker-compose.yml')['volumes'] ?? null;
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

    /**
     * L'arrêt laisse au répartiteur le temps de retirer l'instance (5 s), puis aux
     * requêtes en cours celui de finir (25 s, le `grace_period` de la Caddyfile) :
     * Docker n'envoie SIGKILL qu'après leur somme.
     */
    #[Test]
    public function docker_waits_longer_than_the_drain(): void
    {
        $gateway = ComposeFiles::gateway('docker-compose.yml');
        $environment = $gateway['environment'] ?? null;
        self::assertIsArray($environment);

        self::assertSame('${CADDY_SHUTDOWN_DELAY:-5s}', $environment['CADDY_SHUTDOWN_DELAY'] ?? null);
        self::assertSame('35s', $gateway['stop_grace_period'] ?? null);
    }

    /** La page des métriques est fermée tant que l'exploitant n'a pas donné de jeton. */
    #[Test]
    public function the_metrics_token_comes_from_the_operator(): void
    {
        $environment = ComposeFiles::gateway('docker-compose.yml')['environment'] ?? null;
        self::assertIsArray($environment);

        self::assertSame('${METRICS_TOKEN:-}', $environment['METRICS_TOKEN'] ?? null);
    }

    #[Test]
    public function the_development_overlay_lifts_the_hardening(): void
    {
        $gateway = ComposeFiles::gateway('docker-compose.dev.yml');

        // Sans `!reset` ni `!override`, Compose fusionnerait ces listes avec celles
        // de la base au lieu de les remplacer.
        self::assertFalse($gateway['read_only'] ?? null);
        self::assertSame(['!reset' => []], $gateway['security_opt'] ?? null);
        self::assertSame(['!reset' => []], $gateway['cap_drop'] ?? null);
        self::assertSame(['!reset' => []], $gateway['cap_add'] ?? null);
        self::assertSame(['!override' => ['./:/app']], $gateway['volumes'] ?? null);
    }

    /**
     * D1 (a) : la surcharge de l'export lance une image déjà construite depuis
     * l'export, sans la reconstruire ni la tirer d'un registre, et ne touche à rien
     * d'autre : le durcissement de la base reste entier.
     */
    #[Test]
    public function the_export_overlay_runs_a_prebuilt_image_and_keeps_the_hardening(): void
    {
        $gateway = ComposeFiles::gateway('docker-compose.export.yml');

        self::assertSame(['image', 'pull_policy', 'build'], array_keys($gateway));
        self::assertSame(
            '${GATEWAY_IMAGE:?set GATEWAY_IMAGE to the image built from the export (CONTRIBUTING.md)}',
            $gateway['image'] ?? null,
        );
        self::assertSame('never', $gateway['pull_policy'] ?? null);
        $build = $gateway['build'] ?? null;
        self::assertIsArray($build);
        self::assertArrayHasKey('!reset', $build);
    }

    #[Test]
    public function the_measurement_overlays_keep_the_hardening(): void
    {
        $overlays = [
            'docker-compose.perf.yml',
            'docker-compose.client.yml',
            'docker-compose.bench.yml',
            'docker-compose.lab.yml',
        ];
        foreach ($overlays as $file) {
            $gateway = ComposeFiles::gateway($file);

            foreach (['read_only', 'security_opt', 'cap_drop', 'cap_add', 'volumes', 'tmpfs'] as $key) {
                self::assertArrayNotHasKey($key, $gateway, $file);
            }
        }
    }
}
