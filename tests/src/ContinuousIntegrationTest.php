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
 * son image. Son jeton ne fait que lire le dépôt, et aucune extraction ne le
 * garde. Dependabot propose les montées de version des actions et des
 * dépendances Composer, jamais celles des images.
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

    /**
     * Le jeton du workflow ne fait que lire le dépôt, et aucun job ne l'élargit.
     * Aucune extraction ne le garde dans `.git/config`, où une étape suivante (un
     * plugin Composer, un test) pourrait le lire.
     */
    #[Test]
    public function the_workflow_token_only_reads_and_no_checkout_keeps_it(): void
    {
        $workflow = yaml_parse_file(dirname(__DIR__, 2) . '/.github/workflows/main.yml');
        self::assertIsArray($workflow);
        self::assertSame(['contents' => 'read'], $workflow['permissions'] ?? null);

        $jobs = $workflow['jobs'] ?? null;
        self::assertIsArray($jobs);

        $checkouts = 0;
        foreach ($jobs as $job => $definition) {
            self::assertIsArray($definition);
            self::assertArrayNotHasKey('permissions', $definition, (string) $job);

            $steps = $definition['steps'] ?? [];
            self::assertIsArray($steps);
            foreach ($steps as $step) {
                self::assertIsArray($step);
                $uses = $step['uses'] ?? null;
                if (!is_string($uses) || !str_starts_with($uses, 'actions/checkout@')) {
                    continue;
                }

                ++$checkouts;
                $with = $step['with'] ?? null;
                self::assertIsArray($with, (string) $job);
                self::assertFalse($with['persist-credentials'] ?? null, (string) $job);
            }
        }

        self::assertGreaterThan(0, $checkouts);
    }

    /**
     * Les images ne passent pas par Dependabot : épinglées par digest, elles
     * suivent celles du squelette du framework et se mettent à jour à la main,
     * dans tous les fichiers à la fois (CONTRIBUTING.md). Une demande de fusion
     * par fichier laisserait deux images différentes sous le même nom.
     */
    #[Test]
    public function dependabot_watches_the_actions_and_composer_never_the_images(): void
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

        self::assertNotContains('docker', $ecosystems);
        self::assertSame(['composer', 'github-actions'], $ecosystems);
    }
}
