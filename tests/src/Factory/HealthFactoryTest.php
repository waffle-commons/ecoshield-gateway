<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\HealthFactory;
use AppTests\Helper\StubConfig;
use AppTests\Helper\StubConnectionPool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Cache\Factory\CacheFactory;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionPoolInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Pipeline\Health\CheckOutcome;
use Waffle\Commons\Pipeline\Health\ReadinessReport;

/**
 * Ce que `/readyz` juge : la passerelle, jamais ses dépendances, sauf celle qu'un
 * déploiement déclare indispensable. Toutes les instances partagent Redis, la base et
 * le monolithe : une dépendance qui les retirerait toutes du répartiteur ferait d'une
 * panne partielle une panne totale. Il lui suffirait de répondre trop lentement : une
 * dépendance qui n'est pas déclarée n'est donc même pas interrogée.
 */
#[CoversClass(HealthFactory::class)]
final class HealthFactoryTest extends TestCase
{
    #[Test]
    public function no_dependency_is_asked_by_default(): void
    {
        $report = self::report(new StubConfig(), new StubConnectionPool(unreachable: true), self::unreachableRedis());

        self::assertTrue($report->isReady());
        self::assertSame([], self::outcomes($report));
        self::assertSame([], HealthFactory::required(new StubConfig()));
    }

    #[Test]
    public function a_dependency_declared_required_takes_the_instance_out(): void
    {
        $config = self::requiring('db.pool', 'cache');

        $up = self::report($config);
        self::assertTrue($up->isReady());
        self::assertSame(['cache' => true, 'db.pool' => true], self::outcomes($up));

        $withoutDatabase = self::report($config, new StubConnectionPool(unreachable: true));
        self::assertFalse($withoutDatabase->isReady());
        self::assertSame(['cache' => true, 'db.pool' => false], self::outcomes($withoutDatabase));

        $withoutRedis = self::report($config, cache: self::unreachableRedis());
        self::assertFalse($withoutRedis->isReady());
        self::assertSame(['cache' => false, 'db.pool' => true], self::outcomes($withoutRedis));
    }

    #[Test]
    public function only_the_declared_dependency_is_asked(): void
    {
        $report = self::report(self::requiring('cache'), new StubConnectionPool(unreachable: true));

        self::assertTrue($report->isReady());
        self::assertSame(['cache' => true], self::outcomes($report));
    }

    /** Une faute de frappe dans la liste se voit : l'instance ne se déclare jamais disponible. */
    #[Test]
    public function an_unknown_required_name_is_never_ready(): void
    {
        $report = self::report(self::requiring('db_pool'));

        self::assertFalse($report->isReady());
        self::assertSame(['db_pool'], $report->missing);
    }

    #[Test]
    public function the_drain_marker_takes_the_instance_out_until_it_is_gone(): void
    {
        $marker = dirname(__DIR__, 3) . '/var/draining-' . bin2hex(random_bytes(6));
        $config = new StubConfig(['waffle.health.drain_marker' => $marker]);
        self::assertTrue(self::report($config)->isReady());

        self::assertTrue(touch($marker));
        try {
            $draining = self::report($config);
        } finally {
            unlink($marker);
        }

        self::assertFalse($draining->isReady());
        self::assertTrue($draining->draining);
        self::assertTrue(self::report($config)->isReady());
    }

    private static function report(
        StubConfig $config,
        ConnectionPoolInterface $pool = new StubConnectionPool(),
        CacheInterface $cache = new ArrayCache(),
    ): ReadinessReport {
        return HealthFactory::readiness($config, $pool, $cache, new NullMetricsRegistry())->run();
    }

    private static function requiring(string ...$names): StubConfig
    {
        return new StubConfig(['waffle.health.required' => implode(', ', $names)]);
    }

    /** Le vrai adaptateur Redis, sur un port où rien n'écoute. */
    private static function unreachableRedis(): CacheInterface
    {
        return new CacheFactory()->create('redis', ['dsn' => 'redis://127.0.0.1:1', 'prefix' => 'ecoshield:']);
    }

    /**
     * Chaque dépendance interrogée, par nom, et si elle répond. Toutes sont indispensables.
     *
     * @return array<string, bool>
     */
    private static function outcomes(ReadinessReport $report): array
    {
        $outcomes = [];
        foreach ($report->outcomes as $outcome) {
            self::assertInstanceOf(CheckOutcome::class, $outcome);
            self::assertTrue($outcome->critical);
            $outcomes[$outcome->name] = $outcome->isUp();
        }

        return $outcomes;
    }
}
