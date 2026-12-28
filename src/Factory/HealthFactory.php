<?php

declare(strict_types=1);

namespace App\Factory;

use Waffle\Commons\Cache\Health\CacheHealthCheck;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionPoolInterface;
use Waffle\Commons\Contracts\Health\HealthCheckInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Data\Health\ConnectionPoolHealthCheck;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;

/**
 * La disponibilité de la passerelle, que rend `/readyz` (OPS-01, RFC-023 §3.3).
 *
 * Aucune dépendance n'est indispensable par défaut, et `/readyz` n'en interroge alors
 * aucune. Sans Redis, la passerelle relaie sans cache ni quota ; sans base, seule la
 * route reprise répond 503 ; sans monolithe, elle sert encore son cache. Et toutes les
 * instances partagent ces dépendances : une seule, en panne ou simplement trop lente,
 * les retirerait toutes du répartiteur, et une panne partielle deviendrait totale.
 *
 * `READINESS_REQUIRED` (`waffle.health.required`) nomme celles dont un déploiement ne se
 * passe pas, séparées par des virgules : `cache` (Redis), `db.pool` (la base). Chacune
 * est alors interrogée à chaque appel, et retire l'instance quand elle ne répond pas.
 */
final class HealthFactory
{
    /**
     * Au-delà, les dépendances restantes ne sont plus interrogées : sous le
     * `timeoutSeconds: 3` d'une sonde Kubernetes. Un appel déjà parti, lui, garde son
     * propre délai.
     */
    private const float DEADLINE_SECONDS = 2.5;

    /**
     * Les dépendances déclarées indispensables.
     *
     * @return list<string>
     */
    public static function required(ConfigInterface $config): array
    {
        return ConfigList::commaSeparated($config, 'waffle.health.required');
    }

    public static function readiness(
        ConfigInterface $config,
        ConnectionPoolInterface $pool,
        CacheInterface $cache,
        MetricsRegistryInterface $metrics,
    ): ReadinessProbe {
        $required = self::required($config);
        $isRequired = static fn(HealthCheckInterface $check): bool => in_array($check->name(), $required, true);

        return new ReadinessProbe(
            array_values(array_filter([
                new CacheHealthCheck($cache),
                new ConnectionPoolHealthCheck($pool),
            ], $isRequired)),
            $required,
            $metrics,
            $config->getString('waffle.health.drain_marker'),
            self::DEADLINE_SECONDS,
        );
    }
}
