<?php

declare(strict_types=1);

namespace AppTests\Shield;

use App\Shield\CachedEntry;
use App\Shield\CacheKey;
use App\Shield\CachePolicy;
use App\Shield\CacheVerdict;
use App\Shield\ResponseCache;
use AppTests\Helper\RecordingMetrics;
use AppTests\Helper\WarningRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Cache\Factory\CacheFactory;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;

/**
 * Le Shield est jugé sur ce qu'il REFUSE de mettre en cache : un cache de
 * passerelle trop permissif ne dégrade pas les performances, il fait fuiter des
 * réponses privées d'un client vers un autre.
 */
#[CoversClass(ResponseCache::class)]
#[CoversClass(CachePolicy::class)]
#[CoversClass(CacheKey::class)]
#[CoversClass(CachedEntry::class)]
#[CoversClass(CacheVerdict::class)]
final class ResponseCacheTest extends TestCase
{
    private function shield(int $maxBodyBytes = 262_144): ResponseCache
    {
        return new ResponseCache(
            cache: new ArrayCache(),
            streams: new StreamFactory(),
            ttlSeconds: 30,
            maxBodyBytes: $maxBodyBytes,
        );
    }

    private function request(
        string $method = 'GET',
        string $uri = 'http://gw.local/catalogue',
    ): \Psr\Http\Message\ServerRequestInterface {
        return new ServerRequestFactory()->createServerRequest($method, $uri);
    }

    private function response(int $status = 200, string $body = '{"ok":true}'): ResponseInterface
    {
        return new ResponseFactory()
            ->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream($body));
    }

    #[Test]
    public function a_stored_response_is_replayed_body_and_headers_intact(): void
    {
        $shield = $this->shield();
        $request = $this->request();

        $stored = $shield->store($request, $this->response());
        self::assertSame('MISS', $stored->getHeaderLine('X-EcoShield-Cache'));
        // Le corps doit rester lisible APRÈS mise en cache : le consommer pour
        // l'enregistrer sans le reconstruire émettrait une réponse vide.
        self::assertSame('{"ok":true}', (string) $stored->getBody());

        $hit = $shield->lookup($request, new ResponseFactory()->createResponse());
        self::assertNotNull($hit);
        self::assertSame(200, $hit->getStatusCode());
        self::assertSame('{"ok":true}', (string) $hit->getBody());
        self::assertSame('application/json', $hit->getHeaderLine('Content-Type'));
        self::assertSame('HIT', $hit->getHeaderLine('X-EcoShield-Cache'));
    }

    /** La part du trafic servie sans le monolithe se lit dans les métriques, verdict par verdict. */
    #[Test]
    public function each_answer_is_counted_under_its_verdict(): void
    {
        $metrics = new RecordingMetrics();
        $shield = new ResponseCache(
            cache: new ArrayCache(),
            streams: new StreamFactory(),
            maxBodyBytes: 16,
            metrics: $metrics,
        );
        $template = new ResponseFactory()->createResponse();

        // Un échec de lecture ne compte rien : la réponse qui suit porte le verdict.
        self::assertNull($shield->lookup($this->request(), $template));
        $shield->store($this->request(), $this->response())->getStatusCode();
        self::assertNotNull($shield->lookup($this->request(), $template));
        $shield->store($this->request('POST'), $this->response())->getStatusCode();
        $shield
            ->store($this->request(uri: 'http://gw.local/long'), $this->response(body: str_repeat('x', 17)))
            ->getStatusCode();

        self::assertSame(
            [['verdict' => 'MISS'], ['verdict' => 'HIT'], ['verdict' => 'BYPASS'], ['verdict' => 'STREAM']],
            $metrics->labelsOf(ResponseCache::RESPONSES_METRIC),
        );
    }

    #[Test]
    public function a_cold_cache_reports_no_hit(): void
    {
        self::assertNull($this->shield()->lookup($this->request(), new ResponseFactory()->createResponse()));
    }

    #[Test]
    public function an_unreachable_cache_backend_is_a_bypass_never_an_error(): void
    {
        // Le vrai adaptateur Redis, sur un port où rien n'écoute : la panne est
        // celle de la production, pas une imitation. Le Shield est une
        // optimisation — sans son stockage, la réponse passe, et le journal le dit.
        $logger = new WarningRecorder();
        $shield = new ResponseCache(
            cache: new CacheFactory()->create('redis', ['dsn' => 'redis://127.0.0.1:1', 'prefix' => 'ecoshield:']),
            streams: new StreamFactory(),
            logger: $logger,
        );

        self::assertNull($shield->lookup($this->request(), new ResponseFactory()->createResponse()));

        $passed = $shield->store($this->request(), $this->response());
        self::assertSame(200, $passed->getStatusCode());
        self::assertSame('BYPASS', $passed->getHeaderLine('X-EcoShield-Cache'));
        // Le corps a été lu pour la mise en cache : il doit rester entier malgré l'échec.
        self::assertSame('{"ok":true}', (string) $passed->getBody());
        self::assertCount(2, $logger->warnings);
    }

    #[Test]
    public function only_get_and_head_are_shared(): void
    {
        $shield = $this->shield();

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $request = $this->request($method);
            self::assertSame('BYPASS', $shield->store($request, $this->response())->getHeaderLine('X-EcoShield-Cache'));
            self::assertNull($shield->lookup($request, new ResponseFactory()->createResponse()));
        }
    }

    #[Test]
    public function a_request_carrying_credentials_is_never_shared(): void
    {
        $shield = $this->shield();

        foreach (['Authorization' => 'Bearer x', 'Cookie' => 'sid=abc'] as $header => $value) {
            $request = $this->request()->withHeader($header, $value);

            // Ni stockée…
            self::assertSame('BYPASS', $shield->store($request, $this->response())->getHeaderLine('X-EcoShield-Cache'));
            // …ni servie depuis une entrée déposée par une requête anonyme.
            self::assertSame(
                'MISS',
                $shield
                    ->store($this->request(), $this->response(body: '{"anonyme":true}'))
                    ->getHeaderLine('X-EcoShield-Cache'),
            );
            self::assertNull($shield->lookup($request, new ResponseFactory()->createResponse()));
        }
    }

    /**
     * Au-delà d'`Authorization` et de `Cookie` : tout en-tête dont le nom désigne un secret.
     *
     * @return iterable<string, array{string}>
     */
    public static function credentialHeaders(): iterable
    {
        yield 'X-Api-Key' => ['X-Api-Key'];
        yield 'Apikey' => ['Apikey'];
        yield 'X-Auth-Token' => ['X-Auth-Token'];
        yield 'Proxy-Authorization' => ['Proxy-Authorization'];
        yield 'X-Session-Id' => ['X-Session-Id'];
        yield 'X-Amz-Security-Token' => ['X-Amz-Security-Token'];
        yield 'X-Hub-Signature' => ['X-Hub-Signature'];
    }

    #[Test]
    #[DataProvider('credentialHeaders')]
    public function a_request_carrying_a_credential_like_header_is_never_shared(string $header): void
    {
        $shield = $this->shield();
        self::assertSame(
            'MISS',
            $shield
                ->store($this->request(), $this->response(body: '{"anonyme":true}'))
                ->getHeaderLine('X-EcoShield-Cache'),
        );

        $request = $this->request()->withHeader($header, 'secret');

        self::assertNull($shield->lookup($request, new ResponseFactory()->createResponse()));
        self::assertSame('BYPASS', $shield->store($request, $this->response())->getHeaderLine('X-EcoShield-Cache'));
    }

    #[Test]
    public function a_response_that_varies_outside_the_key_is_not_stored(): void
    {
        $shield = $this->shield();

        foreach (['User-Agent', '*', 'Accept, X-Tenant'] as $vary) {
            $stored = $shield->store($this->request(), $this->response()->withHeader('Vary', $vary));

            self::assertSame('BYPASS', $stored->getHeaderLine('X-EcoShield-Cache'), $vary);
            self::assertNull($shield->lookup($this->request(), new ResponseFactory()->createResponse()), $vary);
        }
    }

    #[Test]
    public function a_response_that_varies_on_a_keyed_header_is_stored_per_variant(): void
    {
        $shield = $this->shield();
        $french = $this->request()->withHeader('Accept-Language', 'fr');

        $stored = $shield->store($french, $this->response(body: '{"langue":"fr"}')->withHeader(
            'Vary',
            'Accept-Language, Accept-Encoding',
        ));
        self::assertSame('MISS', $stored->getHeaderLine('X-EcoShield-Cache'));

        $hit = $shield->lookup($french, new ResponseFactory()->createResponse());
        self::assertNotNull($hit);
        self::assertSame('{"langue":"fr"}', (string) $hit->getBody());

        // Une autre langue, ou aucune : une autre entrée.
        $english = $this->request()->withHeader('Accept-Language', 'en');
        self::assertNull($shield->lookup($english, new ResponseFactory()->createResponse()));
        self::assertNull($shield->lookup($this->request(), new ResponseFactory()->createResponse()));
    }

    /**
     * Le proxy transmet l'hôte et le schéma du client (`X-Forwarded-Host`,
     * `X-Forwarded-Proto`), dont l'amont peut tirer ses liens : deux hôtes, ou
     * deux schémas, ne partagent jamais une entrée.
     */
    #[Test]
    public function two_hosts_or_two_schemes_never_share_an_entry(): void
    {
        $shield = $this->shield();
        self::assertSame(
            'MISS',
            $shield
                ->store($this->request(uri: 'http://gw.local/catalogue'), $this->response(body: '{"lien":"gw.local"}'))
                ->getHeaderLine('X-EcoShield-Cache'),
        );

        $template = new ResponseFactory()->createResponse();
        self::assertNull($shield->lookup($this->request(uri: 'http://autre.local/catalogue'), $template));
        self::assertNull($shield->lookup($this->request(uri: 'https://gw.local/catalogue'), $template));
        self::assertNull($shield->lookup($this->request(uri: 'http://gw.local:8099/catalogue'), $template));
        self::assertNotNull($shield->lookup($this->request(uri: 'http://gw.local/catalogue'), $template));
    }

    /**
     * Les composants de la clé sont délimités sans ambiguïté : une valeur
     * d'en-tête qui contient un séparateur ne reproduit pas la clé d'une autre
     * combinaison d'en-têtes.
     */
    #[Test]
    public function a_header_value_cannot_forge_another_variant_s_key(): void
    {
        $shield = $this->shield();
        // Joints par un simple séparateur, (`a|b`, `c`) et (`a`, `b|c`) donneraient la même clé.
        $victim = $this->request()->withHeader('Accept', 'a|b')->withHeader('Accept-Encoding', 'c');
        self::assertSame(
            'MISS',
            $shield
                ->store($victim, $this->response(body: '{"variante":1}')->withHeader('Vary', 'Accept, Accept-Encoding'))
                ->getHeaderLine('X-EcoShield-Cache'),
        );
        self::assertNotNull($shield->lookup($victim, new ResponseFactory()->createResponse()));

        $forged = $this->request()->withHeader('Accept', 'a')->withHeader('Accept-Encoding', 'b|c');
        self::assertNull($shield->lookup($forged, new ResponseFactory()->createResponse()));
    }

    #[Test]
    public function only_a_plain_200_is_stored(): void
    {
        $shield = $this->shield();

        foreach ([201, 204, 301, 404, 500] as $status) {
            $request = $this->request(uri: 'http://gw.local/s' . $status);
            self::assertSame(
                'BYPASS',
                $shield->store($request, $this->response($status))->getHeaderLine('X-EcoShield-Cache'),
            );
            self::assertNull($shield->lookup($request, new ResponseFactory()->createResponse()));
        }
    }

    #[Test]
    public function an_upstream_that_says_do_not_store_is_obeyed(): void
    {
        $shield = $this->shield();

        $cases = [
            'set-cookie' => $this->response()->withHeader('Set-Cookie', 'sid=abc'),
            'no-store' => $this->response()->withHeader('Cache-Control', 'no-store'),
            'private' => $this->response()->withHeader('Cache-Control', 'private, max-age=60'),
        ];

        foreach ($cases as $label => $response) {
            $request = $this->request(uri: 'http://gw.local/' . $label);
            self::assertSame('BYPASS', $shield->store($request, $response)->getHeaderLine('X-EcoShield-Cache'));
            self::assertNull($shield->lookup($request, new ResponseFactory()->createResponse()));
        }
    }

    #[Test]
    public function a_body_over_the_cap_streams_through_uncached(): void
    {
        // Le plafond est ce qui réconcilie le cache avec la mémoire constante :
        // au-delà, on refuse de matérialiser le corps plutôt que de gagner un hit.
        $shield = $this->shield(maxBodyBytes: 16);

        $request = $this->request();
        $stored = $shield->store($request, $this->response(body: str_repeat('a', 64)));

        self::assertSame('STREAM', $stored->getHeaderLine('X-EcoShield-Cache'));
        self::assertSame(str_repeat('a', 64), (string) $stored->getBody());
        self::assertNull($shield->lookup($request, new ResponseFactory()->createResponse()));
    }

    #[Test]
    public function distinct_targets_never_share_an_entry(): void
    {
        $shield = $this->shield();

        self::assertSame(
            'MISS',
            $shield
                ->store($this->request(uri: 'http://gw.local/a'), $this->response(body: '"a"'))
                ->getHeaderLine('X-EcoShield-Cache'),
        );
        self::assertSame(
            'MISS',
            $shield
                ->store($this->request(uri: 'http://gw.local/b'), $this->response(body: '"b"'))
                ->getHeaderLine('X-EcoShield-Cache'),
        );

        $a = $shield->lookup($this->request(uri: 'http://gw.local/a'), new ResponseFactory()->createResponse());
        $b = $shield->lookup($this->request(uri: 'http://gw.local/b'), new ResponseFactory()->createResponse());

        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertSame('"a"', (string) $a->getBody());
        self::assertSame('"b"', (string) $b->getBody());
    }

    #[Test]
    public function the_query_string_is_part_of_the_identity(): void
    {
        $shield = $this->shield();
        self::assertSame(
            'MISS',
            $shield
                ->store($this->request(uri: 'http://gw.local/list?page=1'), $this->response(body: '"p1"'))
                ->getHeaderLine('X-EcoShield-Cache'),
        );

        self::assertNull($shield->lookup(
            $this->request(uri: 'http://gw.local/list?page=2'),
            new ResponseFactory()->createResponse(),
        ));
    }

    #[Test]
    public function the_cache_key_stays_within_the_psr16_limit(): void
    {
        // PSR-16 plafonne les clés à 64 caractères et le framework applique la
        // limite : un sha256 complet plus un préfixe la dépassait, et toute
        // requête proxyfiée finissait en 500.
        $shield = $this->shield();
        $longPath = 'http://gw.local/' . str_repeat('segment/', 40);

        $stored = $shield->store($this->request(uri: $longPath), $this->response());

        self::assertSame('MISS', $stored->getHeaderLine('X-EcoShield-Cache'));
        self::assertNotNull($shield->lookup($this->request(uri: $longPath), new ResponseFactory()->createResponse()));
    }
}
