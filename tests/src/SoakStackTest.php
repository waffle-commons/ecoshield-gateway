<?php

declare(strict_types=1);

namespace AppTests;

use App\Factory\AppKernelFactory;
use App\Kernel;
use AppTests\Helper\ComposeFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Config\DotEnv;

/**
 * La pile d'endurance (bench/soak/) éprouve ce qui est livré : le durcissement, l'arrêt
 * propre et le pipeline de la production. Ses seuls écarts sont ceux que son compose
 * énumère. La publication des ports : ComposePublishingTest ; les images épinglées :
 * PinnedImagesTest.
 */
#[CoversNothing]
final class SoakStackTest extends TestCase
{
    /** Un écart de durcissement ferait mesurer une autre passerelle que celle qu'on déploie. */
    #[Test]
    public function both_gateways_keep_the_production_hardening(): void
    {
        $hardening = array_flip([
            'read_only',
            'security_opt',
            'cap_drop',
            'cap_add',
            'volumes',
            'stop_grace_period',
        ]);
        $production = array_intersect_key(ComposeFiles::gateway('docker-compose.yml'), $hardening);
        self::assertCount(count($hardening), $production);

        foreach (['gateway-1', 'gateway-2'] as $name) {
            self::assertSame($production, array_intersect_key(self::service($name), $hardening), $name);
        }
    }

    /**
     * L'arrêt et la disponibilité sont ceux de la production, sauf demande du run : le
     * témoin sans délai de retrait doit rester possible, et ne jamais être le défaut.
     */
    #[Test]
    public function the_drain_and_the_readiness_default_to_production(): void
    {
        $production = ComposeFiles::gateway('docker-compose.yml')['environment'] ?? null;
        $soak = self::service('gateway-1')['environment'] ?? null;
        self::assertIsArray($production);
        self::assertIsArray($soak);

        $kept = array_flip([
            'UPSTREAM_URL',
            'CACHE_ADAPTER',
            'REDIS_DSN',
            'READINESS_REQUIRED',
            'CADDY_SHUTDOWN_DELAY',
        ]);
        self::assertCount(count($kept), array_intersect_key($production, $kept));
        self::assertSame(array_intersect_key($production, $kept), array_intersect_key($soak, $kept));

        self::assertSame('soak', $soak['APP_ENV'] ?? null);
    }

    /** Le monolithe est un legacy figé, avec ses avis connus : seul le répartiteur publie un port. */
    #[Test]
    public function only_the_load_balancer_publishes_a_port(): void
    {
        $published = [];
        foreach (array_filter(ComposeFiles::services(ComposeFiles::soak()), is_array(...)) as $name => $service) {
            if (!array_key_exists('ports', $service)) {
                continue;
            }

            $published[] = $name;
        }

        self::assertSame(['lb'], $published);
    }

    /** Un seul réglage change : le seuil du limiteur, qui reste actif, comme le Shield et le disjoncteur. */
    #[Test]
    public function the_configuration_only_raises_the_limiter(): void
    {
        self::assertSame(
            ['waffle' => ['security' => ['rate_limit' => ['capacity' => 6_000_000]]]],
            yaml_parse_file(ComposeFiles::root() . '/config/app_soak.yaml'),
        );

        $kernel = AppKernelFactory::create(
            root: ComposeFiles::root(),
            envRegistry: array_merge(new DotEnv(ComposeFiles::root())->load(), getenv()),
            env: 'soak',
            debug: false,
        );
        self::assertInstanceOf(Kernel::class, $kernel);
        self::assertSame(6_000_000, $kernel->config->getInt('waffle.security.rate_limit.capacity'));
        self::assertTrue($kernel->config->getBool('waffle.security.rate_limit.enabled'));
        self::assertTrue($kernel->config->getBool('waffle.http_client.breaker.enabled'));
        self::assertTrue($kernel->config->getBool('gateway.rescue.cache'));
    }

    /**
     * @return array<array-key, bool|int|string|array<array-key, string|array<array-key, string|array<array-key, string>>>>
     */
    private static function service(string $name): array
    {
        $service = ComposeFiles::services(ComposeFiles::soak())[$name] ?? null;
        self::assertIsArray($service);

        /** @var array<array-key, bool|int|string|array<array-key, string|array<array-key, string|array<array-key, string>>>> $service */
        return $service;
    }
}
