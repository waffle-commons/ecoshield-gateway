<?php

declare(strict_types=1);

namespace App\Factory;

use PDO;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Data\Connection\PDOConnectionPool;

/**
 * Le pool de connexions des routes reprises (RFC-022).
 *
 * ## Pourquoi une passerelle a fini par avoir une base
 *
 * Elle n'en avait pas, et l'argument tenait : un proxy n'a rien à interroger.
 * Il cesse de tenir dès qu'une route est REPRISE — servir `/api/users/{id}`
 * depuis le worker suppose d'aller chercher l'utilisateur quelque part, et une
 * reprise qui ne reprend pas la donnée ne reprend rien du tout.
 * {@see \App\Controller\RescueController} l'annonçait déjà en toutes lettres.
 *
 * ## Paresseux, et c'est le point
 *
 * La fabrique injectée n'ouvre une connexion que lorsque le pool en a besoin.
 * Sans `DB_HOST`, la passerelle démarre, sert le proxy et le Shield, et n'ouvre
 * jamais rien : l'ajout d'une base ne coûte donc RIEN à la démonstration par
 * défaut, et personne n'a à installer PostgreSQL pour lancer le POC.
 *
 * En mode worker, ce même caractère paresseux est ce qui rend les sockets
 * tièdes d'une requête à l'autre : la connexion survit à la requête qui l'a
 * ouverte, est sondée avant d'être redistribuée, et reconnectée de façon
 * transparente si le serveur l'a fermée entre-temps. C'est exactement le coût
 * que PHP-FPM repaie à chaque requête.
 *
 * ## Bornée dans le temps
 *
 * Une connexion qui ne s'ouvre pas, une requête trop longue, un réseau qui n'acquitte
 * plus rien : l'appel échoue dans son délai et la route reprise répond 503, au lieu de
 * garder un worker. Les valeurs par défaut sont celles du squelette du framework.
 *
 * Un cas reste sans borne : une base figée dont la machine acquitte encore les paquets
 * (stockage bloqué, processus suspendu). Le pilote PostgreSQL de PHP n'a pas de délai de
 * lecture : sur une connexion déjà ouverte, la requête garde son worker jusqu'à la
 * réponse (SECURITY.md, « Une base figée n'est pas bornée »).
 */
final class ConnectionPoolFactory
{
    /** Fenêtre de fraîcheur par défaut de la sonde, en millisecondes (squelette : 500). */
    private const int DEFAULT_PING_FRESHNESS_MS = 500;

    /** Délai d'ouverture d'une connexion, en secondes : le minimum que libpq applique (PDO attend sinon 30 s). */
    private const int DEFAULT_CONNECT_TIMEOUT = 2;

    /** Durée maximale d'une requête SQL, en millisecondes. */
    private const int DEFAULT_STATEMENT_TIMEOUT_MS = 5000;

    /** Délai d'acquittement d'un paquet envoyé à la base, en millisecondes. */
    private const int DEFAULT_TCP_USER_TIMEOUT_MS = 5000;

    /** Une connexion inactive dont le pair a disparu est déclarée morte en 5 + 3 × 2 = 11 s environ. */
    private const string KEEPALIVES = ';keepalives=1;keepalives_idle=5;keepalives_interval=2;keepalives_count=3';

    /** Le pilote de l'image, le seul dont les délais de session et de réseau se règlent ici. */
    private const string POSTGRESQL = 'pgsql';

    public static function create(ConfigInterface $config): PDOConnectionPool
    {
        $dsn = self::dsn($config);
        $username = $config->getString('waffle.database.username') ?? '';
        $password = $config->getString('waffle.database.password') ?? '';
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT =>
                self::resolveInt($config, 'waffle.database.connect_timeout', 1) ?? self::DEFAULT_CONNECT_TIMEOUT,
        ];
        $session = self::sessionSql($config);

        // Fabrique sans état, rejouée par le pool à chaque ouverture. Elle n'est
        // PAS appelée ici : tant que personne n'emprunte de connexion, aucune
        // socket n'est ouverte et une configuration absente reste sans effet.
        $factory = static function () use ($dsn, $username, $password, $options, $session): PDO {
            $pdo = new PDO($dsn, $username, $password, $options);
            if ($session !== null) {
                $pdo->exec($session);
            }

            return $pdo;
        };
        $freshness = self::resolvePingFreshness($config);
        $size = self::resolvePoolSize($config);

        // GW-13 : la taille n'est passée que réglée. Sinon, le pool garde son propre
        // défaut, dont il reste le seul propriétaire.
        return $size === null
            ? new PDOConnectionPool(factory: $factory, pingQuery: 'SELECT 1', pingFreshnessMs: $freshness)
            : new PDOConnectionPool(
                factory: $factory,
                maxConnections: $size,
                pingQuery: 'SELECT 1',
                pingFreshnessMs: $freshness,
            );
    }

    /**
     * Le DSN de `waffle.database.*`. PDO passe celui de PostgreSQL tel quel à libpq : il
     * porte donc aussi les délais réseau du client, les keepalives et `tcp_user_timeout`
     * (`waffle.database.tcp_user_timeout_ms`, 0 le coupe).
     */
    public static function dsn(ConfigInterface $config): string
    {
        $driver = self::driver($config);
        $dsn = sprintf(
            '%s:host=%s;port=%s;dbname=%s',
            $driver,
            $config->getString('waffle.database.host') ?? '',
            $config->getString('waffle.database.port') ?? '5432',
            $config->getString('waffle.database.database') ?? '',
        );
        if ($driver !== self::POSTGRESQL) {
            return $dsn;
        }

        $acknowledgement =
            self::resolveInt($config, 'waffle.database.tcp_user_timeout_ms', 0) ?? self::DEFAULT_TCP_USER_TIMEOUT_MS;

        return (
            $dsn . self::KEEPALIVES . ($acknowledgement > 0 ? sprintf(';tcp_user_timeout=%d', $acknowledgement) : '')
        );
    }

    /**
     * Ce qu'une connexion neuve exécute d'abord : la borne de durée de ses requêtes
     * (`waffle.database.statement_timeout_ms`). Null quand elle est coupée (0), ou pour
     * un pilote que l'image n'embarque pas.
     */
    public static function sessionSql(ConfigInterface $config): ?string
    {
        $duration =
            self::resolveInt($config, 'waffle.database.statement_timeout_ms', 0) ?? self::DEFAULT_STATEMENT_TIMEOUT_MS;

        return $duration > 0 && self::driver($config) === self::POSTGRESQL
            ? sprintf('SET statement_timeout = %d', $duration)
            : null;
    }

    private static function driver(ConfigInterface $config): string
    {
        return $config->getString('waffle.database.driver') ?? self::POSTGRESQL;
    }

    /**
     * Taille du pool, par worker, quand `waffle.database.pool_size` la règle.
     *
     * `%env(...)%` rend une CHAÎNE : absente, vide, non entière ou sous 1, la taille
     * n'est pas réglée (null) et le pool garde son propre défaut, plutôt que de
     * recevoir un zéro qui le bloquerait au premier emprunt.
     */
    public static function resolvePoolSize(ConfigInterface $config): ?int
    {
        return self::resolveInt($config, 'waffle.database.pool_size', 1);
    }

    /**
     * Fenêtre de fraîcheur de la sonde, en millisecondes (`[CARRY-01]` du
     * framework, `DB_PING_FRESHNESS_MS`) : une connexion qui a fait ses preuves
     * depuis moins longtemps est prêtée sans `SELECT 1`, ce qui retire un aller-
     * retour à la base par lecture reprise. 0 rétablit la sonde à chaque emprunt.
     * Absente, vide ou invalide : 500, comme le squelette du framework.
     */
    public static function resolvePingFreshness(ConfigInterface $config): int
    {
        return self::resolveInt($config, 'waffle.database.ping_freshness_ms', 0) ?? self::DEFAULT_PING_FRESHNESS_MS;
    }

    /**
     * Un entier de configuration interpolé depuis l'environnement, donc une
     * chaîne. Absent, vide, non entier ou sous le minimum : null, que l'appelant
     * remplace par son défaut — une valeur fautive n'empêche jamais le boot.
     */
    private static function resolveInt(ConfigInterface $config, string $key, int $minimum): ?int
    {
        $raw = $config->getString($key);
        if ($raw === null || $raw === '') {
            return null;
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT);

        return is_int($value) && $value >= $minimum ? $value : null;
    }
}
