<?php

declare(strict_types=1);

namespace AppTests;

use App\Factory\AppKernelFactory;
use App\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Waffle\Commons\Http\Factory\ServerRequestFactory;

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
        self::assertInstanceOf(Kernel::class, AppKernelFactory::create(env: 'dev', debug: true));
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

        AppKernelFactory::create(env: $env, debug: true);
    }

    #[Test]
    public function the_health_probe_answers_through_the_real_pipeline(): void
    {
        $kernel = AppKernelFactory::create(env: 'dev', debug: true);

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
        $kernel = AppKernelFactory::create(env: 'dev', debug: true);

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
        // Le banc et le laboratoire ouvrent les routes de démonstration. La
        // configuration lit l'environnement une fois, à l'assemblage.
        putenv('ECOSHIELD_RESCUE=1');
        try {
            $kernel = AppKernelFactory::create(env: 'dev', debug: true);
        } finally {
            putenv('ECOSHIELD_RESCUE');
        }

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

    #[Test]
    public function an_untrusted_host_is_refused_before_anything_else(): void
    {
        $kernel = AppKernelFactory::create(env: 'dev', debug: true);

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
     * @return array{REMOTE_ADDR: string}
     */
    private static function peer(): array
    {
        return ['REMOTE_ADDR' => sprintf('2001:db8:%x::%x', random_int(0, 0xffff), random_int(1, 0xffff))];
    }
}
