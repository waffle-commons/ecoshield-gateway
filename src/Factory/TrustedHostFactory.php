<?php

declare(strict_types=1);

namespace App\Factory;

use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Pipeline\Exception\InvalidTrustedHostsException;
use Waffle\Commons\Pipeline\Middleware\TrustedHostMiddleware;

/**
 * Le contrôle d'hôte (`waffle.trusted_hosts`) : une passerelle est exposée par
 * construction, et un Host forgé est le vecteur classique d'empoisonnement de
 * cache et de redirection.
 *
 * Une allow-list vide désactive le contrôle. C'est une commodité de
 * développement, jamais un état de production : la passerelle refuse alors de
 * démarrer.
 */
final class TrustedHostFactory
{
    /**
     * @throws InvalidTrustedHostsException En production, quand l'allow-list ne nomme aucun hôte.
     */
    public static function middleware(ConfigInterface $config, bool $production): TrustedHostMiddleware
    {
        // `getArray()` rend un tableau non typé : le middleware attend une
        // list<string>, et une entrée non-chaîne dans l'allow-list serait un
        // trou de sécurité silencieux plutôt qu'une erreur de configuration.
        $trustedHosts = array_values(array_filter($config->getArray('waffle.trusted_hosts') ?? [], is_string(...)));

        return new TrustedHostMiddleware($trustedHosts, allowEmpty: !$production);
    }
}
