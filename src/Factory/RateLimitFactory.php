<?php

declare(strict_types=1);

namespace App\Factory;

use App\Middleware\OnlyOnPathsMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Auth\SecurityContextInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\RateLimit\TokenBucket;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Data\RateLimit\RedisLimiterStateStorage;
use Waffle\Commons\Http\ClientIp\TrustedProxyClientIpResolver;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;
use Waffle\Commons\Security\RateLimit\RateLimiter;
use Waffle\Commons\Security\RateLimit\StorageFailureMode;

/**
 * Limitation de débit de TOUT le trafic (NET-01, RFC-017 §3.1), routes reprises
 * comme proxyfiées : la passerelle protège aussi le monolithe des rafales, ce
 * qu'un PHP-FPM qui reconstruit son framework à chaque requête ne sait pas faire.
 *
 * Un seau à jetons par IP cliente, partagé dans Redis, jamais en mémoire du
 * worker. La passerelle n'authentifie personne : il n'y a pas de sujet, seulement
 * l'adresse, lue derrière les proxys de `gateway.trusted_proxies`. Derrière un
 * répartiteur de charge non déclaré, tous les clients partageraient son seau.
 * Redis indisponible : `on_storage_failure` (open par défaut, la disponibilité
 * prime, avec un avertissement dans le journal).
 *
 * `/readyz` a son propre seau quand elle interroge une dépendance
 * ({@see HealthFactory}) : elle passe avant celui du trafic. Aucun middleware (null)
 * quand `waffle.security.rate_limit.enabled` n'est pas vrai. Chaque refus est
 * journalisé et compté (`waffle_ratelimit_denials_total`).
 */
final readonly class RateLimitFactory
{
    private const string KEY = 'waffle.security.rate_limit.';

    private const string PROBE_KEY = self::KEY . 'probes.';

    /** Préfixe des seaux dans Redis, à côté du `ecoshield:` du Shield. */
    private const string BUCKET_PREFIX = 'ecoshield:ratelimit:';

    private const int DEFAULT_CAPACITY = 600;

    /** Cinq sondes par seconde et par source : un répartiteur en envoie une. */
    private const int DEFAULT_PROBE_CAPACITY = 300;

    private const int DEFAULT_PERIOD_SECONDS = 60;

    public function __construct(
        private ConfigInterface $config,
        private SecurityContextInterface $securityContext,
        private ResponseFactoryInterface $responseFactory,
        private LoggerInterface $logger,
        private MetricsRegistryInterface $metrics = new NullMetricsRegistry(),
    ) {}

    /** Le limiteur de tout le trafic. */
    public function traffic(): ?RateLimitMiddleware
    {
        return $this->enabled()
            ? $this->limit(
                self::BUCKET_PREFIX,
                $this->bucket(self::KEY, self::DEFAULT_CAPACITY),
                StorageFailureMode::tryFrom($this->config->getString(self::KEY . 'on_storage_failure') ?? '')
                ?? StorageFailureMode::Open,
            )
            : null;
    }

    /**
     * Le seau de `/readyz`, compté par source et par instance : un répartiteur sonde
     * toutes les instances depuis une même adresse, et un seau commun les déclarerait
     * indisponibles toutes à la fois. Une panne de Redis laisse toujours passer : la
     * disponibilité ne dépend pas du limiteur.
     */
    public function readiness(): ?OnlyOnPathsMiddleware
    {
        return (
            $this->enabled()
                ? new OnlyOnPathsMiddleware(
                    [ProbeMiddleware::READINESS_PATH],
                    $this->limit(
                        sprintf('%sprobe:%s:', self::BUCKET_PREFIX, gethostname()),
                        $this->bucket(self::PROBE_KEY, self::DEFAULT_PROBE_CAPACITY),
                        StorageFailureMode::Open,
                    ),
                )
                : null
        );
    }

    private function enabled(): bool
    {
        return $this->config->getBool(self::KEY . 'enabled') === true;
    }

    private function bucket(string $key, int $capacity): TokenBucket
    {
        return new TokenBucket(
            $this->config->getInt($key . 'capacity') ?? $capacity,
            $this->config->getInt($key . 'period_seconds') ?? self::DEFAULT_PERIOD_SECONDS,
        );
    }

    private function limit(string $prefix, TokenBucket $bucket, StorageFailureMode $onFailure): RateLimitMiddleware
    {
        $dsn = $this->config->getString(self::KEY . 'redis_dsn') ?? RedisPoolFactory::DEFAULT_DSN;

        return new RateLimitMiddleware(
            new RateLimiter(
                new RedisLimiterStateStorage(RedisPoolFactory::create($dsn), $prefix),
                $bucket,
                $onFailure,
                $this->logger,
                $this->metrics,
            ),
            self::clientIp($this->config),
            $this->securityContext,
            $this->responseFactory,
            logger: $this->logger,
            metrics: $this->metrics,
        );
    }

    /** L'adresse du client derrière les proxys de confiance : celle que compte le limiteur et que nomme un refus. */
    public static function clientIp(ConfigInterface $config): TrustedProxyClientIpResolver
    {
        return new TrustedProxyClientIpResolver(self::trustedProxies($config));
    }

    /**
     * `TRUSTED_PROXIES` : adresses ou plages CIDR séparées par des virgules.
     *
     * @return list<string>
     */
    public static function trustedProxies(ConfigInterface $config): array
    {
        return ConfigList::commaSeparated($config, 'gateway.trusted_proxies');
    }
}
