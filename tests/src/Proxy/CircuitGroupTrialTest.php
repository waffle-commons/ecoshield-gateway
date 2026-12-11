<?php

declare(strict_types=1);

namespace AppTests\Proxy;

use App\Exception\GatewayException;
use App\Factory\UpstreamClientFactory;
use App\Proxy\ProxyController;
use AppTests\Helper\PrefixFailingClient;
use AppTests\Helper\ProxyFixture;
use AppTests\Helper\RecordingDispatcher;
use AppTests\Helper\StubConfig;
use AppTests\Helper\TestRedis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Redis;
use Waffle\Commons\Contracts\CircuitBreaker\Enum\CircuitState;
use Waffle\Commons\Contracts\CircuitBreaker\Event\CircuitStateChanged;
use Waffle\Commons\Contracts\CircuitBreaker\Exception\CircuitOpenExceptionInterface;
use Waffle\Commons\HttpClient\Resilience\CircuitBreakerClient;
use Waffle\Commons\HttpClient\Resilience\CircuitObservers;
use Waffle\Commons\HttpClient\Resilience\RetryingClient;

/**
 * GW-12 : l'essai de `CircuitBreakerClient::withCircuitGroup()`, en test seulement
 * (décision du 2026-12-05). Le câblage de production ne change pas.
 *
 * La passerelle n'a qu'un amont, donc qu'un circuit : une famille de routes en
 * panne l'ouvre pour toutes les autres. L'essai compose la pile de la passerelle
 * (ses politiques et son stockage Redis, tels qu'UpstreamClientFactory les lit)
 * avec un groupe par préfixe de chemin, et la fait traverser par le vrai
 * ProxyController, contre un vrai Redis.
 */
#[CoversClass(ProxyController::class)]
#[CoversClass(UpstreamClientFactory::class)]
final class CircuitGroupTrialTest extends TestCase
{
    /** Trois tentatives par requête, et un circuit qui s'ouvre au troisième échec sur trois appels. */
    private const array CONFIG = [
        'waffle.http_client.resilience.base_delay_ms' => '1',
        'waffle.http_client.resilience.max_delay_ms' => '1',
        'waffle.http_client.resilience.max_attempts' => '3',
        'waffle.http_client.breaker.minimum_calls' => '3',
        'waffle.http_client.breaker.failure_rate_percent' => '50',
    ];

    #[Test]
    public function the_failures_of_one_route_group_open_only_its_circuit(): void
    {
        // Une origine neuve à chaque exécution : aucun état hérité d'un passage précédent.
        $upstream = 'http://trial-' . bin2hex(random_bytes(6)) . '.internal:8080';
        $config = new StubConfig([...self::CONFIG, 'waffle.http_client.breaker.redis_dsn' => TestRedis::dsn()]);
        $transport = new PrefixFailingClient('/reports/');
        $events = new RecordingDispatcher();
        $breaker = new CircuitBreakerClient(
            $transport,
            UpstreamClientFactory::circuitStorage($config),
            UpstreamClientFactory::breakerPolicy($config),
            new CircuitObservers(events: $events, logger: new NullLogger()),
        )->withCircuitGroup(self::groupOf(...));
        $proxy = ProxyFixture::controller(
            new RetryingClient($breaker, UpstreamClientFactory::retryPolicy($config)),
            $upstream,
        );

        try {
            // Les trois tentatives échouent : 502, et le troisième échec ouvre le circuit du groupe.
            self::assertSame(502, self::failureOf($proxy, '/reports/1')->getCode());
            self::assertSame(3, $transport->failed);

            // Le groupe échoue désormais sans appeler l'amont : 503, aucune nouvelle tentative.
            $refused = self::failureOf($proxy, '/reports/2');
            self::assertSame(503, $refused->getCode());
            self::assertInstanceOf(CircuitOpenExceptionInterface::class, $refused->getPrevious());
            self::assertSame(3, $transport->failed);

            // Le reste de l'amont passe toujours, par le circuit de l'origine.
            $served = $proxy->proxy(ProxyFixture::request(uri: 'http://gateway.test/orders/42'));
            self::assertSame(200, $served->getStatusCode());
            self::assertSame(1, $transport->served);

            // Une seule transition, celle du groupe ; son nom est « origine groupe ».
            self::assertEquals(
                [new CircuitStateChanged($upstream . ' reports', CircuitState::Closed, CircuitState::Open)],
                $events->events,
            );
            self::assertSame('open', self::stateIn($upstream . ' reports'));
            self::assertSame('closed', self::stateIn($upstream));
        } finally {
            self::redis()->del('ecoshield:circuit:' . $upstream . ' reports', 'ecoshield:circuit:' . $upstream);
        }
    }

    /**
     * Le groupe d'une requête : `reports` sous `/reports/`, le circuit de l'origine
     * partout ailleurs. Un ensemble fixe et petit : chaque groupe est un circuit,
     * donc une clé Redis, jamais un chemin brut qu'un client choisirait.
     */
    private static function groupOf(RequestInterface $request): string
    {
        return str_starts_with($request->getUri()->getPath(), '/reports/') ? 'reports' : '';
    }

    private static function failureOf(ProxyController $proxy, string $path): GatewayException
    {
        try {
            $proxy->proxy(ProxyFixture::request(uri: 'http://gateway.test' . $path));
        } catch (GatewayException $e) {
            return $e;
        }

        self::fail('Expected a GatewayException for ' . $path . '.');
    }

    /** L'état que le script Lua du stockage a écrit dans le hachage du circuit. */
    private static function stateIn(string $circuit): string
    {
        $state = self::redis()->hGet('ecoshield:circuit:' . $circuit, 'state');
        self::assertIsString($state);

        return $state;
    }

    private static function redis(): Redis
    {
        $parts = parse_url(TestRedis::dsn());
        self::assertIsArray($parts);
        $redis = new Redis();
        $redis->connect($parts['host'] ?? 'waffle-redis', $parts['port'] ?? 6379, 1.0);

        return $redis;
    }
}
