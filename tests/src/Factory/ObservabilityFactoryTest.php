<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\ObservabilityFactory;
use AppTests\Helper\ReachedHandler;
use AppTests\Helper\StubConfig;
use AppTests\Helper\WarningRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;
use Waffle\Commons\Telemetry\Exception\InvalidMetricsTokenException;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;

/**
 * Les métriques et les sondes : une seule règle d'accès, fermée tant que l'exploitant
 * n'a donné ni jeton ni adresse.
 */
#[CoversClass(ObservabilityFactory::class)]
final class ObservabilityFactoryTest extends TestCase
{
    private const string PAGE = '/waffle-metrics';

    #[\Override]
    protected function setUp(): void
    {
        apcu_clear_cache();
    }

    #[Test]
    public function the_metrics_page_is_relayed_like_any_path_until_it_is_opened(): void
    {
        $next = new ReachedHandler();
        $page = self::factory(new StubConfig())->metricsPage();

        // Vide vaut absent : la variable existe toujours dans le compose.
        self::assertSame(204, $page->process(self::request(self::PAGE), $next)->getStatusCode());
        $empty = self::factory(new StubConfig(['waffle.telemetry.metrics.token' => '']))->metricsPage();
        self::assertSame(204, $empty->process(self::request(self::PAGE, 'Bearer '), $next)->getStatusCode());
        self::assertSame(2, $next->calls);
    }

    #[Test]
    public function the_token_opens_the_metrics_page(): void
    {
        $token = bin2hex(random_bytes(32));
        $factory = self::factory(new StubConfig(['waffle.telemetry.metrics.token' => $token]));
        $factory->metrics->increment('ecoshield_test_total');

        $response = $factory->metricsPage()->process(
            self::request(self::PAGE, 'Bearer ' . $token),
            new ReachedHandler(),
        );

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('ecoshield_test_total 1', $body);
        self::assertStringContainsString('waffle_memory_usage_bytes', $body);
        self::assertStringContainsString('waffle_metrics_series_dropped_total', $body);
    }

    #[Test]
    public function an_allowed_address_opens_it_too(): void
    {
        $page = self::factory(
            new StubConfig([], [
                'waffle.telemetry.metrics.allowed_ips' => ['192.0.2.10'],
            ]),
        )
            ->metricsPage();

        self::assertSame(200, $page->process(self::request(self::PAGE), new ReachedHandler())->getStatusCode());
    }

    #[Test]
    public function a_refused_token_leaves_a_warning_with_the_client(): void
    {
        $journal = new WarningRecorder();
        $page = self::factory(new StubConfig([
            'waffle.telemetry.metrics.token' => bin2hex(random_bytes(32)),
        ]), $journal)
            ->metricsPage();

        $page->process(self::request(self::PAGE, 'Bearer inconnu'), new ReachedHandler());

        self::assertCount(1, $journal->warnings);
        self::assertSame('192.0.2.10', $journal->contexts[0]['ip'] ?? null);
    }

    /** Un jeton devinable arrête le démarrage, dans tout environnement : jamais une page entrouverte. */
    #[Test]
    public function a_weak_token_refuses_to_start(): void
    {
        $this->expectException(InvalidMetricsTokenException::class);

        self::factory(new StubConfig(['waffle.telemetry.metrics.token' => str_repeat('a', 8)]))->metricsPage();
    }

    #[Test]
    public function the_counters_live_in_the_shared_memory_of_the_instance(): void
    {
        self::assertInstanceOf(ApcuMetricStore::class, ObservabilityFactory::sharedStore());
    }

    /** Sans APCu, rien ne se compte, et la page donne encore l'état du worker qui répond. */
    #[Test]
    public function without_shared_memory_the_page_still_describes_the_worker(): void
    {
        $token = bin2hex(random_bytes(32));
        $factory = self::factory(new StubConfig(['waffle.telemetry.metrics.token' => $token]), store: null);
        self::assertInstanceOf(NullMetricsRegistry::class, $factory->metrics);

        $body = (string) $factory
            ->metricsPage()
            ->process(self::request(self::PAGE, 'Bearer ' . $token), new ReachedHandler())
            ->getBody();

        self::assertStringContainsString('waffle_memory_usage_bytes', $body);
        self::assertStringNotContainsString('waffle_metrics_series_dropped_total', $body);
    }

    #[Test]
    public function the_probes_answer_everyone_and_detail_only_to_the_token(): void
    {
        $token = bin2hex(random_bytes(32));
        $next = new ReachedHandler();
        $probes = self::factory(new StubConfig([
            'waffle.telemetry.metrics.token' => $token,
        ]))
            ->probes(new ReadinessProbe());

        $alive = $probes->process(self::request('/healthz'), $next);
        self::assertSame([200, '{"status":"ok"}'], [$alive->getStatusCode(), (string) $alive->getBody()]);

        $public = $probes->process(self::request('/readyz'), $next);
        self::assertSame([200, '{"status":"ok"}'], [$public->getStatusCode(), (string) $public->getBody()]);

        $detailed = $probes->process(self::request('/readyz', 'Bearer ' . $token), $next);
        self::assertStringContainsString('"checks"', (string) $detailed->getBody());

        // Aucune des trois n'est partie vers le monolithe.
        self::assertSame(0, $next->calls);
    }

    private static function factory(
        StubConfig $config,
        LoggerInterface $logger = new NullLogger(),
        ?ApcuMetricStore $store = new ApcuMetricStore('ecoshield-test:'),
    ): ObservabilityFactory {
        return new ObservabilityFactory($config, $logger, new ResponseFactory(), new StreamFactory(), $store);
    }

    private static function request(string $path, string $authorization = ''): ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest('GET', 'http://localhost' . $path, [
            'REMOTE_ADDR' => '192.0.2.10',
        ]);

        return $authorization === '' ? $request : $request->withHeader('Authorization', $authorization);
    }
}
