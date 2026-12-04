<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\TrustedHostFactory;
use AppTests\Helper\StubConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Pipeline\Exception\InvalidTrustedHostsException;

/**
 * Le contrôle d'hôte : une allow-list vide le désactive en développement, et
 * empêche la passerelle de démarrer en production.
 */
#[CoversClass(TrustedHostFactory::class)]
final class TrustedHostFactoryTest extends TestCase
{
    #[Test]
    public function an_empty_allow_list_is_refused_in_production(): void
    {
        $this->expectException(InvalidTrustedHostsException::class);

        TrustedHostFactory::middleware(new StubConfig(), production: true);
    }

    #[Test]
    public function an_empty_allow_list_disables_the_check_in_development_only(): void
    {
        $middleware = TrustedHostFactory::middleware(new StubConfig(), production: false);

        $response = $middleware->process(
            new ServerRequestFactory()->createServerRequest('GET', 'http://n-importe-quoi.example/'),
            new class implements RequestHandlerInterface {
                #[\Override]
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new ResponseFactory()->createResponse(204);
                }
            },
        );

        self::assertSame(204, $response->getStatusCode());
    }
}
