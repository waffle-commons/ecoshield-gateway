<?php

declare(strict_types=1);

namespace AppTests\Helper;

use Closure;
use PHPUnit\Framework\Assert;

/**
 * Les fichiers compose de la passerelle et sa CI, lus comme Compose les lit : les
 * étiquettes de fusion (`!reset`, `!override`) gardées dans la valeur lue. Partagé
 * par les tests du durcissement, de la publication et des images épinglées.
 */
final class ComposeFiles
{
    /** La racine de la passerelle. */
    public static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** La pile d'endurance, dont l'outil copie le fichier dans chaque run. */
    public static function soak(): string
    {
        return self::root() . '/bench/soak/docker-compose.soak.yml';
    }

    /**
     * Les fichiers compose de la racine, au moins un, et la pile d'endurance : un motif
     * qui ne désigne plus rien rendrait un test vide sans le dire.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        $files = glob(self::root() . '/docker-compose*.yml');
        Assert::assertIsArray($files);
        Assert::assertNotSame([], $files);

        return [...$files, self::soak()];
    }

    /**
     * Les services d'un fichier compose, les étiquettes de fusion de Compose
     * (`!reset`, `!override`) gardées dans la valeur lue.
     */
    public static function services(string $path): array
    {
        $tagged = static fn(string $tag): Closure => static fn(array|string $value): array => [$tag => $value];
        // Arguments positionnels : l'extension ne déclare pas ses valeurs par défaut,
        // un argument nommé ne peut donc pas sauter `pos` et `ndocs`.
        $documents = 0;
        $compose = yaml_parse_file($path, 0, $documents, [
            '!reset' => $tagged('!reset'),
            '!override' => $tagged('!override'),
        ]);
        Assert::assertSame(1, $documents);
        Assert::assertIsArray($compose);
        $services = $compose['services'] ?? null;
        Assert::assertIsArray($services);

        return $services;
    }

    /**
     * Le service `gateway` d'un fichier compose de la racine.
     *
     * @return array<array-key, bool|int|string|array<array-key, string|array<array-key, string|array<array-key, string>>>>
     */
    public static function gateway(string $file): array
    {
        $gateway = self::services(self::root() . '/' . $file)['gateway'] ?? null;
        Assert::assertIsArray($gateway);

        /** @var array<array-key, bool|int|string|array<array-key, string|array<array-key, string|array<array-key, string>>>> $gateway */
        return $gateway;
    }

    /**
     * Les images que la pile tire d'un registre, par emplacement : chaque service
     * des fichiers compose qui ne construit pas la sienne, et chaque service des
     * jobs de la CI, qui lance le Redis de la pile pour ses tests. Une entrée de la
     * CI sans image lisible vaut null, pour que le test l'attrape.
     *
     * @return array<string, ?string>
     */
    public static function pulledImages(): array
    {
        $images = [];
        foreach (self::all() as $file) {
            foreach (array_filter(self::services($file), is_array(...)) as $name => $service) {
                // Une image construite ici (`build`), chargée d'avance (`pull_policy: never`) ou
                // retirée (`!reset`) ne se tire pas.
                if (
                    array_key_exists('build', $service)
                    || ($service['pull_policy'] ?? null) === 'never'
                    || !is_string($service['image'] ?? null)
                ) {
                    continue;
                }

                $images[basename($file) . ' ' . $name] = $service['image'];
            }
        }

        $workflow = yaml_parse_file(self::root() . '/.github/workflows/main.yml');
        Assert::assertIsArray($workflow);
        $jobs = $workflow['jobs'] ?? null;
        Assert::assertIsArray($jobs);
        foreach ($jobs as $job => $definition) {
            Assert::assertIsArray($definition);
            $services = $definition['services'] ?? [];
            Assert::assertIsArray($services);
            foreach ($services as $name => $service) {
                Assert::assertIsArray($service);
                $image = $service['image'] ?? null;
                $images['main.yml ' . $job . ' ' . $name] = is_string($image) ? $image : null;
            }
        }

        return $images;
    }
}
