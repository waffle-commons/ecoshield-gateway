<?php

declare(strict_types=1);

namespace AppTests;

use App\Factory\UpstreamClientFactory;
use AppTests\Helper\ComposeFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Config\Config;

/**
 * Les valeurs livrées face à un monolithe figé, qui accepte la connexion et se tait. Un
 * worker qui l'attend ne donne qu'un échec par `total_timeout_ms` : hors de ces relations,
 * le circuit ne s'ouvre jamais, et les routes reprises restent arrêtées avec lui.
 */
#[CoversNothing]
final class OutageSettingsTest extends TestCase
{
    #[Test]
    public function a_frozen_monolith_opens_the_circuit(): void
    {
        $config = self::shipped();
        $breaker = UpstreamClientFactory::breakerPolicy($config);
        $workers = ComposeFiles::gateway('docker-compose.yml')['environment']['WORKER_COUNT'] ?? null;
        self::assertIsString($workers);
        $default = [];
        self::assertSame(1, preg_match('/^\$\{WORKER_COUNT:-(\d+)}$/', $workers, $default));

        // Tous les workers pris, une fenêtre contient au moins un échec de chacun.
        self::assertGreaterThanOrEqual(
            UpstreamClientFactory::timeouts($config)->totalMs,
            $breaker->windowSeconds * 1000,
        );
        self::assertLessThanOrEqual((int) ($default[1] ?? 0), $breaker->minimumCalls);
    }

    #[Test]
    public function a_transfer_that_used_up_its_delay_is_not_retried(): void
    {
        $config = self::shipped();

        self::assertLessThanOrEqual(
            UpstreamClientFactory::timeouts($config)->totalMs,
            UpstreamClientFactory::retryPolicy($config)->budgetMs,
        );
    }

    private static function shipped(): Config
    {
        return new Config(configDir: ComposeFiles::root() . '/config', environment: 'prod');
    }
}
