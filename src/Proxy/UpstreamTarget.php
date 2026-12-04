<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Exception\GatewayException;
use Psr\Http\Message\UriInterface;

/**
 * Where a proxied request goes: always the configured upstream, never a
 * destination the client chose.
 *
 * Scheme, host and port come from the upstream; the client controls the path
 * and query only. The upstream's own base path is kept as a prefix, so the
 * gateway can sit in front of a sub-path deployment. A target that could climb
 * out of that base path is refused before anything is sent.
 */
final readonly class UpstreamTarget
{
    /** Bounded so a deeply nested percent-encoding cannot spin the decoder. */
    private const int MAX_DECODE_PASSES = 4;

    public function __construct(
        private UriInterface $upstream,
    ) {}

    /** The authority the upstream request is addressed to, for its `Host` header. */
    public function authority(): string
    {
        return $this->upstream->getAuthority();
    }

    /**
     * Maps the inbound path and query onto the upstream.
     *
     * @throws GatewayException When the target could escape the upstream base path.
     */
    public function resolve(UriInterface $inbound): UriInterface
    {
        $path = $inbound->getPath();

        self::assertTraversalFree($path);

        $base = mb_rtrim($this->upstream->getPath(), '/');

        return $this->upstream
            ->withPath($base . $path)
            ->withQuery($inbound->getQuery())
            ->withFragment('');
    }

    /**
     * Rejects any target that could escape the upstream base path.
     *
     * The check runs on a fully decoded copy while the ORIGINAL, still-encoded
     * path is what gets forwarded — the upstream must receive what the client
     * actually sent, so decoding here is for adjudication only.
     *
     * Decoding is repeated until it reaches a fixed point because a single pass
     * is not enough: `%2e%2e` survives a literal `..` test, and `%252e%252e`
     * survives one decode and becomes `%2e%2e`. The loop is bounded so a
     * pathological input cannot spin.
     *
     * Segments are compared exactly rather than with a substring test: `..` as a
     * substring would reject a legitimate file named `notes..bak`, while `..` as
     * a whole segment is the only form that actually climbs a level.
     *
     * @throws GatewayException
     */
    private static function assertTraversalFree(string $path): void
    {
        $decoded = $path;
        $settled = false;

        for ($pass = 0; $pass < self::MAX_DECODE_PASSES; $pass++) {
            $next = rawurldecode($decoded);

            if ($next === $decoded) {
                $settled = true;
                break;
            }

            $decoded = $next;
        }

        // Reaching the bound while the value is STILL changing means the target
        // is more deeply nested than the decoder is willing to follow. Checking
        // the partially-decoded string here would be worse than useless: it
        // would report "no traversal" about a value nobody has fully resolved,
        // and an upstream that decodes one level further than we did would then
        // see the `..` we approved. Nothing legitimate needs this many passes,
        // so refuse instead of guessing.
        if (!$settled) {
            throw GatewayException::invalidTarget('the target is encoded too deeply to validate.');
        }

        // A backslash is a path separator on the upstream's filesystem for some
        // servers, so `..\` is traversal that a `/`-only split would miss.
        $normalised = str_replace('\\', '/', $decoded);

        foreach (explode('/', $normalised) as $segment) {
            if ($segment === '..') {
                throw GatewayException::invalidTarget('path traversal is not permitted.');
            }
        }

        // A leading `//` makes the target protocol-relative, which is how a
        // client redirects the proxy at a host of its choosing.
        if (str_starts_with($normalised, '//')) {
            throw GatewayException::invalidTarget('protocol-relative targets are not permitted.');
        }

        if (str_contains($decoded, "\0")) {
            throw GatewayException::invalidTarget('the target contains a null byte.');
        }
    }
}
