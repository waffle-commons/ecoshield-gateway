<?php

declare(strict_types=1);

namespace AppTests\Proxy;

use App\Exception\GatewayException;
use App\Proxy\ProxyController;
use App\Proxy\UpstreamTarget;
use AppTests\Helper\ProxyFixture;
use AppTests\Helper\RecordingClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Waffle\Commons\Http\Response;

/**
 * Where the proxy sends a request: the configured upstream only, and never
 * outside its base path. Every case goes through {@see ProxyController::proxy()}.
 */
#[CoversClass(UpstreamTarget::class)]
#[CoversClass(ProxyController::class)]
#[CoversClass(GatewayException::class)]
final class UpstreamTargetTest extends TestCase
{
    public function testTargetsTheUpstreamAuthorityAndPreservesPathAndQuery(): void
    {
        $client = new RecordingClient(new Response(statusCode: 200));
        ProxyFixture::controller($client)->proxy(ProxyFixture::request());

        $sent = $client->lastRequest();
        self::assertInstanceOf(RequestInterface::class, $sent);
        self::assertSame('upstream.internal:8080', $sent->getUri()->getAuthority());
        self::assertSame('/orders/42', $sent->getUri()->getPath());
        self::assertSame('q=1', $sent->getUri()->getQuery());
        // The client never dictates the destination — only path and query.
        self::assertSame('http', $sent->getUri()->getScheme());
    }

    public function testKeepsTheUpstreamBasePathAsAPrefix(): void
    {
        // A sub-path deployment: the client's path lands under the upstream's
        // own base path, and a fragment never travels.
        $client = new RecordingClient(new Response(statusCode: 200));
        ProxyFixture::controller(
            $client,
            upstream: 'http://upstream.internal:8080/legacy/',
        )->proxy(ProxyFixture::request(uri: 'http://gateway.test/orders/42?q=1#top'));

        $sent = $client->lastRequest();
        self::assertInstanceOf(RequestInterface::class, $sent);
        self::assertSame('/legacy/orders/42', $sent->getUri()->getPath());
        self::assertSame('q=1', $sent->getUri()->getQuery());
        self::assertSame('', $sent->getUri()->getFragment());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function traversalProvider(): iterable
    {
        yield 'literal' => ['http://gateway.test/a/../../etc/passwd'];
        yield 'percent-encoded' => ['http://gateway.test/a/%2e%2e/%2e%2e/etc/passwd'];
        yield 'percent-encoded uppercase' => ['http://gateway.test/a/%2E%2E/etc/passwd'];
        yield 'double-encoded' => ['http://gateway.test/a/%252e%252e/etc/passwd'];
        yield 'backslash separator' => ['http://gateway.test/a/..\\..\\etc'];
    }

    #[DataProvider('traversalProvider')]
    public function testRejectsEveryEncodingOfTraversal(string $uri): void
    {
        // A literal `..` test is not enough: %2e%2e passes it, and %252e%252e
        // passes a single decode. The guard decodes to a fixed point first.
        $this->expectException(GatewayException::class);
        $this->expectExceptionCode(400);

        ProxyFixture::controller(new RecordingClient(new Response(statusCode: 200)))->proxy(ProxyFixture::request(
            uri: $uri,
        ));
    }

    public function testRejectsANullByteInTheTarget(): void
    {
        // %00 truncates the path for some upstream filesystems, so it must not
        // survive the hop even though it is neither `..` nor `//`.
        $this->expectException(GatewayException::class);
        $this->expectExceptionCode(400);

        ProxyFixture::controller(new RecordingClient(new Response(statusCode: 200)))->proxy(ProxyFixture::request(
            uri: 'http://gateway.test/files/report%00.pdf',
        ));
    }

    public function testRejectsATargetEncodedMoreDeeplyThanTheDecoderFollows(): void
    {
        // The decoder is bounded, so a value still changing when the bound is
        // reached has NOT been fully resolved. Adjudicating on the partial
        // result would approve a `..` that an upstream decoding one level
        // further would see, so the guard refuses instead.
        $this->expectException(GatewayException::class);
        $this->expectExceptionCode(400);

        ProxyFixture::controller(new RecordingClient(new Response(statusCode: 200)))->proxy(ProxyFixture::request(
            uri: 'http://gateway.test/a/%252525252e%252525252e/etc',
        ));
    }

    public function testAllowsALegitimateFilenameContainingDots(): void
    {
        // `..` as a SUBSTRING is harmless — only a whole `..` segment climbs.
        $client = new RecordingClient(new Response(statusCode: 200));
        ProxyFixture::controller($client)->proxy(ProxyFixture::request(uri: 'http://gateway.test/files/notes..bak'));

        self::assertSame('/files/notes..bak', $client->lastRequest()?->getUri()->getPath());
    }

    public function testRejectsAProtocolRelativeTarget(): void
    {
        // A leading `//` is how a client redirects the proxy at a host it chose.
        $this->expectException(GatewayException::class);
        $this->expectExceptionCode(400);

        ProxyFixture::controller(new RecordingClient(new Response(statusCode: 200)))->proxy(ProxyFixture::request(
            uri: 'http://gateway.test//evil.example.com/steal',
        ));
    }
}
