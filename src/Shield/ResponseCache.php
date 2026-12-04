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

/**
 * Le « Shield » : cache des réponses du monolithe legacy (pilier 3).
 *
 * Décharger la base de données sous-jacente est le but ; le faire *correctement*
 * suppose de refuser de mettre en cache bien plus de choses qu'on n'en accepte.
 *
 * ## Ce qui n'est jamais mis en cache, et pourquoi
 *
 *  - **Autre chose qu'un GET/HEAD.** Une écriture n'a pas de représentation
 *    réutilisable, et servir une réponse de POST à un autre client serait une
 *    fuite de données, pas une optimisation.
 *  - **Toute requête porteuse d'un `Authorization`, d'un `Cookie` ou de tout
 *    en-tête dont le nom désigne un secret** (`X-Api-Key`, `X-Auth-Token`…).
 *    Ces réponses sont par défaut *privées* : les mutualiser entre clients est
 *    le grand classique du cache de passerelle, et c'est une fuite de session.
 *  - **Toute réponse autre que 200**, ou portant `Set-Cookie`, `Cache-Control:
 *    no-store` ou `private` — l'amont a explicitement dit non.
 *  - **Toute réponse qui annonce `Vary` sur un en-tête absent de la clé**, ou
 *    `Vary: *` : sa représentation dépend de ce que la clé ne voit pas.
 *
 * ## Ce que la clé distingue
 *
 * La méthode, le schéma, l'hôte et le port demandés (le proxy les transmet à
 * l'amont, qui peut en tirer ses liens), le chemin, la query, et les en-têtes de
 * négociation sur lesquels une représentation varie couramment : `Accept`,
 * `Accept-Encoding`, `Accept-Language` et `Origin`.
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
    /** Préfixe de clé — versionné pour qu'un changement de format n'empoisonne pas un cache existant. */
    private const string KEY_PREFIX = 'es2.';

    /**
     * Longueur du condensat conservée dans la clé.
     *
     * PSR-16 plafonne les clés à 64 caractères et le framework applique la
     * limite : un sha256 complet (64) plus un préfixe la dépasse. 40 caractères
     * hexadécimaux laissent 160 bits — une collision servirait la mauvaise page
     * à un client, donc la marge est prise du côté sûr plutôt qu'au plus court.
     */
    private const int KEY_HASH_LENGTH = 40;

    /**
     * En-têtes de requête repris dans la clé, en minuscules. Une réponse ne peut
     * annoncer `Vary` que sur eux (ou sur `Host`, déjà dans la clé).
     */
    private const array KEYED_REQUEST_HEADERS = ['accept', 'accept-encoding', 'accept-language', 'origin'];

    /**
     * Nom d'en-tête de requête qui désigne un secret : la réponse peut dépendre de
     * qui le porte. Le filtre est large exprès — un faux positif ne coûte qu'un miss.
     */
    private const string CREDENTIAL_HEADER = '/auth|cookie|token|api-?key|session|secret|signature|credential|password|jwt|bearer/';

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
    ) {}

    /**
     * Rend la réponse mise en cache pour cette requête, ou `null`.
     */
    public function lookup(ServerRequestInterface $request, ResponseInterface $template): ?ResponseInterface
    {
        if (!$this->isCacheable($request)) {
            return null;
        }

        // Frontière de désérialisation : ce que rend le cache est du `mixed`
        // tant qu'il n'a pas été prouvé. Chaque champ est donc vérifié SUR PLACE,
        // sans variable intermédiaire — une entrée mal formée (format changé,
        // backend partagé avec un autre service) doit se solder par un miss, pas
        // par une réponse à moitié reconstruite.
        try {
            $entry = $this->cache->get($this->key($request));
        } catch (CacheBackendUnavailableExceptionInterface $unavailable) {
            $this->logger->warning('Shield cache backend unavailable; the request bypasses the cache.', [
                'exception' => $unavailable,
            ]);

            return null;
        }

        if (
            !is_array($entry)
            || !is_int($entry['status'] ?? null)
            || !is_array($entry['headers'] ?? null)
            || !is_string($entry['body'] ?? null)
        ) {
            return null;
        }

        $response = $template->withStatus($entry['status'])->withBody($this->streams->createStream($entry['body']));

        foreach ($entry['headers'] as $name => $values) {
            if (!is_array($values)) {
                continue;
            }

            // Les valeurs sont filtrées, pas castées : une entrée corrompue doit
            // perdre l'en-tête douteux, jamais fabriquer une chaîne à partir de
            // n'importe quoi et la renvoyer au client comme si l'amont l'avait émise.
            $strings = array_values(array_filter($values, is_string(...)));
            if ($strings === []) {
                continue;
            }

            $response = $response->withHeader((string) $name, $strings);
        }

        // Rendre le hit observable : sans cet en-tête, le bénéfice du Shield
        // n'est mesurable qu'indirectement, au chronomètre.
        return $response->withHeader('X-EcoShield-Cache', 'HIT');
    }

    /**
     * Mémorise la réponse amont quand elle est mutualisable, et la rend
     * inchangée dans tous les cas.
     */
    #[WorkerSafe(
        reason: 'the write goes through the injected PSR-16 cache to its backend, never into this object: Redis in the shipped configuration, or the file store; the array adapter implements ResettableInterface and Container::reset() clears it after every request. This class is final readonly and holds no state of its own',
    )]
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->isCacheable($request) || !$this->isStorable($response)) {
            return $response->withHeader('X-EcoShield-Cache', 'BYPASS');
        }

        $stream = $response->getBody();
        $declared = $stream->getSize();

        // Taille inconnue (réponse en flux) ou trop grande : on laisse passer
        // sans jamais matérialiser le corps — la garantie mémoire prime.
        if ($declared === null || $declared > $this->maxBodyBytes) {
            return $response->withHeader('X-EcoShield-Cache', 'STREAM');
        }

        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = $stream->getContents();

        // Le corps vient d'être consommé : la réponse rendue porte un flux neuf
        // dans tous les cas, sinon l'appelant émettrait une réponse vide.
        $replayable = $response->withBody($this->streams->createStream($body));

        try {
            $this->cache->set(
                $this->key($request),
                [
                    'status' => $response->getStatusCode(),
                    'headers' => $response->getHeaders(),
                    'body' => $body,
                ],
                $this->ttlSeconds,
            );
        } catch (CacheBackendUnavailableExceptionInterface $unavailable) {
            $this->logger->warning('Shield cache backend unavailable; the response is not stored.', [
                'exception' => $unavailable,
            ]);

            return $replayable->withHeader('X-EcoShield-Cache', 'BYPASS');
        }

        return $replayable->withHeader('X-EcoShield-Cache', 'MISS');
    }

    private function isCacheable(ServerRequestInterface $request): bool
    {
        if (!in_array(mb_strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return false;
        }

        foreach (array_keys($request->getHeaders()) as $name) {
            if (preg_match(self::CREDENTIAL_HEADER, mb_strtolower((string) $name)) === 1) {
                return false;
            }
        }

        return true;
    }

    private function isStorable(ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 200 || $response->hasHeader('Set-Cookie')) {
            return false;
        }

        foreach ($response->getHeader('Cache-Control') as $directive) {
            $value = mb_strtolower($directive);
            if (str_contains($value, 'no-store') || str_contains($value, 'private')) {
                return false;
            }
        }

        return !$this->variesOutsideTheKey($response);
    }

    /**
     * `Vary: *`, ou un `Vary` sur un en-tête que la clé ne distingue pas : la
     * même clé couvrirait des représentations différentes.
     */
    private function variesOutsideTheKey(ResponseInterface $response): bool
    {
        foreach ($response->getHeader('Vary') as $line) {
            foreach (explode(',', $line) as $field) {
                $name = mb_strtolower(mb_trim($field));
                if ($name !== '' && $name !== 'host' && !in_array($name, self::KEYED_REQUEST_HEADERS, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * La clé couvre la méthode, la cible complète vue du client et les en-têtes
     * de négociation : deux requêtes ne partagent une entrée que si elles
     * demandent littéralement la même représentation.
     *
     * Chaque composant est préfixé de sa longueur en octets : une valeur
     * d'en-tête qui contient un séparateur ne reproduit pas la clé d'une autre
     * combinaison.
     */
    private function key(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();

        $parts = [
            mb_strtoupper($request->getMethod()),
            $uri->getScheme(),
            $uri->getHost(),
            (string) $uri->getPort(),
            $uri->getPath(),
            $uri->getQuery(),
        ];
        foreach (self::KEYED_REQUEST_HEADERS as $header) {
            $parts[] = $request->getHeaderLine($header);
        }

        $material = '';
        foreach ($parts as $part) {
            $material .= mb_strlen($part, '8bit') . ':' . $part . ';';
        }

        $digest = hash('sha256', $material);

        return self::KEY_PREFIX . mb_substr($digest, 0, self::KEY_HASH_LENGTH);
    }
}
