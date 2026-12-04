<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Exception\GatewayException;
use App\Http\HopByHopHeaders;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Waffle\Commons\Contracts\CircuitBreaker\Exception\CircuitOpenExceptionInterface;

/**
 * Streaming reverse proxy (RFC-013 — EcoShield POC, `[GATE-01]`).
 *
 * ## Why this component exists
 *
 * EcoShield is the dogfooding project: a real, useful piece of infrastructure
 * built **exclusively on public Waffle APIs**. Anything the gateway cannot
 * express without reaching into a component's internals is a framework design
 * bug to fix upstream, not something to work around here. This POC found none —
 * PSR-7/17/18 plus the contracts perimeter were sufficient.
 *
 * ## Bounded memory
 *
 * The soak target is $\Delta M = 0$: memory must be constant regardless of
 * payload size, so neither direction may be buffered whole. That property comes
 * from `waffle-commons/http-client`, which already streams both directions in
 * 8 KiB chunks (`CURLOPT_WRITEFUNCTION` on the way down, `CURLOPT_READFUNCTION`
 * with `CURLOPT_UPLOAD` on the way up). This class therefore hands the upstream
 * request the *inbound body stream itself* rather than a copy: a 2 GiB upload
 * traverses the proxy in 8 KiB steps and never lands in worker memory.
 *
 * The one rule that keeps it true: **never call `(string) $body`** on either
 * message. A single string cast silently converts this class from a streaming
 * proxy into a buffering one, and nothing in the type system will complain.
 *
 * ## Resilience
 *
 * The client is whatever the kernel factory injects: in the shipped
 * configuration `RetryingClient(CircuitBreakerClient(Client))` (`[NET-02/03]`,
 * see {@see \App\Factory\UpstreamClientFactory}), with bounded timeouts and
 * retries for idempotent methods only. This class stays a plain PSR-18
 * consumer. An open circuit becomes a 503, because the upstream was not called;
 * any other client failure stays a 502. A retry sends the same inbound stream
 * again, which `Client` rewinds first when it is seekable.
 *
 * ## Statelessness
 *
 * `final readonly`, no instance state beyond injected collaborators, nothing
 * retained between calls — the worker loop sees an identical object on every
 * iteration (`wfl igor` 0 KO).
 */
final readonly class ProxyController
{
    private UpstreamTarget $target;

    /**
     * @param UriInterface     $upstream  The only destination: the client controls path and query.
     * @param ForwardedHeaders $forwarded The forwarding trail written for the upstream.
     */
    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        UriInterface $upstream,
        private ForwardedHeaders $forwarded = new ForwardedHeaders(),
    ) {
        $this->target = new UpstreamTarget($upstream);
    }

    /**
     * Proxies one request upstream and returns the upstream response.
     *
     * @throws GatewayException When the inbound message is unsafe to forward, the
     *                          upstream cannot be reached, or its circuit is open.
     */
    public function proxy(ServerRequestInterface $request): ResponseInterface
    {
        self::assertUnambiguousFraming($request);

        $upstreamRequest = $this->requestFactory->createRequest(
            $request->getMethod(),
            $this->target->resolve($request->getUri()),
        )->withHeader('Host', $this->target->authority());

        foreach (HopByHopHeaders::strip($request) as $name => $values) {
            $header = (string) $name;
            if (ForwardedHeaders::controls($header)) {
                continue;
            }

            $upstreamRequest = $upstreamRequest->withHeader($header, $values);
        }

        $upstreamRequest = $this->forwarded->apply($upstreamRequest, $request);

        // The inbound stream is passed through by reference, NOT copied — this is
        // what makes memory constant with respect to body size. A request without
        // a body keeps the factory's empty one: forwarding php://input for a GET
        // would send an empty chunked body upstream.
        if (self::carriesBody($request)) {
            $upstreamRequest = $upstreamRequest->withBody($request->getBody());
        }

        try {
            $response = $this->client->sendRequest($upstreamRequest);
        } catch (CircuitOpenExceptionInterface $refused) {
            throw GatewayException::upstreamUnavailable($refused);
        } catch (ClientExceptionInterface $failure) {
            throw GatewayException::upstreamUnreachable($failure);
        }

        return self::sanitiseResponse($response);
    }

    /**
     * Whether the inbound request has a body to forward.
     *
     * In a FrankenPHP worker the body is `php://input`, which cannot report its
     * size, and the client's framing does not always reach PHP: a chunked upload
     * arrives with neither `Content-Length` nor `Transfer-Encoding`, exactly like
     * a GET. Headers cannot tell them apart, so the stream is asked instead: one
     * byte is read from its start, then it is rewound. The first rewind matters:
     * the request factory has already read a JSON POST body to parse it, and
     * left the stream at its end. A stream that cannot be rewound is forwarded
     * as it is, since peeking would consume it.
     */
    private static function carriesBody(ServerRequestInterface $request): bool
    {
        $body = $request->getBody();
        $size = $body->getSize();
        if ($size !== null) {
            return $size > 0;
        }

        if (!$body->isSeekable()) {
            return true;
        }

        $body->rewind();
        $empty = $body->read(1) === '';
        $body->rewind();

        return !$empty;
    }

    /**
     * Rejects messages whose framing is ambiguous.
     *
     * A request carrying both `Content-Length` and `Transfer-Encoding` can be
     * read two different ways; when the proxy and the upstream choose
     * differently, one request becomes two — request smuggling. RFC 9112 §6.1
     * permits stripping `Content-Length`, but a gateway cannot know which
     * interpretation the client intended, so it refuses rather than guesses.
     *
     * Multiple conflicting `Content-Length` values are rejected on the same
     * grounds.
     *
     * @throws GatewayException
     */
    private static function assertUnambiguousFraming(ServerRequestInterface $request): void
    {
        $hasLength = $request->hasHeader('Content-Length');
        $hasChunked = $request->hasHeader('Transfer-Encoding');

        if ($hasLength && $hasChunked) {
            throw GatewayException::ambiguousFraming();
        }

        if ($hasLength && count(array_unique($request->getHeader('Content-Length'))) > 1) {
            throw GatewayException::ambiguousFraming();
        }
    }

    /**
     * Strips hop-by-hop headers from the upstream response before it is emitted.
     *
     * The response body stream is returned untouched: the client already filled
     * it in 8 KiB increments, and the emitter drains it the same way, so a large
     * download never materialises in worker memory.
     */
    private static function sanitiseResponse(ResponseInterface $response): ResponseInterface
    {
        // strip() returns the headers it keeps under their own names, values
        // untouched: only the others need removing.
        $kept = HopByHopHeaders::strip($response);

        $sanitised = $response;
        foreach (array_keys($response->getHeaders()) as $name) {
            if (array_key_exists($name, $kept)) {
                continue;
            }

            $sanitised = $sanitised->withoutHeader((string) $name);
        }

        return $sanitised;
    }
}
