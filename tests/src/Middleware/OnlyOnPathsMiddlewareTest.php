<?php

declare(strict_types=1);

namespace AppTests\Middleware;

use App\Middleware\OnlyOnPathsMiddleware;
use AppTests\Helper\ReachedHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;

/**
 * Un middleware réservé à quelques chemins, comparés exactement : le reste du trafic
 * ne le traverse pas.
 */
#[CoversClass(OnlyOnPathsMiddleware::class)]
final class OnlyOnPathsMiddlewareTest extends TestCase
{
    #[Test]
    public function a_listed_path_goes_through_the_wrapped_middleware(): void
    {
        $next = new ReachedHandler();

        self::assertSame(418, self::middleware()->process(self::request('/readyz'), $next)->getStatusCode());
        self::assertSame(0, $next->calls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherPaths(): iterable
    {
        yield 'un autre chemin' => ['/catalogue'];
        yield 'un préfixe commun' => ['/readyz/details'];
        yield 'une autre casse' => ['/READYZ'];
    }

    #[Test]
    #[DataProvider('otherPaths')]
    public function any_other_path_skips_it(string $path): void
    {
        self::assertSame(204, self::middleware()->process(self::request($path), new ReachedHandler())->getStatusCode());
    }

    private static function middleware(): OnlyOnPathsMiddleware
    {
        return new OnlyOnPathsMiddleware(['/readyz'], new class implements MiddlewareInterface {
            #[\Override]
            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                return new ResponseFactory()->createResponse(418);
            }
        });
    }

    private static function request(string $path): ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest('GET', 'http://localhost' . $path);
    }
}
