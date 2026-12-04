<?php

declare(strict_types=1);

namespace AppTests\Helper;

use App\Proxy\ForwardedHeaders;
use App\Proxy\ProxyController;
use Psr\Http\Client\ClientInterface;
use Waffle\Commons\Http\Factory\RequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Http\Factory\UriFactory;
use Waffle\Commons\Http\ServerRequest;

/**
 * Le proxy que pilotent les tests, et la requête entrante qu'ils lui envoient.
 */
final class ProxyFixture
{
    public const string UPSTREAM = 'http://upstream.internal:8080';

    /** Le pair qui a ouvert la connexion vers la passerelle. */
    public const string PEER = '203.0.113.7';

    public static function controller(
        ClientInterface $client,
        string $upstream = self::UPSTREAM,
        ForwardedHeaders $forwarded = new ForwardedHeaders(),
    ): ProxyController {
        return new ProxyController(
            client: $client,
            requestFactory: new RequestFactory(),
            upstream: new UriFactory()->createUri($upstream),
            forwarded: $forwarded,
        );
    }

    /**
     * @param array<string, string> $serverParams
     */
    public static function request(
        string $method = 'GET',
        string $uri = 'http://gateway.test/orders/42?q=1',
        array $serverParams = ['REMOTE_ADDR' => self::PEER],
    ): ServerRequest {
        return new ServerRequest(
            method: $method,
            uri: new UriFactory()->createUri($uri),
            body: new StreamFactory()->createStream(''),
            serverParams: $serverParams,
        );
    }
}
