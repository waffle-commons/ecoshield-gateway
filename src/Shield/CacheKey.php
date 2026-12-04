<?php

declare(strict_types=1);

namespace App\Shield;

use Psr\Http\Message\ServerRequestInterface;

/**
 * La clé d'une entrée du Shield : deux requêtes ne partagent une entrée que si
 * elles demandent littéralement la même représentation.
 *
 * ## Ce que la clé distingue
 *
 * La méthode, le schéma, l'hôte et le port demandés (le proxy les transmet à
 * l'amont, qui peut en tirer ses liens), le chemin, la query, et les en-têtes de
 * négociation sur lesquels une représentation varie couramment : `Accept`,
 * `Accept-Encoding`, `Accept-Language` et `Origin`.
 */
final class CacheKey
{
    /**
     * En-têtes de requête repris dans la clé, en minuscules. Une réponse ne peut
     * annoncer `Vary` que sur eux (ou sur `Host`, déjà dans la clé).
     */
    public const array KEYED_REQUEST_HEADERS = ['accept', 'accept-encoding', 'accept-language', 'origin'];

    /** Préfixe de clé — versionné pour qu'un changement de format n'empoisonne pas un cache existant. */
    private const string PREFIX = 'es2.';

    /**
     * Longueur du condensat conservée dans la clé.
     *
     * PSR-16 plafonne les clés à 64 caractères et le framework applique la
     * limite : un sha256 complet (64) plus un préfixe la dépasse. 40 caractères
     * hexadécimaux laissent 160 bits — une collision servirait la mauvaise page
     * à un client, donc la marge est prise du côté sûr plutôt qu'au plus court.
     */
    private const int HASH_LENGTH = 40;

    /**
     * Chaque composant est préfixé de sa longueur en octets : une valeur d'en-tête
     * qui contient un séparateur ne reproduit pas la clé d'une autre combinaison.
     */
    public static function of(ServerRequestInterface $request): string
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

        return self::PREFIX . mb_substr(hash('sha256', $material), 0, self::HASH_LENGTH);
    }
}
