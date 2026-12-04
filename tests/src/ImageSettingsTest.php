<?php

declare(strict_types=1);

namespace AppTests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Le php.ini de l'image (`docker/frankenphp/conf.d/app.ini`) coupe ce que la
 * passerelle n'utilise pas et qu'un client pourrait lire : le suivi de
 * progression des envois et la pile d'appels jointe au message d'une erreur
 * fatale.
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
}
