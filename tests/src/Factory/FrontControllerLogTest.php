<?php

declare(strict_types=1);

namespace AppTests\Factory;

use AppTests\Helper\FrontController;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Contracts\Constant\Constant;

/**
 * Le contrôleur frontal donne au runtime un journal : une panne que le gestionnaire
 * d'erreurs ne voit pas y laisse sa seule trace.
 */
#[CoversNothing]
final class FrontControllerLogTest extends TestCase
{
    /**
     * Une méthode qui n'est pas un jeton HTTP est refusée avant le kernel. La passerelle démarre
     * sans Redis : rien de ce qu'elle assemble n'y lit quoi que ce soit.
     */
    #[Test]
    public function a_malformed_request_is_refused_and_leaves_a_notice(): void
    {
        $run = FrontController::run([
            Constant::APP_ENV => Constant::ENV_DEV,
            Constant::APP_DEBUG => 'false',
            'CACHE_ADAPTER' => 'redis',
            'REDIS_DSN' => 'redis://127.0.0.1:1',
            'REQUEST_METHOD' => 'BREW IT',
        ]);

        self::assertSame('Bad Request', $run->stdout, $run->stderr);
        self::assertStringContainsString('The request is malformed (400).', $run->stderr);
        self::assertStringContainsString('"channel":"core"', $run->stderr);
        self::assertStringNotContainsString('BREW IT', $run->stderr);
        self::assertSame(0, $run->exitCode);
    }
}
