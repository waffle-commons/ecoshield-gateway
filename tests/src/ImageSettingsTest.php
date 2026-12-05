<?php

declare(strict_types=1);

namespace AppTests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Les réglages de l'image.
 *
 * Son php.ini (`docker/frankenphp/conf.d/app.ini`) coupe ce que la passerelle
 * n'utilise pas et qu'un client pourrait lire : le suivi de progression des
 * envois et la pile d'appels jointe au message d'une erreur fatale. Son Composer
 * est épinglé par version et par digest, le même que celui qui installe le
 * monolithe du banc.
 */
#[CoversNothing]
final class ImageSettingsTest extends TestCase
{
    #[Test]
    public function the_image_turns_off_upload_progress_and_fatal_error_backtraces(): void
    {
        $ini = file_get_contents(dirname(__DIR__, 2) . '/docker/frankenphp/conf.d/app.ini');
        self::assertIsString($ini);

        self::assertMatchesRegularExpression('/^session\.upload_progress\.enabled = 0$/m', $ini);
        self::assertMatchesRegularExpression('/^fatal_error_backtraces = 0$/m', $ini);
    }

    #[Test]
    public function php_knows_the_backtrace_directive(): void
    {
        // PHP ignore sans bruit une directive qu'il ne connaît pas : celle-ci
        // n'existe que depuis PHP 8.5.
        self::assertNotFalse(ini_get('fatal_error_backtraces'));
    }

    /**
     * L'image et l'installation du monolithe du banc (`bench/legacy-symfony/bootstrap.sh`)
     * prennent le même Composer : une montée de version qui n'en toucherait qu'un
     * laisserait deux installeurs différents dans le même dépôt.
     */
    #[Test]
    public function the_image_and_the_bench_bootstrap_pin_the_same_composer(): void
    {
        $dockerfile = file_get_contents(dirname(__DIR__, 2) . '/docker/Dockerfile');
        $bootstrap = file_get_contents(dirname(__DIR__, 2) . '/bench/legacy-symfony/bootstrap.sh');
        self::assertIsString($dockerfile);
        self::assertIsString($bootstrap);

        $version = self::capture("/^ARG COMPOSER_VERSION='(\d+\.\d+\.\d+)'$/m", $dockerfile);
        $digest = self::capture("/^ARG COMPOSER_DIGEST='(@sha256:[0-9a-f]{64})'$/m", $dockerfile);

        self::assertMatchesRegularExpression(
            '/^COMPOSER_IMAGE=\'composer:' . preg_quote($version . $digest, '/') . '\'$/m',
            $bootstrap,
        );
    }

    /** Le premier groupe d'un motif qui doit apparaître dans le texte. */
    private static function capture(string $pattern, string $subject): string
    {
        $matches = [];
        self::assertSame(1, preg_match($pattern, $subject, $matches), $pattern);
        $group = $matches[1] ?? null;
        self::assertIsString($group, $pattern);

        return $group;
    }
}
