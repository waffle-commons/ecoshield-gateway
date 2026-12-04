<?php

declare(strict_types=1);

namespace App\Shield;

/**
 * Ce que le Shield a fait d'une réponse, rendu observable dans l'en-tête
 * {@see ResponseCache::HEADER} : sans lui, son bénéfice ne se mesurerait
 * qu'au chronomètre. Les valeurs sont celles que lisent le banc et le lab.
 */
enum CacheVerdict: string
{
    /** Servie depuis le cache, sans appel à l'amont. */
    case Hit = 'HIT';

    /** Relayée, puis mise en cache. */
    case Miss = 'MISS';

    /** Relayée sans cache : requête ou réponse non mutualisable, ou stockage indisponible. */
    case Bypass = 'BYPASS';

    /** Relayée en flux : corps de taille inconnue, ou au-delà du plafond. */
    case Stream = 'STREAM';
}
