<?php

declare(strict_types=1);

namespace AppTests\Helper;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;

/**
 * La suite du pipeline, réduite à son compteur : une requête qui l'atteint est une
 * requête qu'aucun middleware testé n'a gardée pour lui.
 */
final class ReachedHandler implements RequestHandlerInterface
{
    public private(set) int $calls = 0;

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        ++$this->calls;

        return new ResponseFactory()->createResponse(204);
    }
}
