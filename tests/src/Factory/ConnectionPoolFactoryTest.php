<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\ConnectionPoolFactory;
use AppTests\Helper\StubConfig;
use AppTests\Helper\TestDatabase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface;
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

    /**
     * Les délais réseau de libpq voyagent dans le DSN : les keepalives déclarent
     * morte une connexion inactive dont le pair a disparu (11 s environ), et
     * `tcp_user_timeout` borne une requête envoyée que la base n'acquitte plus.
     */
    #[Test]
    public function the_postgresql_dsn_carries_the_network_timeouts(): void
    {
        self::assertSame('pgsql:host=db;port=5432;dbname=bench;keepalives=1;keepalives_idle=5;keepalives_interval=2;'
        . 'keepalives_count=3;tcp_user_timeout=5000', ConnectionPoolFactory::dsn(new StubConfig([
            'waffle.database.host' => 'db',
            'waffle.database.database' => 'bench',
        ])));
        self::assertStringEndsWith(';tcp_user_timeout=12000', ConnectionPoolFactory::dsn(new StubConfig([
            'waffle.database.tcp_user_timeout_ms' => '12000',
        ])));
        // 0 la coupe ; les keepalives restent.
        self::assertStringEndsWith(';keepalives_count=3', ConnectionPoolFactory::dsn(new StubConfig([
            'waffle.database.tcp_user_timeout_ms' => '0',
        ])));
        // Ces mots-clés sont ceux de libpq : un autre pilote ne les reçoit pas.
        self::assertSame('mysql:host=db;port=3306;dbname=bench', ConnectionPoolFactory::dsn(new StubConfig([
            'waffle.database.driver' => 'mysql',
            'waffle.database.host' => 'db',
            'waffle.database.port' => '3306',
            'waffle.database.database' => 'bench',
        ])));
    }

    /**
     * libpq refuse une option inconnue (« invalid connection option ») avant toute
     * tentative réseau. Ici la tentative a lieu, et le port 1 la refuse : le DSN est
     * donc accepté tel quel.
     */
    #[Test]
    public function libpq_accepts_the_network_timeouts(): void
    {
        $dsn = ConnectionPoolFactory::dsn(new StubConfig([
            'waffle.database.host' => '127.0.0.1',
            'waffle.database.port' => '1',
        ]));

        try {
            new PDO($dsn, 'bench', '', [PDO::ATTR_TIMEOUT => 1]);
            self::fail('Le port 1 ne doit rien accepter.');
        } catch (PDOException $refused) {
            self::assertStringNotContainsString('invalid connection option', $refused->getMessage());
            self::assertStringContainsString('port 1 failed', $refused->getMessage());
        }
    }

    #[Test]
    public function each_new_connection_bounds_the_duration_of_its_statements(): void
    {
        self::assertSame('SET statement_timeout = 5000', ConnectionPoolFactory::sessionSql(new StubConfig()));
        self::assertSame('SET statement_timeout = 250', ConnectionPoolFactory::sessionSql(new StubConfig([
            'waffle.database.statement_timeout_ms' => '250',
        ])));
        // 0 coupe la limite ; une valeur fautive retombe sur le défaut.
        self::assertNull(ConnectionPoolFactory::sessionSql(new StubConfig([
            'waffle.database.statement_timeout_ms' => '0',
        ])));
        self::assertSame('SET statement_timeout = 5000', ConnectionPoolFactory::sessionSql(new StubConfig([
            'waffle.database.statement_timeout_ms' => 'cinq secondes',
        ])));
        self::assertNull(ConnectionPoolFactory::sessionSql(new StubConfig(['waffle.database.driver' => 'mysql'])));
    }

    /**
     * Contre un vrai PostgreSQL : la base coupe elle-même une requête trop longue, et la
     * connexion prêtée reste utilisable.
     */
    #[Test]
    public function the_database_cuts_a_statement_that_runs_too_long(): void
    {
        $pdo = ConnectionPoolFactory::create(new StubConfig([
            ...TestDatabase::settings(),
            'waffle.database.statement_timeout_ms' => '200',
        ]))->acquire()->pdo();
        $started = hrtime(true);

        try {
            $pdo->query('SELECT pg_sleep(5)');
            self::fail('Une requête de 5 s doit être coupée à 200 ms.');
        } catch (PDOException $cut) {
            // 57014 : query_canceled.
            self::assertSame('57014', $cut->getCode());
            self::assertLessThan(2.0, (hrtime(true) - $started) / 1_000_000_000);
        }

        self::assertNotFalse($pdo->query('SELECT 1'));
    }

    /**
     * Une base qui accepte la connexion et ne répond plus (figée, réseau à moitié
     * coupé) fait échouer l'emprunt dans le délai, au lieu de garder le worker 30 s,
     * le défaut de PDO. Le serveur de ce test n'accepte jamais : le noyau termine la
     * poignée de main TCP à sa place, et libpq attend une réponse qui ne vient pas.
     */
    #[Test]
    public function a_database_that_never_answers_fails_within_the_connect_timeout(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($silent);
        $address = stream_socket_get_name($silent, remote: false);
        self::assertIsString($address);

        $pool = ConnectionPoolFactory::create(new StubConfig([
            'waffle.database.host' => '127.0.0.1',
            'waffle.database.port' => mb_substr($address, mb_strlen('127.0.0.1:')),
            'waffle.database.database' => 'bench',
            'waffle.database.username' => 'bench',
            'waffle.database.connect_timeout' => '2',
        ]));
        $started = hrtime(true);

        try {
            $pool->acquire();
            self::fail('Une base muette ne peut pas prêter de connexion.');
        } catch (DatabaseExceptionInterface) {
            self::assertLessThan(5.0, (hrtime(true) - $started) / 1_000_000_000);
        } finally {
            fclose($silent);
        }
    }
}
