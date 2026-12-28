<?php

declare(strict_types=1);

namespace AppTests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Le Caddyfile de l'image borne la lecture de chaque requête : un client lent ne
 * garde pas un thread worker indéfiniment (Caddy n'a pas de délai de lecture du
 * corps par défaut), et un corps trop gros est refusé avant PHP. Il conduit aussi
 * l'arrêt : l'instance quitte le répartiteur avant que ses ports ne ferment.
 */
#[CoversNothing]
final class CaddyfileTest extends TestCase
{
    #[Test]
    public function the_server_bounds_header_and_body_reads(): void
    {
        self::assertMatchesRegularExpression(
            '/servers\s*\{\s*timeouts\s*\{[^}]*read_header\s+\{\$CADDY_READ_HEADER_TIMEOUT:10s\}'
            . '[^}]*read_body\s+\{\$CADDY_READ_BODY_TIMEOUT:30s\}/s',
            self::caddyfile(),
        );
    }

    #[Test]
    public function the_site_caps_the_request_body(): void
    {
        self::assertMatchesRegularExpression(
            '/request_body\s*\{\s*max_size\s+\{\$CADDY_MAX_BODY_SIZE:16MiB\}\s*\}/',
            self::caddyfile(),
        );
    }

    #[Test]
    public function a_stop_leaves_time_to_drain(): void
    {
        self::assertMatchesRegularExpression('/^\tshutdown_delay \{\$CADDY_SHUTDOWN_DELAY:0s\}$/m', self::caddyfile());
        self::assertMatchesRegularExpression('/^\tgrace_period \{\$CADDY_GRACE_PERIOD:25s\}$/m', self::caddyfile());
    }

    /** Pendant `shutdown_delay`, `/readyz` répond 503 sans PHP, avec le corps public de la sonde. */
    #[Test]
    public function readiness_turns_503_as_soon_as_the_stop_begins(): void
    {
        self::assertMatchesRegularExpression(
            '/@drainage\s*\{\s*path \/readyz\s+vars \{http\.shutting_down\} true\s*\}'
            . '\s*handle @drainage\s*\{[^}]*header Content-Type application\/json[^}]*header Cache-Control no-store'
            . '[^}]*respond `\{"status":"unavailable"\}` 503\s*\}/',
            self::caddyfile(),
        );
    }

    /** Une mesure active les métriques de Caddy et de FrankenPHP sans changer l'image. */
    #[Test]
    public function the_operator_can_add_global_caddy_options(): void
    {
        self::assertMatchesRegularExpression('/^\{\n[^{}]*\{\$CADDY_GLOBAL_OPTIONS\}$/m', self::caddyfile());
    }

    private static function caddyfile(): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/docker/frankenphp/Caddyfile');
        self::assertIsString($contents);

        return $contents;
    }
}
