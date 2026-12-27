<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\TestEnvironmentServedException;
use App\Factory\FrontControllerGuard;
use AppTests\Helper\FrontController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Contracts\Constant\Constant;

/**
 * GW-06 : le contrôleur frontal refuse APP_ENV=test. Cet environnement est réservé
 * à la suite PHPUnit, qui assemble la passerelle en mémoire sans passer par
 * public/index.php ; servi, il compterait comme du développement (debug accepté,
 * liste d'hôtes de confiance vide acceptée).
 */
#[CoversClass(FrontControllerGuard::class)]
#[CoversClass(TestEnvironmentServedException::class)]
final class FrontControllerGuardTest extends TestCase
{
    #[Test]
    public function it_refuses_to_serve_the_test_environment(): void
    {
        $this->expectException(TestEnvironmentServedException::class);
        $this->expectExceptionMessage('APP_ENV=test');

        FrontControllerGuard::assertServable(Constant::ENV_TEST);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function servableEnvironments(): iterable
    {
        yield 'développement' => [Constant::ENV_DEV];
        yield 'production' => [Constant::ENV_PROD];
        yield 'le banc, traité comme la production' => ['bench'];
        yield 'une autre casse, traitée comme la production' => ['Test'];
    }

    #[Test]
    #[DataProvider('servableEnvironments')]
    public function it_serves_every_other_environment(string $env): void
    {
        FrontControllerGuard::assertServable($env);

        $this->addToAssertionCount(1);
    }

    /**
     * Le vrai contrôleur frontal, lancé dans un processus à part avec APP_ENV=test :
     * il s'arrête sur la garde, avant d'assembler la passerelle.
     */
    #[Test]
    public function the_front_controller_stops_on_the_test_environment(): void
    {
        $run = FrontController::run([Constant::APP_ENV => Constant::ENV_TEST]);

        self::assertSame(255, $run->exitCode, $run->stdout . $run->stderr);
        self::assertStringContainsString(TestEnvironmentServedException::class, $run->stderr);
        self::assertSame('', $run->stdout);
    }
}
