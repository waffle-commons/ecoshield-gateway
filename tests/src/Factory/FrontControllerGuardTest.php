<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\TestEnvironmentServedException;
use App\Factory\FrontControllerGuard;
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
        $index = dirname(__DIR__, 3) . '/public/index.php';
        $environment = getenv();
        $environment[Constant::APP_ENV] = Constant::ENV_TEST;

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', $index],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        self::assertIsResource($process);
        $out = $pipes[1] ?? null;
        $err = $pipes[2] ?? null;
        self::assertIsResource($out);
        self::assertIsResource($err);
        $stdout = (string) stream_get_contents($out);
        $stderr = (string) stream_get_contents($err);
        fclose($out);
        fclose($err);
        $exitCode = proc_close($process);

        self::assertSame(255, $exitCode, $stdout . $stderr);
        self::assertStringContainsString(TestEnvironmentServedException::class, $stderr);
        self::assertSame('', $stdout);
    }
}
