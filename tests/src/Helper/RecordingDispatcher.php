<?php

declare(strict_types=1);

namespace AppTests\Helper;

use Waffle\Commons\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Répartiteur d'événements (PSR-14, par l'interface des contrats) qui garde
 * chaque événement reçu, pour qu'un test voie ce que le disjoncteur a publié.
 */
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public private(set) array $events = [];

    #[\Override]
    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }
}
