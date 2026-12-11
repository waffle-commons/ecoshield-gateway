<?php

declare(strict_types=1);

namespace AppTests;

use AppTests\Helper\ComposeFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Une image tirée d'un registre l'est par digest, et une même image porte le même
 * digest partout : dans chaque fichier compose comme dans la CI, qui lance le
 * Redis de la pile pour ses tests. Une montée qui oublierait un fichier ferait
 * tourner deux images différentes sous le même nom.
 */
#[CoversNothing]
final class PinnedImagesTest extends TestCase
{
    /** Une image épinglée : `dépôt:étiquette@sha256:<64 hexadécimaux>`. */
    private const string PINNED = '/^([\w.\/-]+:[\w.-]+)@(sha256:[0-9a-f]{64})$/';

    #[Test]
    public function every_pulled_image_is_pinned_with_one_digest_everywhere(): void
    {
        $digests = [];
        foreach (ComposeFiles::pulledImages() as $where => $image) {
            self::assertIsString($image, $where);
            $parts = [];
            self::assertSame(1, preg_match(self::PINNED, $image, $parts), $where);
            $reference = $parts[1] ?? null;
            $digest = $parts[2] ?? null;
            self::assertIsString($reference, $where);
            self::assertIsString($digest, $where);
            $digests[$reference][$digest][] = $where;
        }

        foreach ($digests as $reference => $seen) {
            self::assertCount(1, $seen, $reference . ' : ' . implode(' ; ', array_keys($seen)));
        }

        // La pile, le laboratoire, le banc et la CI : sans eux, le test ne prouverait rien.
        self::assertArrayHasKey('redis:7-alpine', $digests);
        self::assertArrayHasKey('postgres:17-alpine', $digests);
    }
}
