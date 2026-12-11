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
 * déployé. Les images tirées d'un registre sont épinglées par digest, un seul par
 * image.
 */
#[CoversNothing]
final class ProductionComposeTest extends TestCase
{
    /** Une adresse de publication sur la boucle locale : littérale, ou une variable qui y revient par défaut. */
    private const string LOOPBACK = '/^(127\.0\.0\.1|\$\{[A-Z_]+:-127\.0\.0\.1\}):/';

    /** Une image épinglée : `dépôt:étiquette@sha256:<64 hexadécimaux>`. */
    private const string PINNED = '/^([\w.\/-]+:[\w.-]+)@(sha256:[0-9a-f]{64})$/';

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
     * Seule la passerelle est publiée au-delà de la boucle locale, dans tous les
     * fichiers compose du dépôt. Le monolithe du banc est un legacy figé, avec ses
     * avis de sécurité connus (bench/legacy-symfony/README.md) : ni lui ni une base
     * ne se retrouvent sur un réseau partagé par défaut.
     */
    #[Test]
    public function only_the_gateway_is_published_beyond_loopback(): void
    {
        $published = 0;
        foreach (self::files(dirname(__DIR__, 2) . '/docker-compose*.yml') as $file) {
            foreach (array_filter(self::services($file), is_array(...)) as $name => $service) {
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
     * toutes les interfaces. Le compose de production ne change pas.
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
                self::gateway($file)['ports'] ?? null,
                $file,
            );
        }

        self::assertSame(['${GATEWAY_PORT:-8099}:80'], self::gateway('docker-compose.yml')['ports'] ?? null);
    }

    /**
     * Une image tirée d'un registre l'est par digest, et une même image porte le
     * même digest partout : dans chaque fichier compose comme dans la CI, qui lance
     * le Redis de la pile pour ses tests. Une montée qui oublierait un fichier ferait
     * tourner deux images différentes sous le même nom.
     */
    #[Test]
    public function every_pulled_image_is_pinned_with_one_digest_everywhere(): void
    {
        $images = [];
        foreach (self::files(dirname(__DIR__, 2) . '/docker-compose*.yml') as $file) {
            foreach (array_filter(self::services($file), is_array(...)) as $name => $service) {
                // Une image construite ici (`build`), ou retirée (`!reset`), ne se tire pas.
                if (array_key_exists('build', $service) || !is_string($service['image'] ?? null)) {
                    continue;
                }

                $images[basename($file) . ' ' . $name] = $service['image'];
            }
        }

        $workflow = yaml_parse_file(dirname(__DIR__, 2) . '/.github/workflows/main.yml');
        self::assertIsArray($workflow);
        $jobs = $workflow['jobs'] ?? null;
        self::assertIsArray($jobs);
        foreach ($jobs as $job => $definition) {
            self::assertIsArray($definition);
            $services = $definition['services'] ?? [];
            self::assertIsArray($services);
            foreach ($services as $name => $service) {
                self::assertIsArray($service);
                $images['main.yml ' . $job . ' ' . $name] = $service['image'] ?? null;
            }
        }

        $digests = [];
        foreach ($images as $where => $image) {
            self::assertIsString($image, $where);
            $parts = [];
            self::assertSame(1, preg_match(self::PINNED, $image, $parts), $where);
            $reference = $parts[1] ?? null;
            $digest = $parts[2] ?? null;
            self::assertIsString($reference, $where);
            self::assertIsString($digest, $where);
            $digests[$reference][$digest][] = $where;
        }

        foreach ($digests as $reference => $seen) {
            self::assertCount(1, $seen, $reference . ' : ' . implode(' ; ', array_keys($seen)));
        }

        // La pile, le laboratoire, le banc et la CI : sans eux, le test ne prouverait rien.
        self::assertArrayHasKey('redis:7-alpine', $digests);
        self::assertArrayHasKey('postgres:17-alpine', $digests);
    }

    /**
     * Les fichiers que désigne un motif, au moins un : un motif qui ne désigne plus
     * rien rendrait le test vide sans le dire.
     *
     * @return list<string>
     */
    private static function files(string $pattern): array
    {
        $files = glob($pattern);
        self::assertIsArray($files, $pattern);
        self::assertNotSame([], $files, $pattern);

        return $files;
    }

    /**
     * Les services d'un fichier compose, les étiquettes de fusion de Compose
     * (`!reset`, `!override`) gardées dans la valeur lue.
     */
    private static function services(string $path): array
    {
        $tagged = static fn(string $tag): Closure => static fn(array|string $value): array => [$tag => $value];
        // Arguments positionnels : l'extension ne déclare pas ses valeurs par défaut,
        // un argument nommé ne peut donc pas sauter `pos` et `ndocs`.
        $documents = 0;
        $compose = yaml_parse_file($path, 0, $documents, [
            '!reset' => $tagged('!reset'),
            '!override' => $tagged('!override'),
        ]);
        self::assertSame(1, $documents);
        self::assertIsArray($compose);
        $services = $compose['services'] ?? null;
        self::assertIsArray($services);

        return $services;
    }

    /**
     * Le service `gateway` d'un fichier compose de la racine.
     *
     * @return array<array-key, bool|int|string|array<array-key, string|array<array-key, string|array<array-key, string>>>>
     */
    private static function gateway(string $file): array
    {
        $gateway = self::services(dirname(__DIR__, 2) . '/' . $file)['gateway'] ?? null;
        self::assertIsArray($gateway);

        /** @var array<array-key, bool|int|string|array<array-key, string|array<array-key, string|array<array-key, string>>>> $gateway */
        return $gateway;
    }
}
