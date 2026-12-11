<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\ConnectionPoolFactory;
use AppTests\Helper\StubConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Data\Connection\PDOConnectionPool;

/**
 * Le pool des routes reprises : paresseux, et tolérant à une configuration absente.
 */
#[CoversClass(ConnectionPoolFactory::class)]
final class ConnectionPoolFactoryTest extends TestCase
{
    #[Test]
    public function building_the_pool_opens_no_connection(): void
    {
        // LA propriété qui compte. L'hôte est volontairement inexistant : si la
        // fabrique ouvrait la connexion au moment de la construction, ce test
        // lèverait. Qu'il passe est la preuve que la démonstration par défaut —
        // sans PostgreSQL — démarre exactement comme avant.
        $pool = ConnectionPoolFactory::create(new StubConfig([
            'waffle.database.driver' => 'pgsql',
            'waffle.database.host' => 'hote.invalide',
            'waffle.database.port' => '5432',
            'waffle.database.database' => 'bench',
            'waffle.database.username' => 'bench',
            // Volontairement PAS d'identifiant secret dans la fixture : le
            // linter refuse toute valeur qui ressemble à un mot de passe en dur,
            // et il a raison même en test — un dépôt n'est pas l'endroit où
            // apprendre à en écrire. La propriété vérifiée ici (la paresse) ne
            // dépend d'aucune authentification, puisque rien ne se connecte.
        ]));

        self::assertInstanceOf(PDOConnectionPool::class, $pool);
    }

    #[Test]
    public function an_entirely_absent_configuration_still_builds(): void
    {
        // Aucune variable DB_* : c'est le cas du `docker-compose.yml` par défaut.
        self::assertInstanceOf(PDOConnectionPool::class, ConnectionPoolFactory::create(new StubConfig()));
    }

    /**
     * GW-13 : une taille absente ou fautive n'est pas réglée. Le pool garde alors
     * son propre défaut, dont il est le seul propriétaire : la passerelle ne le
     * recopie plus.
     */
    #[Test]
    public function an_unset_or_bad_pool_size_leaves_the_pool_its_own_default(): void
    {
        // `%env(...)%` rend une CHAÎNE, et une valeur absurde ne doit pas se
        // propager : un pool de taille 0 bloquerait au premier emprunt, très loin
        // de la faute de configuration qui l'a causé.
        foreach (['', 'zéro', '0', '-4'] as $bad) {
            self::assertNull(
                ConnectionPoolFactory::resolvePoolSize(new StubConfig(['waffle.database.pool_size' => $bad])),
                sprintf('la valeur "%s" ne doit pas régler la taille', $bad),
            );
        }

        self::assertNull(ConnectionPoolFactory::resolvePoolSize(new StubConfig()));
    }

    #[Test]
    public function a_valid_pool_size_is_honoured(): void
    {
        $config = new StubConfig(['waffle.database.pool_size' => '4']);

        self::assertSame(4, ConnectionPoolFactory::resolvePoolSize($config));
        self::assertInstanceOf(PDOConnectionPool::class, ConnectionPoolFactory::create($config));
    }

    #[Test]
    public function the_ping_freshness_window_defaults_to_500_ms(): void
    {
        // CARRY-01 du framework : la valeur du squelette. Une valeur fautive ne
        // doit ni empêcher le boot, ni désactiver la sonde par accident.
        foreach (['', 'demi-seconde', '-1'] as $bad) {
            self::assertSame(
                500,
                ConnectionPoolFactory::resolvePingFreshness(new StubConfig([
                    'waffle.database.ping_freshness_ms' => $bad,
                ])),
                sprintf('la valeur "%s" doit retomber sur le défaut', $bad),
            );
        }

        self::assertSame(500, ConnectionPoolFactory::resolvePingFreshness(new StubConfig()));
    }

    #[Test]
    public function zero_restores_the_probe_on_every_lease(): void
    {
        self::assertSame(0, ConnectionPoolFactory::resolvePingFreshness(new StubConfig([
            'waffle.database.ping_freshness_ms' => '0',
        ])));
        self::assertSame(250, ConnectionPoolFactory::resolvePingFreshness(new StubConfig([
            'waffle.database.ping_freshness_ms' => '250',
        ])));
    }
}
