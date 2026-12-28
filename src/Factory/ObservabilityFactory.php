<?php

declare(strict_types=1);

namespace App\Factory;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsCollectorInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Telemetry\Collector\GcCollector;
use Waffle\Commons\Telemetry\Collector\MemoryCollector;
use Waffle\Commons\Telemetry\Exporter\PrometheusExporter;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;
use Waffle\Commons\Telemetry\Middleware\MetricsMiddleware;

/**
 * Ce que la passerelle dit d'elle-même : les métriques (`/waffle-metrics`) et les
 * sondes de l'orchestrateur (`/healthz`, `/readyz`).
 *
 * Les compteurs vivent dans la mémoire partagée d'APCu, jamais sur le tas d'un worker :
 * une seule lecture les donne pour toute l'instance. Sans APCu, rien n'est compté.
 *
 * Une seule règle d'accès pour la page des métriques et le rapport détaillé de
 * `/readyz` : le jeton porteur `waffle.telemetry.metrics.token` (METRICS_TOKEN) ou une
 * adresse de connexion de `allowed_ips`. Sans l'un ni l'autre, la page est un chemin
 * comme un autre, relayé au monolithe. Derrière un répartiteur, chaque client a
 * l'adresse du répartiteur : utiliser le jeton, et laisser la liste vide.
 */
final readonly class ObservabilityFactory
{
    private const string KEY = 'waffle.telemetry.metrics.';

    /** Ce que les autres pièces comptent : le trafic, le Shield, le limiteur, le circuit de l'amont. */
    public MetricsRegistryInterface $metrics;

    public function __construct(
        private ConfigInterface $config,
        private LoggerInterface $logger,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private ?ApcuMetricStore $store,
    ) {
        $this->metrics = $store === null ? new NullMetricsRegistry() : new MetricsRegistry($store);
    }

    /** Le magasin partagé, quand l'instance a APCu. */
    public static function sharedStore(): ?ApcuMetricStore
    {
        return ApcuMetricStore::isAvailable() ? new ApcuMetricStore() : null;
    }

    /** `/waffle-metrics`, au format Prometheus. Un jeton faible arrête le démarrage. */
    public function metricsPage(): MetricsMiddleware
    {
        return new MetricsMiddleware(
            new PrometheusExporter($this->collectors()),
            $this->responseFactory,
            $this->streamFactory,
            $this->token(),
            $this->allowedIps(),
            $this->logger,
            RateLimitFactory::clientIp($this->config),
            $this->metrics,
        );
    }

    /** `/healthz`, qui ne touche aucune dépendance, et `/readyz`, qui rend `$readiness`. */
    public function probes(ReadinessProbe $readiness): ProbeMiddleware
    {
        return new ProbeMiddleware(
            $readiness,
            $this->responseFactory,
            $this->streamFactory,
            $this->token(),
            $this->allowedIps(),
            $this->logger,
            RateLimitFactory::clientIp($this->config),
            $this->metrics,
        );
    }

    /**
     * Le worker qui répond (sa mémoire, son ramasse-miettes), puis ce que l'instance a compté. Aucune
     * jauge du pool de la base : il n'en publie pas encore, et un zéro permanent tromperait.
     *
     * @return list<MetricsCollectorInterface>
     */
    private function collectors(): array
    {
        $collectors = [new MemoryCollector(), new GcCollector()];
        if ($this->metrics instanceof MetricsCollectorInterface) {
            $collectors[] = $this->metrics;
        }

        if ($this->store !== null) {
            $collectors[] = $this->store;
        }

        return $collectors;
    }

    /** Vide vaut absent : le compose transmet toujours la variable. */
    private function token(): ?string
    {
        $token = $this->config->getString(self::KEY . 'token') ?? '';

        return $token === '' ? null : $token;
    }

    /** @return list<string> */
    private function allowedIps(): array
    {
        return ConfigList::strings($this->config, self::KEY . 'allowed_ips');
    }
}
