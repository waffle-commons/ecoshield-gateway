<?php

declare(strict_types=1);

namespace AppTests\Proxy;

use App\Exception\GatewayException;
use App\Factory\UpstreamClientFactory;
use App\Http\HopByHopHeaders;
use App\Proxy\ProxyController;
use AppTests\Helper\ProxyFixture;
use AppTests\Helper\RecordingClient;
use AppTests\Helper\ScriptedClient;
use AppTests\Helper\StubCircuitStorage;
use AppTests\Helper\StubConfig;
use AppTests\Helper\ThrowingClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Waffle\Commons\Contracts\CircuitBreaker\Exception\CircuitOpenExceptionInterface;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Http\Response;
use Waffle\Commons\Http\Stream;
use Waffle\Commons\HttpClient\Resilience\CircuitObservers;

#[CoversClass(ProxyController::class)]
#[CoversClass(HopByHopHeaders::class)]
#[CoversClass(GatewayException::class)]
final class ProxyControllerTest extends TestCase
{
    public function testStripsHopByHopHeadersFromTheForwardedRequest(): void
    {
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request()
            ->withHeader('Keep-Alive', 'timeout=5')
            ->withHeader('Proxy-Authorization', 'Basic zzz')
            ->withHeader('Accept', 'application/json');

        ProxyFixture::controller($client)->proxy($request);

        $sent = $client->lastRequest();
        self::assertNotNull($sent);
        self::assertFalse($sent->hasHeader('Keep-Alive'));
        self::assertFalse($sent->hasHeader('Proxy-Authorization'));
        self::assertSame('application/json', $sent->getHeaderLine('Accept'));
    }

    public function testStripsHeadersNamedByTheConnectionHeader(): void
    {
        // RFC 9110 §7.6.1: Connection lists ADDITIONAL hop-by-hop fields. A proxy
        // that forwards them leaks headers the client expected to die at the hop.
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request()
            ->withHeader('Connection', 'X-Internal-Auth, X-Trace')
            ->withHeader('X-Internal-Auth', 'secret')
            ->withHeader('X-Trace', 'abc')
            ->withHeader('X-Keep', 'yes');

        ProxyFixture::controller($client)->proxy($request);

        $sent = $client->lastRequest();
        self::assertNotNull($sent);
        self::assertFalse($sent->hasHeader('X-Internal-Auth'));
        self::assertFalse($sent->hasHeader('X-Trace'));
        self::assertFalse($sent->hasHeader('Connection'));
        self::assertSame('yes', $sent->getHeaderLine('X-Keep'));
    }

    public function testRejectsRequestSmugglingViaConflictingFraming(): void
    {
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request('POST')
            ->withHeader('Content-Length', '5')
            ->withHeader('Transfer-Encoding', 'chunked');

        $this->expectException(GatewayException::class);
        $this->expectExceptionCode(400);

        ProxyFixture::controller($client)->proxy($request);
    }

    public function testRejectsConflictingContentLengthValues(): void
    {
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request('POST')->withHeader('Content-Length', ['5', '9']);

        $this->expectException(GatewayException::class);
        $this->expectExceptionCode(400);

        ProxyFixture::controller($client)->proxy($request);
    }

    public function testUpstreamFailureBecomesABadGatewayWithoutLeakingTopology(): void
    {
        $controller = ProxyFixture::controller(new ThrowingClient());

        try {
            $controller->proxy(ProxyFixture::request());
            self::fail('Expected a GatewayException.');
        } catch (GatewayException $e) {
            self::assertSame(502, $e->getCode());
            // The client-facing message must not name the upstream host.
            self::assertStringNotContainsString('upstream.internal', $e->getMessage());
            self::assertNotNull($e->getPrevious());
        }
    }

    public function testAnOpenCircuitBecomesServiceUnavailableWithoutCallingTheUpstream(): void
    {
        // The shipped decorators, with an open circuit: nothing leaves the
        // gateway, so the answer is 503 rather than a bad gateway.
        $transport = new ScriptedClient(new Response(statusCode: 200), failures: 0);
        $client = UpstreamClientFactory::resilient(
            $transport,
            new StubConfig(),
            new StubCircuitStorage(allow: false),
            new CircuitObservers(),
        );

        try {
            ProxyFixture::controller($client)->proxy(ProxyFixture::request());
            self::fail('Expected a GatewayException.');
        } catch (GatewayException $e) {
            self::assertSame(503, $e->getCode());
            self::assertStringNotContainsString('upstream.internal', $e->getMessage());
            self::assertInstanceOf(CircuitOpenExceptionInterface::class, $e->getPrevious());
            self::assertSame(0, $transport->calls);
        }
    }

    public function testARetriedAttemptCarriesTheSameInboundStream(): void
    {
        // Retries must not copy the body either: each attempt hands the
        // transport the very stream the client sent (Client rewinds it).
        $transport = new ScriptedClient(new Response(statusCode: 200), failures: 1);
        $client = UpstreamClientFactory::resilient(
            $transport,
            new StubConfig([
                'waffle.http_client.resilience.base_delay_ms' => '1',
                'waffle.http_client.resilience.max_delay_ms' => '1',
            ]),
            null,
            new CircuitObservers(),
        );
        $body = new StreamFactory()->createStream('payload');

        ProxyFixture::controller($client)->proxy(ProxyFixture::request('PUT')->withBody($body));

        self::assertSame([$body, $body], $transport->bodies);
    }

    public function testStripsHopByHopHeadersFromTheResponse(): void
    {
        $upstream = new Response(statusCode: 200)
            ->withHeader('Transfer-Encoding', 'chunked')
            ->withHeader('Connection', 'X-Upstream-Only')
            ->withHeader('X-Upstream-Only', 'leak')
            ->withHeader('Content-Type', 'application/json');

        $response = ProxyFixture::controller(new RecordingClient($upstream))->proxy(ProxyFixture::request());

        self::assertFalse($response->hasHeader('Transfer-Encoding'));
        self::assertFalse($response->hasHeader('Connection'));
        self::assertFalse($response->hasHeader('X-Upstream-Only'));
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(200, $response->getStatusCode());
    }

    public function testPassesTheInboundBodyStreamThroughByReference(): void
    {
        // THE bounded-memory guarantee. The upstream request must carry the SAME
        // stream instance as the inbound request: any copy (notably a `(string)`
        // cast) would materialise the whole body in worker memory and silently
        // turn this into a buffering proxy.
        $client = new RecordingClient(new Response(statusCode: 200));
        $body = new StreamFactory()->createStream('payload');
        $request = ProxyFixture::request('POST')->withBody($body);

        ProxyFixture::controller($client)->proxy($request);

        self::assertSame($body, $client->lastRequest()?->getBody());
    }

    public function testARequestWithoutABodyIsForwardedWithoutOne(): void
    {
        // Forwarding an empty inbound stream would let the HTTP client frame a
        // body anyway: a GET with an empty chunked body and an Expect handshake.
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request();

        ProxyFixture::controller($client)->proxy($request);

        self::assertNotSame($request->getBody(), $client->lastRequest()?->getBody());
        self::assertSame(0, $client->lastRequest()?->getBody()->getSize());
    }

    public function testAnEmptyPhpInputIsNotForwarded(): void
    {
        // The real inbound stream of a worker: no size, seekable. In the CLI it
        // is empty — exactly what a bodyless GET looks like to the proxy.
        $client = new RecordingClient(new Response(statusCode: 200));
        $input = new Stream('php://input', 'r');
        self::assertNull($input->getSize());

        ProxyFixture::controller($client)->proxy(ProxyFixture::request()->withBody($input));

        self::assertNotSame($input, $client->lastRequest()?->getBody());
    }

    public function testAnUnsizedBodyIsPeekedFromItsStartAndForwardedByReference(): void
    {
        // A chunked upload reaches PHP without Content-Length or Transfer-Encoding,
        // like a GET: only the stream can tell. And a JSON POST body has already
        // been read to its end by the request factory, to parse it: this stream
        // yields bytes only once rewound. Peeking where it stands would see an
        // empty body and forward the POST without one (nginx then answers 400).
        $client = new RecordingClient(new Response(statusCode: 200));
        $rewound = false;
        $body = $this->createMock(StreamInterface::class);
        $body->method('getSize')->willReturn(null);
        $body->method('isSeekable')->willReturn(true);
        $body
            ->expects($this->exactly(2))
            ->method('rewind')
            ->willReturnCallback(static function () use (&$rewound): void {
                $rewound = true;
            });
        $body->method('read')->willReturnCallback(static function () use (&$rewound): string {
            return $rewound ? 'p' : '';
        });

        ProxyFixture::controller($client)->proxy(ProxyFixture::request('POST')->withBody($body));

        self::assertSame($body, $client->lastRequest()?->getBody());
    }

    public function testAStreamThatCannotRewindIsForwardedUnpeeked(): void
    {
        $client = new RecordingClient(new Response(statusCode: 200));
        $body = $this->createMock(StreamInterface::class);
        $body->method('getSize')->willReturn(null);
        $body->method('isSeekable')->willReturn(false);
        $body->expects($this->never())->method('read');

        ProxyFixture::controller($client)->proxy(ProxyFixture::request('POST')->withBody($body));

        self::assertSame($body, $client->lastRequest()?->getBody());
    }

    public function testForwardsTheMethodUnchanged(): void
    {
        $client = new RecordingClient(new Response(statusCode: 204));
        ProxyFixture::controller($client)->proxy(ProxyFixture::request('DELETE'));

        self::assertSame('DELETE', $client->lastRequest()?->getMethod());
    }
}
