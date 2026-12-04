<?php

declare(strict_types=1);

namespace AppTests\Proxy;

use App\Proxy\ForwardedHeaders;
use App\Proxy\ProxyController;
use App\Proxy\UpstreamTarget;
use AppTests\Helper\ProxyFixture;
use AppTests\Helper\RecordingClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Http\Response;

/**
 * The forwarding trail the upstream receives: written by this hop, never
 * inherited from the client. Every case goes through {@see ProxyController::proxy()}.
 */
#[CoversClass(ForwardedHeaders::class)]
#[CoversClass(ProxyController::class)]
#[CoversClass(UpstreamTarget::class)]
final class ForwardedHeadersTest extends TestCase
{
    public function testHostIsRewrittenToTheUpstreamNotInheritedFromTheClient(): void
    {
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request()->withHeader('Host', 'gateway.test');

        ProxyFixture::controller($client)->proxy($request);

        self::assertSame('upstream.internal:8080', $client->lastRequest()?->getHeaderLine('Host'));
    }

    public function testAppendsTheRealPeerToAForgedForwardedForChain(): void
    {
        // A client may send its own X-Forwarded-For to fake its origin. The real
        // peer must be APPENDED last, where a correct consumer reads it.
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request()->withHeader('X-Forwarded-For', '10.0.0.1');

        ProxyFixture::controller($client)->proxy($request);

        self::assertSame('10.0.0.1, 203.0.113.7', $client->lastRequest()?->getHeaderLine('X-Forwarded-For'));
        self::assertSame('http', $client->lastRequest()?->getHeaderLine('X-Forwarded-Proto'));
        self::assertSame('gateway.test', $client->lastRequest()?->getHeaderLine('X-Forwarded-Host'));
    }

    public function testStripsTheWholeForwardingHeaderFamilyFromTheClient(): void
    {
        // Rewriting only X-Forwarded-{For,Proto,Host} would leave the client
        // authoring Forwarded / X-Real-IP, which upstreams also trust.
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request()
            ->withHeader('Forwarded', 'for=1.2.3.4;proto=https')
            ->withHeader('X-Real-IP', '1.2.3.4')
            ->withHeader('X-Forwarded-Port', '443')
            ->withHeader('X-Forwarded-Prefix', '/admin');

        ProxyFixture::controller($client)->proxy($request);

        $sent = $client->lastRequest();
        self::assertFalse($sent?->hasHeader('Forwarded'));
        self::assertFalse($sent?->hasHeader('X-Real-IP'));
        self::assertFalse($sent?->hasHeader('X-Forwarded-Port'));
        self::assertFalse($sent?->hasHeader('X-Forwarded-Prefix'));
    }

    public function testWritesNoForwardedForWithoutAPeer(): void
    {
        // No observed peer and no chain: there is nothing this hop can vouch for.
        $client = new RecordingClient(new Response(statusCode: 200));

        ProxyFixture::controller($client)->proxy(ProxyFixture::request(serverParams: []));

        self::assertFalse($client->lastRequest()?->hasHeader('X-Forwarded-For'));
        self::assertSame('http', $client->lastRequest()?->getHeaderLine('X-Forwarded-Proto'));
    }
}
