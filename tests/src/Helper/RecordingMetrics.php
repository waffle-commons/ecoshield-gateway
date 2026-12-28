<?php

declare(strict_types=1);

namespace AppTests\Helper;

use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;

/**
 * Registre de métriques qui garde ce qu'il reçoit : un test voit ce qu'une pièce
 * compte, sans mémoire partagée ni mock PHPUnit.
 */
final class RecordingMetrics implements MetricsRegistryInterface
{
    /** @var list<array{string, array<string, string>}> Chaque incrément : le nom et ses étiquettes. */
    public private(set) array $increments = [];

    #[\Override]
    public function increment(string $name, float $value = 1.0, array $labels = []): void
    {
        $this->increments[] = [$name, $labels];
    }

    #[\Override]
    public function observe(string $name, float $value, array $labels = []): void {}

    #[\Override]
    public function gauge(string $name, float $value, array $labels = []): void {}

    /**
     * Les étiquettes de chaque incrément d'un compteur, dans l'ordre.
     *
     * @return list<array<string, string>>
     */
    public function labelsOf(string $name): array
    {
        $labels = [];
        foreach ($this->increments as [$counter, $given]) {
            if ($counter !== $name) {
                continue;
            }

            $labels[] = $given;
        }

        return $labels;
    }
}
