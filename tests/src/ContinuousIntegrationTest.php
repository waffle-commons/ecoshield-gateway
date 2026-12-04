<?php

declare(strict_types=1);

namespace AppTests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * La CI ne fait confiance à aucune étiquette mobile : chaque action est épinglée
 * sur un commit (40 caractères hexadécimaux, la version en commentaire), comme
 * dans les composants du framework, et le scanner de secrets sur le condensat de
 * son image. Dependabot propose les montées de version des actions et des
 * dépendances Composer.
 */
#[CoversNothing]
final class ContinuousIntegrationTest extends TestCase
{
    #[Test]
    public function every_action_is_pinned_to_a_commit(): void
    {
        $workflows = glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml');
        self::assertIsArray($workflows);
        self::assertNotSame([], $workflows);

        $actions = 0;
        foreach ($workflows as $workflow) {
            $lines = file($workflow, FILE_IGNORE_NEW_LINES);
            self::assertIsArray($lines);

            foreach ($lines as $number => $line) {
                if (!str_contains($line, 'uses:')) {
                    continue;
                }

                ++$actions;
                self::assertMatchesRegularExpression(
                    '/^\s*(?:- )?uses: [\w.-]+\/[\w.\/-]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/',
                    $line,
                    basename($workflow) . ':' . ($number + 1),
                );
            }
        }

        self::assertGreaterThan(0, $actions);
    }

    #[Test]
    public function the_secret_scanner_runs_a_pinned_image(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/main.yml');
        self::assertIsString($workflow);

        self::assertMatchesRegularExpression(
            '/uses: trufflesecurity\/trufflehog@[0-9a-f]{40} # v(\d+\.\d+\.\d+)\n(?:\s+.*\n)*?\s+version: \1@sha256:[0-9a-f]{64}\n/',
            $workflow,
        );
    }

    #[Test]
    public function dependabot_watches_the_actions_and_the_composer_dependencies(): void
    {
        $dependabot = yaml_parse_file(dirname(__DIR__, 2) . '/.github/dependabot.yml');
        self::assertIsArray($dependabot);
        $updates = $dependabot['updates'] ?? null;
        self::assertIsArray($updates);

        $ecosystems = [];
        foreach ($updates as $update) {
            self::assertIsArray($update);
            self::assertSame('/', $update['directory'] ?? null);
            $ecosystems[] = $update['package-ecosystem'] ?? null;
        }

        self::assertSame(['composer', 'github-actions'], $ecosystems);
    }
}
