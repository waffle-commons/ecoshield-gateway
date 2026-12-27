<?php

declare(strict_types=1);

namespace AppTests\Helper;

use Psr\Log\NullLogger;

/**
 * PSR-3 logger that keeps the warnings, with the texts of their context, and drops
 * everything else — so a test sees that a degraded path said so, without a PHPUnit mock.
 */
final class WarningRecorder extends NullLogger
{
    /** @var list<string> */
    public private(set) array $warnings = [];

    /** @var list<array<string, string>> */
    public private(set) array $contexts = [];

    #[\Override]
    public function warning(string|\Stringable $message, array $context = []): void
    {
        $this->warnings[] = (string) $message;
        $texts = [];
        foreach ($context as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                continue;
            }

            $texts[$key] = $value;
        }

        $this->contexts[] = $texts;
    }
}
