<?php

declare(strict_types=1);

namespace AppTests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * La CI ne fait confiance à aucune étiquette mobile : chaque action est épinglée
 * sur un commit (40 caractères hexadécimaux, la version en commentaire), comme
 * dans les composants du framework, le scanner de secrets sur le condensat de
 * son image, Composer sur celui de son archive, et l'auditeur igor-php ne tourne
 * qu'une fois la sienne vérifiée. Son jeton ne fait que lire le dépôt, et aucune
 * extraction ne le garde. Dependabot propose les montées de version des actions
 * et des dépendances Composer, jamais celles des images.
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

    /** Chaque job prend le même Composer, celui de l'image, par version et par condensat. */
    #[Test]
    public function every_job_takes_the_pinned_composer_of_the_image(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/main.yml');
        $dockerfile = file_get_contents(dirname(__DIR__, 2) . '/docker/Dockerfile');
        self::assertIsString($workflow);
        self::assertIsString($dockerfile);

        $version = [];
        self::assertSame(1, preg_match("/^ARG COMPOSER_VERSION='(\d+\.\d+\.\d+)'$/m", $dockerfile, $version));
        $tools = [];
        self::assertGreaterThan(0, preg_match_all('/^\s+tools: (.+)$/m', $workflow, $tools));
        $pins = array_values(array_unique($tools[1] ?? []));

        self::assertCount(1, $pins);
        self::assertMatchesRegularExpression(
            '/^composer:' . preg_quote($version[1] ?? '', '/') . '@sha256:[0-9a-f]{64}$/',
            $pins[0] ?? '',
        );
    }

    /**
     * L'auditeur igor-php ne passe que par `scripts/igor-pinned.sh`, qui vérifie l'archive de
     * la version épinglée avant d'en lancer le binaire : `vendor/bin/igor-php` le télécharge et
     * le lance tel quel.
     */
    #[Test]
    public function the_igor_auditor_only_runs_through_the_script_that_checks_it(): void
    {
        $root = dirname(__DIR__, 2);
        $workflow = file_get_contents($root . '/.github/workflows/main.yml');
        $composer = file_get_contents($root . '/composer.json');
        self::assertIsString($workflow);
        self::assertIsString($composer);

        self::assertFileExists($root . '/scripts/igor-pinned.sh');
        self::assertStringContainsString("run: bash scripts/igor-pinned.sh .\n", $workflow);
        self::assertStringContainsString('"igor": "bash scripts/igor-pinned.sh ."', $composer);
        self::assertDoesNotMatchRegularExpression('/^[^#\n]*vendor\/bin\/igor-php/m', $workflow . $composer);
    }

    /**
     * Mago de même : ses quatre contrôles ne passent que par `scripts/mago-pinned.sh`, en CI comme
     * par Composer, car `vendor/bin/mago` télécharge son programme et le lance tel quel.
     */
    #[Test]
    public function mago_only_runs_through_the_script_that_checks_it(): void
    {
        $root = dirname(__DIR__, 2);
        $workflow = file_get_contents($root . '/.github/workflows/main.yml');
        $composer = file_get_contents($root . '/composer.json');
        self::assertIsString($workflow);
        self::assertIsString($composer);

        self::assertFileExists($root . '/scripts/mago-pinned.sh');
        self::assertSame(4, substr_count($workflow, 'run: bash scripts/mago-pinned.sh '));
        self::assertSame(4, substr_count($composer, '": "bash scripts/mago-pinned.sh '));
        self::assertDoesNotMatchRegularExpression('/^[^#\n]*vendor\/bin\/mago/m', $workflow . $composer);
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
