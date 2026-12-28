<?php

declare(strict_types=1);

namespace App\Factory;

use Waffle\Commons\Contracts\Config\ConfigInterface;

/**
 * Les listes de chaînes de la configuration, sous leurs deux formes : une liste YAML
 * (hôtes de confiance, adresses admises à la page des métriques), ou une variable
 * d'environnement dont les valeurs se séparent par des virgules (proxys de confiance,
 * dépendances indispensables).
 */
final class ConfigList
{
    /**
     * Une liste YAML. `getArray()` rend un tableau non typé : une entrée qui n'est pas
     * une chaîne ne correspondrait jamais à rien, et serait dans une liste d'accès une
     * faute silencieuse. Elle est écartée ici.
     *
     * @return list<string>
     */
    public static function strings(ConfigInterface $config, string $key): array
    {
        return array_values(array_filter($config->getArray($key) ?? [], is_string(...)));
    }

    /**
     * Une variable d'environnement. `%env(...)%` rend une chaîne, ou `null` quand la
     * variable n'existe pas ; les entrées vides sont ignorées.
     *
     * @return list<string>
     */
    public static function commaSeparated(ConfigInterface $config, string $key): array
    {
        $entries = array_map(mb_trim(...), explode(',', $config->getString($key) ?? ''));

        return array_values(array_filter($entries, static fn(string $entry): bool => $entry !== ''));
    }
}
