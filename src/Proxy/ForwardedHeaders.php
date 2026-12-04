<?php

declare(strict_types=1);

namespace App\Proxy;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Utils\Assert;
use Waffle\Commons\Utils\Exception\ValidationException;

/**
 * The forwarding trail the gateway writes for its upstream.
 *
 * The client authors none of it: every header of the forwarding family it sends
 * is dropped ({@see self::controls()}), and the gateway writes `X-Forwarded-For`,
 * `X-Forwarded-Proto` and `X-Forwarded-Host` from what this hop observed.
 *
 * `X-Forwarded-For` keeps the chain it arrived with only when the peer is one of
 * the trusted proxies in front of the gateway (`gateway.trusted_proxies`, the
 * same list the rate limiter reads the client address behind), and appends the
 * peer. From any other peer the chain is a claim nobody vouched for: the peer
 * alone is sent. An upstream that needs the client address reads the chain from
 * the right and takes the first entry that is not one of those trusted proxies.
 */
final readonly class ForwardedHeaders
{
    /**
     * Headers a proxy must control itself rather than inherit from the client.
     *
     * `Host` is recomputed for the upstream authority
     * ({@see UpstreamTarget::authority()}); the `X-Forwarded-*` family is written
     * by {@see self::apply()}, never trusted as received — a client that sends
     * its own `X-Forwarded-For` is attempting to forge its origin.
     */
    private const array CLIENT_CONTROLLED = [
        'host',
        'x-forwarded-for',
        'x-forwarded-proto',
        'x-forwarded-host',
        // The rest of the forwarding family. Dropping only the three headers
        // this class rewrites would let a client keep authorship of the others:
        // `Forwarded` is the RFC 7239 standard form of exactly the information
        // X-Forwarded-* carries, and an upstream that reads it (or X-Real-IP,
        // which many stacks trust for rate-limiting and audit) would believe a
        // value this hop never observed.
        'forwarded',
        'x-real-ip',
        'x-forwarded-port',
        'x-forwarded-prefix',
    ];

    /** @var list<array{string, int}> Packed network address and prefix length of each trusted proxy. */
    private array $trustedProxies;

    /**
     * @param list<string> $trustedProxies Addresses or CIDR ranges of the proxies in front of the gateway.
     *
     * @throws ValidationException When an entry is neither an IP address nor a CIDR range: the gateway
     *                             refuses to assemble rather than trust a list it cannot read.
     */
    public function __construct(array $trustedProxies = [])
    {
        $networks = [];
        foreach ($trustedProxies as $entry) {
            $networks[] = Assert::parseCidr($entry);
        }

        $this->trustedProxies = $networks;
    }

    /** Whether the client's value of this header is dropped rather than forwarded. */
    public static function controls(string $header): bool
    {
        return in_array(mb_strtolower($header), self::CLIENT_CONTROLLED, true);
    }

    /** Writes the forwarding trail of `$original` on the upstream request. */
    public function apply(RequestInterface $upstreamRequest, ServerRequestInterface $original): RequestInterface
    {
        $peer = self::peer($original);
        $forwardedFor = $peer !== null && $this->trusted($peer) ? $original->getHeader('X-Forwarded-For') : [];
        if ($peer !== null) {
            $forwardedFor[] = $peer;
        }

        if ($forwardedFor !== []) {
            $upstreamRequest = $upstreamRequest->withHeader('X-Forwarded-For', implode(', ', $forwardedFor));
        }

        $scheme = $original->getUri()->getScheme();
        if ($scheme !== '') {
            $upstreamRequest = $upstreamRequest->withHeader('X-Forwarded-Proto', $scheme);
        }

        $host = $original->getUri()->getHost();
        if ($host !== '') {
            $upstreamRequest = $upstreamRequest->withHeader('X-Forwarded-Host', $host);
        }

        return $upstreamRequest;
    }

    /** The address of the peer this hop received the request from, when known. */
    private static function peer(ServerRequestInterface $request): ?string
    {
        // Narrowed inline rather than through an intermediate variable: the server
        // parameters are untyped, so binding the value first would add an untyped
        // local for no benefit.
        $serverParams = $request->getServerParams();
        if (
            array_key_exists('REMOTE_ADDR', $serverParams)
            && is_string($serverParams['REMOTE_ADDR'])
            && $serverParams['REMOTE_ADDR'] !== ''
        ) {
            return $serverParams['REMOTE_ADDR'];
        }

        return null;
    }

    /** Whether `$address` is one of the trusted proxies; never for a value that is not an IP address. */
    private function trusted(string $address): bool
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP) === false ? false : inet_pton($address);
        if ($packed === false) {
            return false;
        }

        foreach ($this->trustedProxies as [$network, $prefix]) {
            if (Assert::packedInCidr($packed, $network, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
