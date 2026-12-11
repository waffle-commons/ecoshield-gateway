<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\RedisPoolFactory;
use AppTests\Helper\TestRedis;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;
use Waffle\Commons\Data\Exception\DatabaseException;

/**
 * Le pool Redis de l'état partagé (NET-01/03) : construit sans connexion, il prête
 * ensuite un client phpredis vivant sur le Redis du DSN.
 */
#[CoversClass(RedisPoolFactory::class)]
final class RedisPoolFactoryTest extends TestCase
{
    #[Test]
    public function an_unreadable_dsn_is_refused_without_repeating_it(): void
    {
        try {
            // Port hors plage : parse_url() refuse le DSN.
            RedisPoolFactory::create('redis://:dsn-secret@redis:99999');
            self::fail('Un DSN illisible doit être refusé.');
        } catch (InvalidArgumentException $refus) {
            self::assertStringNotContainsString('dsn-secret', $refus->getMessage());
        }
    }

    #[Test]
    public function an_unknown_scheme_is_refused_without_repeating_the_dsn(): void
    {
        foreach (['http://:dsn-secret@redis:6379', 'unix://:dsn-secret@redis', ':dsn-secret@redis:6379'] as $dsn) {
            try {
                RedisPoolFactory::create($dsn);
                self::fail('Seuls redis://, rediss:// et tls:// sont acceptés.');
            } catch (InvalidArgumentException $refus) {
                self::assertStringNotContainsString('dsn-secret', $refus->getMessage());
            }
        }
    }

    /**
     * GW-13 : un chemin, une query ou un fragment ne sont pas lus. Le DSN qui en
     * porte est refusé sans être répété, plutôt que servi sur la base 0 ; une barre
     * finale seule n'est pas un chemin.
     */
    #[Test]
    public function a_dsn_with_a_path_a_query_or_a_fragment_is_refused_without_repeating_it(): void
    {
        $refused = [
            'redis://:dsn-secret@redis:6379/2',
            'rediss://:dsn-secret@redis:6380/0',
            'redis://:dsn-secret@redis:6379?timeout=5',
            'redis://:dsn-secret@redis:6379/?database=2',
            'redis://:dsn-secret@redis:6379#replica',
        ];
        foreach ($refused as $index => $dsn) {
            try {
                RedisPoolFactory::create($dsn);
                self::fail('Le DSN n° ' . $index . ' porte un chemin, une query ou un fragment : il doit être refusé.');
            } catch (InvalidArgumentException $refus) {
                self::assertStringContainsString('a path, a query or a fragment', $refus->getMessage());
                self::assertStringNotContainsString('dsn-secret', $refus->getMessage());
            }
        }

        // Le pool se construit sans se connecter : la barre finale est acceptée.
        RedisPoolFactory::create('redis://redis:6379/');
        $this->addToAssertionCount(1);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function a_tls_dsn_never_falls_back_to_plaintext(): void
    {
        // Le Redis des tests ne parle pas TLS : la poignée de main échoue, et la
        // connexion ne retombe pas en clair.
        $parts = parse_url(TestRedis::dsn());
        $host = is_array($parts) ? $parts['host'] ?? 'waffle-redis' : 'waffle-redis';
        $port = is_array($parts) ? $parts['port'] ?? 6379 : 6379;

        // La couche de flux signale l'échec de la poignée de main par deux
        // avertissements PHP avant que phpredis ne lève : c'est l'effet attendu
        // ici. Ils ne sont écartés que le temps de ce test, par le gestionnaire
        // de PHP (celui de PHPUnit est retiré pour ce seul test).
        $reporting = error_reporting(E_ALL & ~E_WARNING);

        try {
            foreach (['rediss', 'tls'] as $scheme) {
                $pool = RedisPoolFactory::create(sprintf('%s://%s:%d', $scheme, $host, $port));

                try {
                    $pool->acquire();
                    self::fail($scheme . ' :// ne doit jamais retomber en clair.');
                } catch (DatabaseException $error) {
                    self::assertInstanceOf(RedisException::class, $error->getPrevious(), $scheme);
                }
            }
        } finally {
            error_reporting($reporting);
        }
    }

    #[Test]
    public function an_acl_user_is_sent_with_its_password(): void
    {
        // Sans utilisateur, le Redis des tests répond « AUTH … without any password
        // configured » ; avec un utilisateur, c'est la paire qu'il refuse.
        $parts = parse_url(TestRedis::dsn());
        $host = is_array($parts) ? $parts['host'] ?? 'waffle-redis' : 'waffle-redis';
        $port = is_array($parts) ? $parts['port'] ?? 6379 : 6379;
        $pool = RedisPoolFactory::create(sprintf('redis://quelqu-un:pas-le-bon@%s:%d', $host, $port));

        try {
            $pool->acquire();
            self::fail('AUTH aurait dû refuser la paire.');
        } catch (DatabaseException $error) {
            $cause = $error->getPrevious();
            self::assertInstanceOf(RedisException::class, $cause);
            self::assertMatchesRegularExpression('/WRONGPASS/', $cause->getMessage());
        }
    }

    #[Test]
    public function every_read_is_bounded_by_the_read_timeout(): void
    {
        $pool = RedisPoolFactory::create(TestRedis::dsn());
        $lease = $pool->acquire();
        $client = $lease->client();
        self::assertInstanceOf(Redis::class, $client);

        self::assertEqualsWithDelta(RedisPoolFactory::READ_TIMEOUT, $client->getOption(Redis::OPT_READ_TIMEOUT), 0.001);
        $pool->release($lease);
    }

    #[Test]
    public function the_pool_opens_no_connection_before_its_first_lease(): void
    {
        // Hôte inexistant : une connexion ouverte à la construction lèverait ici.
        $pool = RedisPoolFactory::create('redis://redis.invalid:6379');

        self::assertSame(0, $pool->idleCount());
        self::assertSame(0, $pool->activeCount());
    }

    #[Test]
    public function a_lease_is_a_live_client_and_a_reused_one_is_probed_first(): void
    {
        $pool = RedisPoolFactory::create(TestRedis::dsn());

        $first = $pool->acquire();
        $client = $first->client();
        self::assertInstanceOf(Redis::class, $client);
        self::assertTrue($client->ping());
        $pool->release($first);

        // La connexion inactive repasse par la sonde PING avant d'être prêtée à nouveau.
        $second = $pool->acquire();
        self::assertSame($client, $second->client());
        $pool->release($second);
        self::assertSame(1, $pool->idleCount());
    }

    #[Test]
    public function the_dsn_password_is_sent_with_auth(): void
    {
        // Le Redis des tests n'a pas de mot de passe : c'est AUTH qui répond.
        $parts = parse_url(TestRedis::dsn());
        $host = is_array($parts) ? $parts['host'] ?? 'waffle-redis' : 'waffle-redis';
        $port = is_array($parts) ? $parts['port'] ?? 6379 : 6379;
        $pool = RedisPoolFactory::create(sprintf('redis://:pas-le-bon@%s:%d', $host, $port));

        try {
            $pool->acquire();
            self::fail('AUTH aurait dû refuser le mot de passe.');
        } catch (DatabaseException $error) {
            // Depuis 0.1.0-beta8, le pool enveloppe l'échec d'ouverture dans
            // l'exception de la couche de données : la réponse d'AUTH est sa cause.
            $cause = $error->getPrevious();
            self::assertInstanceOf(RedisException::class, $cause);
            self::assertMatchesRegularExpression('/AUTH/', $cause->getMessage());
        }
    }
}
