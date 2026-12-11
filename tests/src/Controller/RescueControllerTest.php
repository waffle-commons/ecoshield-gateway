<?php

declare(strict_types=1);

namespace AppTests\Controller;

use App\Controller\RescueController;
use App\Proxy\ProxyController;
use App\Shield\ResponseCache;
use AppTests\Helper\RecordingClient;
use AppTests\Helper\StubConfig;
use AppTests\Helper\StubConnectionPool;
use AppTests\Helper\WarningRecorder;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use TypeError;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use Waffle\Commons\ErrorHandler\Renderer\JsonErrorRenderer;
use Waffle\Commons\Http\Factory\RequestFactory;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Http\Factory\UriFactory;

/**
 * Pilier 1 : les routes reprises se servent sans jamais toucher au legacy.
 */
#[CoversClass(RescueController::class)]
final class RescueControllerTest extends TestCase
{
    /** Ouvre les routes de démonstration, comme le banc et le laboratoire (`ECOSHIELD_RESCUE`). */
    private const array OPEN = ['gateway.rescue.enabled' => '1'];

    private function controller(): RescueController
    {
        $controller = new RescueController();
        $controller->setResponseFactory(new ResponseFactory());

        return $controller;
    }

    /**
     * Le monolithe : il garde la dernière requête reçue et rend toujours la même réponse.
     */
    private static function monolith(): RecordingClient
    {
        return new RecordingClient(
            new ResponseFactory()
                ->createResponse(200)
                ->withHeader('Content-Type', 'application/json')
                ->withBody(new StreamFactory()->createStream('{"served_by":"legacy-monolith"}')),
        );
    }

    private static function proxy(RecordingClient $monolith): ProxyController
    {
        return new ProxyController(
            client: $monolith,
            requestFactory: new RequestFactory(),
            upstream: new UriFactory()->createUri('http://legacy.internal:80'),
        );
    }

    /**
     * La route de démonstration statique, telle que le répartiteur l'appelle (ouverte par défaut ici).
     *
     * @param array<string, string> $config
     */
    private function product(
        string $id,
        array $config = self::OPEN,
        ?RecordingClient $monolith = null,
    ): ResponseInterface {
        return $this->controller()->product(
            $id,
            new ServerRequestFactory()->createServerRequest('GET', 'http://localhost/api/products/' . $id),
            new StubConfig($config),
            self::proxy($monolith ?? self::monolith()),
            new ResponseCache(new ArrayCache(), new StreamFactory()),
        );
    }

    /**
     * La route de lecture reprise, telle que le répartiteur l'appelle : la requête, le pool, le Shield, la
     * configuration (routes ouvertes et Shield actif par défaut) et le proxy.
     *
     * @param array<string, string> $config
     */
    private function user(
        string $id,
        StubConnectionPool $pool,
        ResponseCache $shield = new ResponseCache(new ArrayCache(), new StreamFactory()),
        array $config = self::OPEN,
        ?RecordingClient $monolith = null,
        LoggerInterface $logger = new NullLogger(),
    ): ResponseInterface {
        return $this->controller()->user(
            $id,
            new ServerRequestFactory()->createServerRequest('GET', 'http://localhost/api/users/' . $id),
            $pool,
            $shield,
            new StubConfig($config),
            self::proxy($monolith ?? self::monolith()),
            $logger,
        );
    }

    #[Test]
    public function health_reports_the_gateway_alone(): void
    {
        $response = $this->controller()->health();

        self::assertSame(200, $response->getStatusCode());

        /** @var array{status: string, gateway: string, mode: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ok', $payload['status']);
        // La sonde ne dit rien de l'amont, et c'est délibéré : redémarrer la
        // passerelle parce que le monolithe est tombé aggrave l'incident.
        self::assertSame('worker', $payload['mode']);
    }

    #[Test]
    public function a_rescued_route_is_served_by_the_gateway(): void
    {
        $monolith = self::monolith();
        $response = $this->product('42', monolith: $monolith);

        self::assertSame(200, $response->getStatusCode());

        /** @var array{id: string, name: string, served_by: string, note: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('42', $payload['id']);
        self::assertSame('ecoshield-gateway', $payload['served_by']);
        self::assertNull($monolith->lastRequest(), 'une route ouverte ne touche jamais le monolithe');
    }

    /**
     * Ce qui laisse les routes de démonstration fermées : le défaut (variable absente, celui du compose de
     * production) et toute valeur fausse.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function closedConfigurations(): iterable
    {
        yield 'variable absente' => [[]];
        yield 'vide' => [['gateway.rescue.enabled' => '']];
        yield '0' => [['gateway.rescue.enabled' => '0']];
        yield 'false' => [['gateway.rescue.enabled' => 'false']];
        yield 'off' => [['gateway.rescue.enabled' => 'off']];
    }

    /**
     * Fermées, les routes de démonstration relaient la requête au monolithe, comme l'attrape-tout : la passerelle ne
     * masque aucune route du legacy, et la base n'est jamais lue.
     *
     * @param array<string, string> $config
     */
    #[Test]
    #[DataProvider('closedConfigurations')]
    public function closed_demonstration_routes_relay_to_the_monolith(array $config): void
    {
        $products = self::monolith();
        $product = $this->product('42', $config, $products);

        self::assertSame('{"served_by":"legacy-monolith"}', (string) $product->getBody());
        $sent = $products->lastRequest();
        self::assertNotNull($sent);
        self::assertSame('/api/products/42', $sent->getUri()->getPath());

        // Une base injoignable : si la route la lisait, elle répondrait 503.
        $users = self::monolith();
        $user = $this->user('abc-123', new StubConnectionPool(unreachable: true), config: $config, monolith: $users);

        self::assertSame(200, $user->getStatusCode());
        self::assertSame('{"served_by":"legacy-monolith"}', (string) $user->getBody());
        $sent = $users->lastRequest();
        self::assertNotNull($sent);
        self::assertSame('/api/users/abc-123', $sent->getUri()->getPath());
    }

    #[Test]
    public function a_closed_demonstration_route_goes_through_the_shield_like_the_catch_all(): void
    {
        $shield = new ResponseCache(new ArrayCache(), new StreamFactory());
        $closed = ['gateway.rescue.enabled' => '0'];

        $first = $this->user('abc-123', new StubConnectionPool(unreachable: true), $shield, $closed);
        self::assertSame('MISS', $first->getHeaderLine('X-EcoShield-Cache'));

        $monolith = self::monolith();
        $second = $this->user('abc-123', new StubConnectionPool(unreachable: true), $shield, $closed, $monolith);

        self::assertSame('HIT', $second->getHeaderLine('X-EcoShield-Cache'));
        self::assertNull($monolith->lastRequest(), 'un hit ne touche pas le monolithe');
    }

    #[Test]
    public function a_rescued_db_route_returns_the_seeded_row(): void
    {
        $pool = new StubConnectionPool([
            ['id' => 'abc-123', 'email' => 'user1@bench.ecoshield.local'],
        ]);

        $response = $this->user('abc-123', $pool);

        self::assertSame(200, $response->getStatusCode());

        /** @var array{found: bool, user: array{id: string, email: string}|null, served_by: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($payload['found']);
        self::assertNotNull($payload['user']);
        self::assertSame('user1@bench.ecoshield.local', $payload['user']['email']);
        self::assertSame('ecoshield-gateway', $payload['served_by']);
    }

    #[Test]
    public function an_unknown_id_is_a_200_not_a_404(): void
    {
        // Délibéré, et c'est une contrainte de MESURE : le banc compare des
        // percentiles de latence, et deux statuts différents mélangeraient deux
        // distributions sous un même chiffre.
        $response = $this->user('inconnu', new StubConnectionPool());

        self::assertSame(200, $response->getStatusCode());

        /** @var array{found: bool, user: null} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($payload['found']);
        self::assertNull($payload['user']);
    }

    #[Test]
    public function an_unreachable_database_degrades_to_503_and_never_leaks(): void
    {
        // Sans base configurée, la passerelle reste parfaitement capable de
        // proxyfier et de servir son cache : seule CETTE route est privée de sa
        // source. C'est ce qui permet à la démonstration par défaut de tourner
        // sans PostgreSQL.
        $response = $this->user('abc-123', new StubConnectionPool(unreachable: true));

        self::assertSame(503, $response->getStatusCode());

        $body = (string) $response->getBody();
        self::assertStringContainsString('database_unavailable', $body);
        // Aucune trace, aucun DSN, aucun message du pilote : un 503 qui raconte
        // la topologie interne est une fuite d'information.
        self::assertStringNotContainsString('no healthy connection', $body);
    }

    #[Test]
    public function an_unreachable_database_is_reported_as_a_warning(): void
    {
        $logger = new WarningRecorder();

        $response = $this->user('abc-123', new StubConnectionPool(unreachable: true), logger: $logger);

        self::assertSame(503, $response->getStatusCode());
        // Le 503 ne dit rien au client ; le journal, lui, dit pourquoi.
        self::assertCount(1, $logger->warnings);
    }

    #[Test]
    public function a_driver_error_degrades_to_503_with_a_warning(): void
    {
        $logger = new WarningRecorder();

        $response = $this->user(
            'abc-123',
            new StubConnectionPool(failure: self::driverError('08006', 'server closed the connection unexpectedly')),
            logger: $logger,
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertCount(1, $logger->warnings);
        self::assertStringNotContainsString('SQLSTATE', (string) $response->getBody());
    }

    /**
     * Des requêtes que la base refuse (SQLSTATE de classe 42), telles que les
     * pilotes les rapportent, ou déjà enveloppées par le pool.
     *
     * @return iterable<string, array{Throwable}>
     */
    public static function refusedQueries(): iterable
    {
        yield '42P01, la table absente (PostgreSQL)' => [self::driverError('42P01', 'relation "users" does not exist')];
        yield '42703, la colonne absente (PostgreSQL)' => [self::driverError('42703', 'column "email" does not exist')];
        yield '42000, la syntaxe (MySQL)' => [self::driverError('42000', 'You have an error in your SQL syntax')];
        yield '42501, les droits, enveloppée par le pool' => [
            new DatabaseException('permission denied for table users', '42501'),
        ];
    }

    /**
     * GW-13 : une requête refusée ne dit rien de la disponibilité de la base.
     * Elle n'est pas déguisée en 503 : elle remonte, comme un bogue.
     */
    #[Test]
    #[DataProvider('refusedQueries')]
    public function a_refused_query_is_never_disguised_as_an_unavailable_database(Throwable $refused): void
    {
        $this->expectExceptionObject($refused);

        $this->user('abc-123', new StubConnectionPool(failure: $refused));
    }

    /**
     * Ce que le client en reçoit : le gestionnaire d'erreurs tel que la passerelle
     * l'assemble (AppKernelFactory), hors debug. Un 500 qui ne nomme ni la base ni
     * la requête.
     */
    #[Test]
    #[DataProvider('refusedQueries')]
    public function the_gateway_answers_a_refused_query_with_a_500_that_names_nothing(Throwable $refused): void
    {
        $failing = new readonly class($refused) implements RequestHandlerInterface {
            public function __construct(
                private Throwable $failure,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->failure;
            }
        };
        $handler = new ErrorHandlerMiddleware(
            renderer: new JsonErrorRenderer(new ResponseFactory(), false),
            logger: new NullLogger(),
        );

        $response = $handler->process(
            new ServerRequestFactory()->createServerRequest('GET', 'http://localhost/api/users/abc-123'),
            $failing,
        );

        self::assertSame(500, $response->getStatusCode());
        /** @var array{status: int, detail: string} $problem */
        $problem = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(500, $problem['status']);
        self::assertSame('Internal Server Error', $problem['detail']);
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function programmingErrors(): iterable
    {
        yield 'TypeError' => [new TypeError('a bug in the lookup')];
        yield 'LogicException' => [new LogicException('a bug in the lookup')];
    }

    /**
     * Un bogue n'est pas une base indisponible : il remonte jusqu'à
     * ErrorHandlerMiddleware au lieu de se déguiser en 503.
     */
    #[Test]
    #[DataProvider('programmingErrors')]
    public function a_programming_error_is_never_disguised_as_an_unavailable_database(Throwable $error): void
    {
        $this->expectExceptionObject($error);

        $this->user('abc-123', new StubConnectionPool(failure: $error));
    }

    #[Test]
    public function the_shield_answers_a_repeated_read_without_the_database(): void
    {
        $shield = new ResponseCache(new ArrayCache(), new StreamFactory());
        $first = $this->user(
            'abc-123',
            new StubConnectionPool([
                ['id' => 'abc-123', 'email' => 'user1@bench.ecoshield.local'],
            ]),
            $shield,
        );
        self::assertSame('MISS', $first->getHeaderLine('X-EcoShield-Cache'));

        // Base désormais injoignable : seul le Shield peut encore répondre 200.
        $second = $this->user('abc-123', new StubConnectionPool(unreachable: true), $shield);

        self::assertSame(200, $second->getStatusCode());
        self::assertSame('HIT', $second->getHeaderLine('X-EcoShield-Cache'));
        self::assertStringContainsString('user1@bench.ecoshield.local', (string) $second->getBody());
    }

    #[Test]
    public function a_database_outage_is_never_cached(): void
    {
        // Un 503 n'est pas une représentation : le mettre en cache prolongerait
        // la panne au-delà du retour de la base.
        $shield = new ResponseCache(new ArrayCache(), new StreamFactory());
        self::assertSame(
            503,
            $this->user('abc-123', new StubConnectionPool(unreachable: true), $shield)->getStatusCode(),
        );

        $recovered = $this->user(
            'abc-123',
            new StubConnectionPool([
                ['id' => 'abc-123', 'email' => 'user1@bench.ecoshield.local'],
            ]),
            $shield,
        );

        self::assertSame(200, $recovered->getStatusCode());
        self::assertSame('MISS', $recovered->getHeaderLine('X-EcoShield-Cache'));
    }

    #[Test]
    public function with_the_rescue_cache_off_every_read_goes_to_the_database(): void
    {
        // La configuration du banc : la lecture comparée doit rester la même
        // requête des deux côtés, jamais un hit contre une requête en base.
        $shield = new ResponseCache(new ArrayCache(), new StreamFactory());
        $off = [...self::OPEN, 'gateway.rescue.cache' => 'false'];
        $first = $this->user(
            'abc-123',
            new StubConnectionPool([
                ['id' => 'abc-123', 'email' => 'user1@bench.ecoshield.local'],
            ]),
            $shield,
            $off,
        );
        self::assertFalse($first->hasHeader('X-EcoShield-Cache'));

        $second = $this->user('abc-123', new StubConnectionPool(unreachable: true), $shield, $off);

        self::assertSame(503, $second->getStatusCode());
    }

    #[Test]
    public function the_memory_probe_is_closed_unless_diagnostics_are_enabled(): void
    {
        // Absence de la clé = fermeture. C'est le cas par défaut en production :
        // publier l'empreinte mémoire renseigne un attaquant sur l'effet de ses
        // requêtes, et un défaut qui s'ouvre tout seul serait le vrai défaut.
        $response = $this->controller()->memory(new StubConfig());

        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function an_explicitly_falsey_flag_keeps_the_memory_probe_closed(): void
    {
        // `%env(...)%` rend une chaîne : "0" et "false" doivent fermer, sans quoi
        // toute valeur non vide ouvrirait la sonde.
        foreach (['0', 'false', ''] as $flag) {
            $response = $this->controller()->memory(new StubConfig(['gateway.diagnostics' => $flag]));

            self::assertSame(404, $response->getStatusCode(), sprintf('le drapeau "%s" doit fermer la sonde', $flag));
        }
    }

    #[Test]
    public function the_memory_probe_reports_both_resolutions_of_the_worker_heap(): void
    {
        $response = $this->controller()->memory(new StubConfig(['gateway.diagnostics' => '1']));

        self::assertSame(200, $response->getStatusCode());

        /** @var array{heap_bytes: int, heap_real_bytes: int, peak_bytes: int, peak_real_bytes: int} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);

        // Le tas fin est mesuré à l'octet, le tas « réel » par blocs réclamés à
        // l'OS : le second borne donc toujours le premier. Un relevé qui
        // violerait cet ordre signalerait qu'on lit deux grandeurs sans rapport.
        self::assertGreaterThan(0, $payload['heap_bytes']);
        self::assertGreaterThanOrEqual($payload['heap_bytes'], $payload['heap_real_bytes']);
        self::assertGreaterThanOrEqual($payload['heap_bytes'], $payload['peak_bytes']);
        self::assertGreaterThanOrEqual($payload['peak_bytes'], $payload['peak_real_bytes']);
    }

    /** Une erreur du pilote telle que PDO la lève : le SQLSTATE dans `errorInfo`. */
    private static function driverError(string $sqlState, string $message): PDOException
    {
        $error = new PDOException('SQLSTATE[' . $sqlState . ']: ' . $message);
        $error->errorInfo = [$sqlState, 7, $message];

        return $error;
    }
}
