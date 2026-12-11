<?php

declare(strict_types=1);

namespace App\Factory;

use InvalidArgumentException;
use Redis;
use Waffle\Commons\Data\Connection\RedisConnectionPool;

/**
 * Pool phpredis de l'état partagé entre tous les workers : le circuit du
 * disjoncteur amont (NET-03) et les seaux du limiteur de débit (NET-01).
 *
 * Le Shield, lui, passe par le cache PSR-16 (`waffle.cache.*`, Predis), hors de
 * ce pool : deux usages de Redis, deux clients (RFC-024 §5.1). Même fabrique que
 * celle du squelette du framework, avec un refus de plus : un DSN qui porte un
 * chemin, une query ou un fragment (GW-13).
 */
final class RedisPoolFactory
{
    /**
     * RFC-023 §3.2 : délai de lecture, en secondes. Un Redis qui accepte la
     * connexion puis ne répond plus fait échouer la commande en une seconde au
     * lieu de bloquer le worker pendant le `default_socket_timeout` de PHP (60 s).
     */
    public const float READ_TIMEOUT = 1.0;

    /**
     * Le Redis de la pile compose (service `redis`) : défaut de chaque DSN de
     * l'état partagé (limiteur, disjoncteur) et du cache, en un seul endroit.
     */
    public const string DEFAULT_DSN = 'redis://redis:6379';

    /**
     * Schémas acceptés, et s'ils exigent TLS. `rediss` et `tls` ne retombent jamais
     * en clair : un serveur qui ne parle pas TLS fait échouer la connexion.
     */
    private const array SCHEMES = ['redis' => false, 'rediss' => true, 'tls' => true];

    /**
     * Construit le pool à partir d'un DSN `redis://[[utilisateur]:mot-de-passe@]hôte[:port]`,
     * ou `rediss://…` (`tls://…`) pour une connexion TLS dont le certificat et le nom
     * d'hôte sont vérifiés. Un utilisateur ACL part avec son mot de passe
     * (`AUTH utilisateur mot-de-passe`) ; tout autre schéma est refusé.
     *
     * Rien du DSN n'est ignoré en silence : un chemin (l'index de base `/2` que lisent
     * d'autres clients), une query ou un fragment ne sont pas lus, et un DSN qui en
     * porte est refusé plutôt que servi sur la base 0.
     *
     * Paresseux comme le pool PDO : aucune connexion n'est ouverte avant le
     * premier emprunt, et la sonde `PING` écarte une connexion morte avant de la
     * prêter à nouveau. La connexion s'ouvre en une seconde au plus, et chaque
     * lecture attend au plus {@see self::READ_TIMEOUT}.
     *
     * @throws InvalidArgumentException Si le DSN est illisible, que son schéma n'est pas
     *                                  accepté ou qu'il porte un chemin, une query ou un fragment
     *                                  (son contenu n'est pas repris dans le message : il peut
     *                                  porter un mot de passe).
     */
    public static function create(#[\SensitiveParameter] string $dsn): RedisConnectionPool
    {
        $parts = parse_url($dsn);
        if ($parts === false) {
            throw new InvalidArgumentException('The Redis DSN cannot be parsed.');
        }

        $scheme = mb_strtolower($parts['scheme'] ?? '');
        if (!array_key_exists($scheme, self::SCHEMES)) {
            throw new InvalidArgumentException('The Redis DSN scheme must be redis://, rediss:// or tls://.');
        }

        if (
            ($parts['path'] ?? '/') !== '/'
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
        ) {
            throw new InvalidArgumentException(
                'The Redis DSN must not carry a path, a query or a fragment: none is read, and the database is always 0.',
            );
        }

        $host = $parts['host'] ?? '127.0.0.1';
        $tls = self::SCHEMES[$scheme];
        $port = $parts['port'] ?? 6379;
        $password = array_key_exists('pass', $parts) ? rawurldecode($parts['pass']) : null;
        $user = array_key_exists('user', $parts) && $parts['user'] !== '' ? rawurldecode($parts['user']) : null;
        $credentials = $user !== null && $password !== null ? [$user, $password] : $password;

        return new RedisConnectionPool(
            factory: static function () use ($host, $tls, $port, $credentials): Redis {
                $redis = new Redis();
                // En TLS, certificat et nom d'hôte vérifiés, jamais de repli en clair ; le
                // contexte n'est passé qu'à TLS (phpredis tenterait sinon la négociation).
                $redis->connect(
                    $tls ? 'tls://' . $host : $host,
                    $port,
                    1.0,
                    null,
                    0,
                    0,
                    $tls ? ['stream' => ['verify_peer' => true, 'verify_peer_name' => true]] : null,
                );
                $redis->setOption(Redis::OPT_READ_TIMEOUT, self::READ_TIMEOUT);

                if ($credentials !== null) {
                    $redis->auth($credentials);
                }

                return $redis;
            },
            healthCheck: static fn(object $client): bool => $client instanceof Redis && $client->ping() !== false,
        );
    }
}
