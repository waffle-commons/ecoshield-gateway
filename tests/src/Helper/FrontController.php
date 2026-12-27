<?php

declare(strict_types=1);

namespace AppTests\Helper;

/**
 * Le vrai `public/index.php`, lancé dans un processus à part. Sans FrankenPHP, il sert la
 * seule requête que décrivent ses variables CGI (`HTTP_HOST`, `REQUEST_METHOD`…), puis s'arrête.
 */
final readonly class FrontController
{
    private function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
    ) {}

    /**
     * @param array<string, string> $environment Variables ajoutées à celles du processus de test.
     */
    public static function run(array $environment): self
    {
        $pipes = [];
        $process = proc_open(
            [
                PHP_BINARY,
                '-d',
                'display_errors=stderr',
                '-d',
                'log_errors=0',
                dirname(__DIR__, 3) . '/public/index.php',
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [...getenv(), ...$environment],
        );
        $out = $pipes[1] ?? null;
        $err = $pipes[2] ?? null;
        if (!is_resource($process) || !is_resource($out) || !is_resource($err)) {
            throw new \RuntimeException('Le contrôleur frontal ne démarre pas.');
        }

        $stdout = (string) stream_get_contents($out);
        $stderr = (string) stream_get_contents($err);
        fclose($out);
        fclose($err);

        return new self(proc_close($process), $stdout, $stderr);
    }
}
