<?php

declare(strict_types=1);

namespace App\Shield;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Ce que le Shield accepte de mutualiser. Décharger la base sous-jacente est le
 * but ; le faire *correctement* suppose de refuser bien plus qu'on n'accepte.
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
 *    `Vary: *` : sa représentation dépend de ce que la clé ne voit pas
 *    ({@see CacheKey}).
 */
final class CachePolicy
{
    /**
     * Nom d'en-tête de requête qui désigne un secret : la réponse peut dépendre de
     * qui le porte. Le filtre est large exprès — un faux positif ne coûte qu'un miss.
     */
    private const string CREDENTIAL_HEADER = '/auth|cookie|token|api-?key|session|secret|signature|credential|password|jwt|bearer/';

    /** Si la réponse à cette requête peut être servie à un autre client. */
    public static function isCacheable(ServerRequestInterface $request): bool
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

    /** Si l'amont permet de garder cette réponse, et si la clé la distingue entièrement. */
    public static function isStorable(ResponseInterface $response): bool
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

        return !self::variesOutsideTheKey($response);
    }

    /**
     * `Vary: *`, ou un `Vary` sur un en-tête que la clé ne distingue pas : la
     * même clé couvrirait des représentations différentes.
     */
    private static function variesOutsideTheKey(ResponseInterface $response): bool
    {
        foreach ($response->getHeader('Vary') as $line) {
            foreach (explode(',', $line) as $field) {
                $name = mb_strtolower(mb_trim($field));
                if ($name !== '' && $name !== 'host' && !in_array($name, CacheKey::KEYED_REQUEST_HEADERS, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
