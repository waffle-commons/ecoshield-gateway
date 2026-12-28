<?php

declare(strict_types=1);

namespace App\Shield;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Exception\CacheBackendUnavailableExceptionInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;

/**
 * Le « Shield » : cache des réponses du monolithe legacy (pilier 3).
 *
 * Ce qu'il accepte de mutualiser est dans {@see CachePolicy}, ce que sa clé
 * distingue dans {@see CacheKey}, et la forme d'une entrée dans
 * {@see CachedEntry} ; cette classe les relie au stockage PSR-16.
 *
 * ## La tension avec la mémoire constante
 *
 * Mettre en cache impose de matérialiser le corps en mémoire, ce qui est
 * exactement ce que {@see \App\Proxy\ProxyController} refuse de faire pour tenir
 * $\Delta M = 0$. Les deux propriétés sont donc conciliées par un **plafond de
 * taille** : au-delà de `shield.max_body_bytes`, la réponse traverse la
 * passerelle en flux et n'est pas mise en cache du tout. Une passerelle qui
 * mettrait tout en cache échangerait sa garantie mémoire contre un taux de hit,
 * et perdrait la seule chose que ce POC cherche à démontrer.
 *
 * ## Un cache indisponible n'est pas une panne
 *
 * Le Shield est une optimisation : l'amont reste la source. Si son stockage
 * (Redis) ne répond plus, une lecture est un miss et une écriture n'a pas lieu,
 * avec un avertissement dans le journal — jamais une erreur 500. Le limiteur et
 * le disjoncteur font de même avec leur propre stockage.
 *
 * `final readonly`, sans état d'instance : sûre dans la boucle worker.
 */
final readonly class ResponseCache
{
    /** L'en-tête de réponse qui porte le verdict du Shield ({@see CacheVerdict}). */
    public const string HEADER = 'X-EcoShield-Cache';

    /** Le compteur des réponses par verdict : la part de `HIT` est celle que le monolithe n'a pas servie. */
    public const string RESPONSES_METRIC = 'ecoshield_shield_responses_total';

    /** Durée de vie d'une entrée, en secondes, quand `gateway.shield.ttl` ne la fixe pas. */
    public const int DEFAULT_TTL_SECONDS = 30;

    /**
     * Taille de corps au-delà de laquelle le Shield laisse filer sans mettre en
     * cache, quand `gateway.shield.max_body_bytes` ne la fixe pas.
     */
    public const int DEFAULT_MAX_BODY_BYTES = 262_144;

    public function __construct(
        private CacheInterface $cache,
        private StreamFactoryInterface $streams,
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        private int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        private LoggerInterface $logger = new NullLogger(),
        private MetricsRegistryInterface $metrics = new NullMetricsRegistry(),
    ) {}

    /**
     * Rend la réponse mise en cache pour cette requête, ou `null`.
     */
    public function lookup(ServerRequestInterface $request, ResponseInterface $template): ?ResponseInterface
    {
        if (!CachePolicy::isCacheable($request)) {
            return null;
        }

        try {
            $stored = $this->cache->get(CacheKey::of($request));
        } catch (CacheBackendUnavailableExceptionInterface $unavailable) {
            $this->logger->warning('Shield cache backend unavailable; the request bypasses the cache.', [
                'exception' => $unavailable,
            ]);

            return null;
        }

        // Une entrée mal formée est un miss : voir CachedEntry::fromArray().
        $entry = is_array($stored) ? CachedEntry::fromArray($stored) : null;
        if ($entry === null) {
            return null;
        }

        return $this->mark($entry->toResponse($template, $this->streams), CacheVerdict::Hit);
    }

    /**
     * Mémorise la réponse amont quand elle est mutualisable, et rend la réponse
     * à émettre dans tous les cas.
     *
     * Le corps d'une réponse mise en cache vient d'être lu : la réponse rendue en
     * porte un flux neuf, et émettre celle reçue enverrait un corps vide. D'où
     * `#[\NoDiscard]`.
     */
    #[WorkerSafe(
        reason: 'the write goes through the injected PSR-16 cache to its backend, never into this object: Redis in the shipped configuration, or the file store; the array adapter implements ResettableInterface and Container::reset() clears it after every request. This class is final readonly and holds no state of its own',
    )]
    #[\NoDiscard('the stored body was consumed: emit the returned response, not the one passed in')]
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!CachePolicy::isCacheable($request) || !CachePolicy::isStorable($response)) {
            return $this->mark($response, CacheVerdict::Bypass);
        }

        $stream = $response->getBody();
        $declared = $stream->getSize();

        // Taille inconnue (réponse en flux) ou trop grande : on laisse passer
        // sans jamais matérialiser le corps — la garantie mémoire prime.
        if ($declared === null || $declared > $this->maxBodyBytes) {
            return $this->mark($response, CacheVerdict::Stream);
        }

        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = $stream->getContents();

        // Le corps vient d'être consommé : la réponse rendue porte un flux neuf
        // dans tous les cas, sinon l'appelant émettrait une réponse vide.
        $replayable = $response->withBody($this->streams->createStream($body));

        try {
            $this->cache->set(CacheKey::of($request), CachedEntry::of($response, $body)->toArray(), $this->ttlSeconds);
        } catch (CacheBackendUnavailableExceptionInterface $unavailable) {
            $this->logger->warning('Shield cache backend unavailable; the response is not stored.', [
                'exception' => $unavailable,
            ]);

            return $this->mark($replayable, CacheVerdict::Bypass);
        }

        return $this->mark($replayable, CacheVerdict::Miss);
    }

    /**
     * Rend le verdict du Shield observable : pour le client, dans l'en-tête
     * {@see self::HEADER} ; pour l'exploitant, dans le compteur {@see self::RESPONSES_METRIC}.
     */
    private function mark(ResponseInterface $response, CacheVerdict $verdict): ResponseInterface
    {
        $this->metrics->increment(self::RESPONSES_METRIC, labels: ['verdict' => $verdict->value]);

        return $response->withHeader(self::HEADER, $verdict->value);
    }
}
