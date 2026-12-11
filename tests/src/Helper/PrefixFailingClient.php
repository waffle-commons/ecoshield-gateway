<?php

declare(strict_types=1);

namespace AppTests\Helper;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Http\Response;
use Waffle\Commons\HttpClient\Exception\NetworkException;

/**
 * Transport PSR-18 dont une famille de routes est en panne : un chemin sous
 * `$failingPrefix` échoue au niveau réseau, tout autre reçoit un 200. Il compte
 * les appels de chaque côté, pour qu'un test voie ce qui a quitté la passerelle.
 */
final class PrefixFailingClient implements ClientInterface
{
    public private(set) int $failed = 0;

    public private(set) int $served = 0;

    public function __construct(
        private readonly string $failingPrefix,
    ) {}

    #[\Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (str_starts_with($request->getUri()->getPath(), $this->failingPrefix)) {
            $this->failed++;

            throw new NetworkException($request, 'connection refused', 7);
        }

        $this->served++;

        return new Response(statusCode: 200);
    }
}
