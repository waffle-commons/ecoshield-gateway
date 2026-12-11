<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * GW-06 : le contrôleur frontal ne sert jamais la passerelle réglée sur
 * APP_ENV=test. Cet environnement est réservé à la suite de tests ; servi, il
 * assouplirait les garde-fous de production comme le développement (debug
 * accepté, liste d'hôtes de confiance vide acceptée). Le démarrage est refusé.
 */
final class TestEnvironmentServedException extends RuntimeException
{
    public static function create(): self
    {
        return new self(
            'APP_ENV=test is reserved for the test suite: public/index.php refuses to serve the gateway in it, '
            . 'since it accepts debug and an empty trusted-host list. Set APP_ENV=dev to develop, prod to serve.',
        );
    }
}
