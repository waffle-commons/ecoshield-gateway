<?php

declare(strict_types=1);

namespace App\Factory;

use App\Exception\TestEnvironmentServedException;
use Waffle\Commons\Contracts\Constant\Constant;

/**
 * GW-06 : la garde du contrôleur frontal, appelée par public/index.php avant
 * AppKernelFactory::create().
 *
 * L'environnement `test` est réservé à la suite PHPUnit, qui assemble la
 * passerelle en mémoire sans passer par public/index.php. Servi, il compterait
 * comme du développement (AppKernelFactory::isProduction() le range avec `dev`).
 * La comparaison est exacte, comme celle d'isProduction() : tout autre nom,
 * `Test` compris, reçoit déjà les garde-fous de production.
 *
 * La même garde que celle du squelette du framework.
 */
final readonly class FrontControllerGuard
{
    /**
     * @throws TestEnvironmentServedException Quand $env vaut `test`.
     */
    public static function assertServable(string $env): void
    {
        if ($env === Constant::ENV_TEST) {
            throw TestEnvironmentServedException::create();
        }
    }
}
