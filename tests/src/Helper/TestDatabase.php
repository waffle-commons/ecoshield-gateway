<?php

declare(strict_types=1);

namespace AppTests\Helper;

use RuntimeException;

/**
 * Le PostgreSQL des tests qui en ont besoin : qu'une connexion porte ses délais, et que
 * la base coupe une requête trop longue, ne se prouve que contre un vrai serveur.
 *
 * `ECOSHIELD_TEST_DATABASE_URL` le désigne. phpunit.xml le règle sur le service
 * `waffle-postgres` du monorepo, où tournent les portes de qualité ; la CI de la
 * passerelle le remplace par son propre service PostgreSQL. Rien n'y est écrit.
 */
final class TestDatabase
{
    /**
     * Les clés `waffle.database.*` de ce serveur.
     *
     * @return array<string, string>
     */
    public static function settings(): array
    {
        $url = getenv('ECOSHIELD_TEST_DATABASE_URL');
        $parts = is_string($url) ? parse_url($url) : false;
        if (!is_array($parts)) {
            throw new RuntimeException('ECOSHIELD_TEST_DATABASE_URL must be a pgsql:// URL.');
        }

        return [
            'waffle.database.host' => $parts['host'] ?? '',
            'waffle.database.port' => (string) ($parts['port'] ?? 5432),
            'waffle.database.database' => mb_ltrim($parts['path'] ?? '', '/'),
            'waffle.database.username' => $parts['user'] ?? '',
            'waffle.database.password' => $parts['pass'] ?? '',
        ];
    }
}
