<?php

declare(strict_types=1);

namespace AppTests;

use App\Factory\AppKernelFactory;
use App\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;
use RuntimeException;
use Waffle\Commons\Config\DotEnv;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Http\ClientIpResolverInterface;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Security\Middleware\SecurityMiddleware;

/**
 * Test de fumée du boot.
 *
 * Les tests unitaires ci-à-côté prouvent chaque pièce isolément ; celui-ci
 * prouve qu'elles s'assemblent. C'est la différence qui compte : la passerelle
 * peut avoir toutes ses classes correctes et rester incapable de démarrer parce
 * qu'un service n'est pas enregistré, une route pas découverte ou un middleware
 * mal ordonné — exactement le genre de panne qu'un contrôleur testé en direct ne
 * verra jamais, puisqu'il court-circuite le pipeline.
 *
 * L'amont configuré pointe volontairement vers un hôte invalide : seules les
 * routes reprises répondent, et la seule requête relayée (une route de
 * démonstration fermée) prouve qu'elle part vers le proxy, sans réponse. Redis l'est,
 * parce que le limiteur voit tout le trafic ; chaque requête vient d'une adresse
 * tirée au hasard, pour ne jamais hériter du seau d'une exécution précédente.
 */
#[CoversClass(AppKernelFactory::class)]
#[CoversClass(Kernel::class)]
final class BootSmokeTest extends TestCase
{
    #[Test]
    public function the_gateway_assembles(): void
    {
        self::assertInstanceOf(Kernel::class, self::kernel());
    }

    /**
     * La fabrique lit le registre qu'on lui passe, et lui seul : ni le `.env`, ni
     * l'environnement du processus derrière le dos de l'appelant.
     */
    #[Test]
    public function the_factory_reads_the_registry_it_is_given_and_nothing_else(): void
    {
        $registry = self::registry();

        // Le processus ouvre les routes de démonstration ; le registre transmis, non.
        putenv('ECOSHIELD_RESCUE=1');
        try {
            $kernel = AppKernelFactory::create(root: self::root(), envRegistry: $registry, env: 'dev', debug: true);
        } finally {
            putenv('ECOSHIELD_RESCUE');
        }

        $response = $kernel->handle(
            new ServerRequestFactory()
                ->createServerRequest('GET', 'http://localhost/api/products/42', self::peer())
                ->withHeader('Host', 'localhost'),
        );

        // Fermée, la route relaie vers un amont mort : la réponse ne vient pas du worker.
        self::assertStringNotContainsString('"served_by"', (string) $response->getBody());
    }

    /**
     * Le kernel trouve sa racine dans la configuration que la fabrique lui
     * construit : aucune constante globale, ni dans l'amorce des tests ni dans
     * public/index.php, et une requête traverse pourtant tout le pipeline.
     */
    #[Test]
    public function the_kernel_finds_its_root_without_a_global_constant(): void
    {
        self::assertFalse(defined('APP_ROOT'));

        $response = self::kernel()
            ->handle(
                new ServerRequestFactory()
                    ->createServerRequest('GET', 'http://localhost/__ecoshield/health', self::peer())
                    ->withHeader('Host', 'localhost'),
            );

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * La racine vient de la fabrique, jamais du registre : une valeur du même
     * nom dans le `.env` ou l'environnement ne déplace pas l'application.
     */
    #[Test]
    public function the_root_is_the_one_the_factory_receives(): void
    {
        $kernel = self::kernel(['ECOSHIELD_ROOT' => '/ailleurs']);

        self::assertInstanceOf(Kernel::class, $kernel);
        self::assertSame(self::root(), $kernel->config->getString('waffle.paths.root'));
    }

    /**
     * Toute valeur d'APP_ENV autre que dev ou test compte comme une production :
     * le banc, et une faute de frappe, compris.
     *
     * @return iterable<string, array{string}>
     */
    public static function productionEnvironments(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'bench' => ['bench'];
        yield 'staging' => ['staging'];
        yield 'valeur inconnue' => ['preprod'];
    }

    #[Test]
    #[DataProvider('productionEnvironments')]
    public function debug_is_refused_outside_dev_and_test(string $env): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/APP_DEBUG/');

        AppKernelFactory::create(root: self::root(), envRegistry: self::registry(), env: $env, debug: true);
    }

    #[Test]
    public function the_health_probe_answers_through_the_real_pipeline(): void
    {
        $kernel = self::kernel();

        $response = $kernel->handle(
            new ServerRequestFactory()
                ->createServerRequest('GET', 'http://localhost/__ecoshield/health', self::peer())
                ->withHeader('Host', 'localhost'),
        );

        self::assertSame(200, $response->getStatusCode());

        /** @var array{status: string, gateway: string, mode: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ok', $payload['status']);
        self::assertSame('ecoshield', $payload['gateway']);
        // Le limiteur est monté dans le vrai pipeline, avec la capacité livrée.
        self::assertSame('600', $response->getHeaderLine('RateLimit-Limit'));
    }

    #[Test]
    public function the_default_configuration_relays_the_demonstration_routes(): void
    {
        $kernel = self::kernel();

        $response = $kernel->handle(
            new ServerRequestFactory()
                ->createServerRequest('GET', 'http://localhost/api/products/42', self::peer())
                ->withHeader('Host', 'localhost'),
        );

        // Sans ECOSHIELD_RESCUE, la requête part vers le monolithe, dont l'amont
        // est mort ici : la réponse vient du proxy, jamais du worker.
        self::assertNotSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('"served_by"', (string) $response->getBody());
    }

    #[Test]
    public function a_rescued_route_is_resolved_by_the_router(): void
    {
        // Le banc et le laboratoire ouvrent les routes de démonstration.
        $kernel = self::kernel(['ECOSHIELD_RESCUE' => '1']);

        $response = $kernel->handle(
            new ServerRequestFactory()
                ->createServerRequest('GET', 'http://localhost/api/products/42', self::peer())
                ->withHeader('Host', 'localhost'),
        );

        self::assertSame(200, $response->getStatusCode());

        /** @var array{id: string, served_by: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('42', $payload['id']);
        // La preuve que le routage a bien préféré la route reprise à
        // l'attrape-tout : le proxy n'aurait pas pu répondre, son amont est mort.
        self::assertSame('ecoshield-gateway', $payload['served_by']);
    }

    /**
     * Une route reprise privée de sa base répond 503 dans le vrai pipeline : son
     * journal lui vient du conteneur, et l'exception du pool réel est bien celle
     * qu'elle attend.
     */
    #[Test]
    public function a_rescued_read_without_its_database_answers_503_through_the_real_pipeline(): void
    {
        // Rien n'écoute sur ce port : le refus est immédiat, et aucune base réelle n'est jointe.
        $kernel = self::kernel(['ECOSHIELD_RESCUE' => '1', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']);

        $response = $kernel->handle(
            new ServerRequestFactory()
                ->createServerRequest('GET', 'http://localhost/api/users/abc-123', self::peer())
                ->withHeader('Host', 'localhost'),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('database_unavailable', (string) $response->getBody());
    }

    #[Test]
    public function an_untrusted_host_is_refused_before_anything_else(): void
    {
        $kernel = self::kernel();

        $response = $kernel->handle(
            new ServerRequestFactory()
                ->createServerRequest('GET', 'http://evil.example/__ecoshield/health', self::peer())
                ->withHeader('Host', 'evil.example'),
        );

        self::assertGreaterThanOrEqual(400, $response->getStatusCode());
        // Refusé AVANT le limiteur : un Host forgé ne consomme aucun jeton.
        self::assertFalse($response->hasHeader('RateLimit-Limit'));
    }

    /**
     * Le journal d'un refus nomme le client derrière les proxys de confiance, comme le limiteur. Aucune route
     * livrée ne se refuse (toutes sont publiques) : une route reprise protégée par un voter, elle, le peut.
     */
    #[Test]
    public function a_refusal_log_names_the_client_behind_the_trusted_proxies(): void
    {
        $kernel = self::kernel();
        self::assertInstanceOf(Kernel::class, $kernel);

        $security = array_find(
            $kernel->middlewareStack->getMiddlewares(),
            static fn(MiddlewareInterface $middleware): bool => $middleware instanceof SecurityMiddleware,
        );
        self::assertInstanceOf(SecurityMiddleware::class, $security);
        self::assertInstanceOf(
            ClientIpResolverInterface::class,
            new \ReflectionProperty(SecurityMiddleware::class, 'clientIp')->getValue($security),
        );
    }

    /**
     * Sans Redis, la passerelle démarre et répond : les routes viennent du code, jamais du cache partagé, et
     * le limiteur laisse passer.
     */
    #[Test]
    public function the_gateway_boots_and_answers_without_redis(): void
    {
        $response = self::kernel(['CACHE_ADAPTER' => 'redis', 'REDIS_DSN' => 'redis://127.0.0.1:1'])->handle(
            new ServerRequestFactory()
                ->createServerRequest('GET', 'http://localhost/__ecoshield/health', self::peer())
                ->withHeader('Host', 'localhost'),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * La passerelle réelle, assemblée comme le fait public/index.php.
     *
     * @param array<string, string> $overrides
     */
    private static function kernel(array $overrides = []): KernelInterface
    {
        return AppKernelFactory::create(
            root: self::root(),
            envRegistry: self::registry($overrides),
            env: 'dev',
            debug: true,
        );
    }

    /** La racine de la passerelle. */
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Le registre que construit public/index.php — le `.env`, puis l'environnement
     * du processus, qui l'emporte —, et par-dessus les valeurs propres au test.
     *
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private static function registry(array $overrides = []): array
    {
        return array_merge(new DotEnv(self::root())->load(), getenv(), $overrides);
    }

    /**
     * @return array{REMOTE_ADDR: string}
     */
    private static function peer(): array
    {
        return ['REMOTE_ADDR' => sprintf('2001:db8:%x::%x', random_int(0, 0xffff), random_int(1, 0xffff))];
    }
}
