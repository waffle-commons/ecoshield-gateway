<?php

declare(strict_types=1);

namespace AppTests;

use AppTests\Helper\ComposeFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * GW-15 : le pool de threads PHP de chaque pile. Depuis FrankenPHP 1.13,
 * `num_threads` (`PHP_NUM_THREADS`) compte les threads ordinaires et les workers
 * (`WORKER_COUNT`) s'y ajoutent ; mesuré par l'API d'admin de Caddy
 * (`/frankenphp/threads`) le 2026-12-11 sur 1.13.6, puis le 2026-12-28 sur
 * 1.14.3 : le décompte n'a pas changé. Jusqu'à 1.12, le pool comptait les
 * workers : la campagne publiée a tourné sur « 4 threads / 2 workers ».
 */
#[CoversNothing]
final class ThreadPoolTest extends TestCase
{
    /** La Caddyfile lit les deux nombres dans l'environnement. L'image seule a les défauts du compose. */
    #[Test]
    public function the_caddyfile_takes_both_counts_from_the_environment(): void
    {
        $caddyfile = file_get_contents(ComposeFiles::root() . '/docker/frankenphp/Caddyfile');
        self::assertIsString($caddyfile);

        self::assertMatchesRegularExpression('/^\s*num_threads \{\$PHP_NUM_THREADS:4\}$/m', $caddyfile);
        self::assertMatchesRegularExpression('/^\s*num \{\$WORKER_COUNT:16\}$/m', $caddyfile);
    }

    /** La production : 16 workers et les 4 threads ordinaires du défaut, soit 20 threads. */
    #[Test]
    public function production_runs_sixteen_workers_and_the_default_regular_threads(): void
    {
        $environment = ComposeFiles::gateway('docker-compose.yml')['environment'] ?? null;
        self::assertIsArray($environment);

        self::assertSame('${WORKER_COUNT:-16}', $environment['WORKER_COUNT'] ?? null);
        self::assertArrayNotHasKey('PHP_NUM_THREADS', $environment);
    }

    /**
     * Le banc de mesure : 2 workers et 2 threads ordinaires, soit les 4 threads
     * de la campagne publiée. La valeur 4 de cette campagne en ferait tourner 6.
     */
    #[Test]
    public function the_measurement_stack_runs_the_published_campaigns_four_threads(): void
    {
        $environment = ComposeFiles::gateway('docker-compose.perf.yml')['environment'] ?? null;
        self::assertIsArray($environment);

        self::assertSame('2', $environment['WORKER_COUNT'] ?? null);
        self::assertSame('2', $environment['PHP_NUM_THREADS'] ?? null);
    }

    /** La machine cliente mesure la passerelle telle qu'elle est livrée : les nombres de la production. */
    #[Test]
    public function the_client_machine_runs_the_shipped_pool(): void
    {
        $environment = ComposeFiles::gateway('docker-compose.client.yml')['environment'] ?? null;
        self::assertIsArray($environment);

        self::assertSame('${WORKER_COUNT:-16}', $environment['WORKER_COUNT'] ?? null);
        self::assertSame('${PHP_NUM_THREADS:-4}', $environment['PHP_NUM_THREADS'] ?? null);
    }

    /** Le harnais relève le pool qui tourne, dans la fiche de la machine qui porte la pile. */
    #[Test]
    public function the_harness_reads_the_running_pool(): void
    {
        $record = file_get_contents(ComposeFiles::root() . '/bench/scripts/machine-record.py');
        self::assertIsString($record);
        self::assertStringContainsString('http://localhost:2019/frankenphp/threads', $record);

        $harness = file_get_contents(ComposeFiles::root() . '/bench/scripts/perf-run.sh');
        self::assertIsString($harness);
        self::assertStringContainsString('--stack < bench/scripts/machine-record.py', $harness);
    }
}
