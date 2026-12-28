<?php

declare(strict_types=1);

namespace AppTests\Proxy;

use App\Proxy\ForwardedHeaders;
use App\Proxy\ProxyController;
use App\Proxy\UpstreamTarget;
use AppTests\Helper\ProxyFixture;
use AppTests\Helper\RecordingClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Http\Response;
use Waffle\Commons\Utils\Exception\ValidationException;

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

    public function testReplacesTheChainOfAnUntrustedPeerWithThePeer(): void
    {
        // A client may send its own X-Forwarded-For to fake its origin. From a
        // peer that is not a trusted proxy, the chain is a claim nobody vouched
        // for: the upstream receives the peer alone.
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request()->withHeader('X-Forwarded-For', '10.0.0.1');

        ProxyFixture::controller($client)->proxy($request);

        self::assertSame(ProxyFixture::PEER, $client->lastRequest()?->getHeaderLine('X-Forwarded-For'));
        self::assertSame('http', $client->lastRequest()?->getHeaderLine('X-Forwarded-Proto'));
        self::assertSame('gateway.test', $client->lastRequest()?->getHeaderLine('X-Forwarded-Host'));
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function trustedProxyProvider(): iterable
    {
        yield 'IPv4 range' => [['203.0.113.0/24'], ProxyFixture::PEER, '198.51.100.9, ' . ProxyFixture::PEER];
        yield 'single IPv4 address' => [
            [ProxyFixture::PEER],
            ProxyFixture::PEER,
            '198.51.100.9, ' . ProxyFixture::PEER,
        ];
        yield 'IPv6 range' => [['2001:db8::/32'], '2001:db8::7', '198.51.100.9, 2001:db8::7'];
    }

    /**
     * @param list<string> $trustedProxies
     */
    #[DataProvider('trustedProxyProvider')]
    public function testKeepsTheChainOfATrustedProxyAndAppendsIt(
        array $trustedProxies,
        string $peer,
        string $expected,
    ): void {
        // A load balancer in front of the gateway appended the client it saw:
        // its chain is kept, and this hop appends the balancer.
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request(serverParams: ['REMOTE_ADDR' => $peer])->withHeader(
            'X-Forwarded-For',
            '198.51.100.9',
        );

        ProxyFixture::controller($client, forwarded: new ForwardedHeaders($trustedProxies))->proxy($request);

        self::assertSame($expected, $client->lastRequest()?->getHeaderLine('X-Forwarded-For'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function untrustedPeerProvider(): iterable
    {
        yield 'outside the ranges' => [ProxyFixture::PEER];
        yield 'not an address' => ['unix:/run/frankenphp.sock'];
    }

    #[DataProvider('untrustedPeerProvider')]
    public function testAPeerOutsideTheTrustedProxiesIsNotTrusted(string $peer): void
    {
        $client = new RecordingClient(new Response(statusCode: 200));
        $request = ProxyFixture::request(serverParams: ['REMOTE_ADDR' => $peer])->withHeader(
            'X-Forwarded-For',
            '10.9.9.9',
        );

        ProxyFixture::controller($client, forwarded: new ForwardedHeaders(['10.0.0.0/8']))->proxy($request);

        self::assertSame($peer, $client->lastRequest()?->getHeaderLine('X-Forwarded-For'));
    }

    public function testAnInvalidTrustedProxyIsRefusedWhenTheGatewayAssembles(): void
    {
        $this->expectException(ValidationException::class);

        new ForwardedHeaders(['10.0.0.0/8', 'proxy.internal']);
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
        self::assertNotNull($sent);
        self::assertFalse($sent->hasHeader('Forwarded'));
        self::assertFalse($sent->hasHeader('X-Real-IP'));
        self::assertFalse($sent->hasHeader('X-Forwarded-Port'));
        self::assertFalse($sent->hasHeader('X-Forwarded-Prefix'));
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
