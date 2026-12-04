<?php

declare(strict_types=1);

namespace AppTests\Shield;

use App\Shield\CachedEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\StreamFactory;

/**
 * La forme qu'une réponse prend dans le cache, et la seule vérification d'une
 * valeur relue : ce qui n'a pas la forme d'une entrée est un miss, et un en-tête
 * douteux est perdu plutôt que fabriqué.
 */
#[CoversClass(CachedEntry::class)]
final class CachedEntryTest extends TestCase
{
    #[Test]
    public function an_entry_survives_the_cache_round_trip(): void
    {
        $upstream = new ResponseFactory()
            ->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Multi', ['a', 'b']);

        $stored = CachedEntry::of($upstream, '{"id":42}')->toArray();
        $entry = CachedEntry::fromArray($stored);
        self::assertNotNull($entry);

        $replayed = $entry->toResponse(new ResponseFactory()->createResponse(), new StreamFactory());

        self::assertSame(200, $replayed->getStatusCode());
        self::assertSame('{"id":42}', (string) $replayed->getBody());
        self::assertSame(['application/json'], $replayed->getHeader('Content-Type'));
        self::assertSame(['a', 'b'], $replayed->getHeader('X-Multi'));
    }

    /**
     * @return iterable<string, array{array<string, int|string|array<string, list<string>>|null>}>
     */
    public static function malformedEntries(): iterable
    {
        yield 'vide' => [[]];
        yield 'statut en chaîne' => [['status' => '200', 'headers' => [], 'body' => '']];
        yield 'en-têtes absents' => [['status' => 200, 'body' => '']];
        yield 'en-têtes scalaires' => [['status' => 200, 'headers' => 'Content-Type: text/html', 'body' => '']];
        yield 'corps nul' => [['status' => 200, 'headers' => [], 'body' => null]];
    }

    /**
     * @param array<string, int|string|array<string, list<string>>|null> $stored
     */
    #[Test]
    #[DataProvider('malformedEntries')]
    public function a_value_without_the_shape_of_an_entry_is_refused(array $stored): void
    {
        self::assertNull(CachedEntry::fromArray($stored));
    }

    #[Test]
    public function doubtful_header_values_are_dropped_never_cast(): void
    {
        $entry = CachedEntry::fromArray([
            'status' => 200,
            'headers' => [
                'X-Kept' => ['oui', 42, null],
                'X-Scalar' => 'pas une liste',
                'X-Numbers' => [1, 2],
                'X-Nested' => [['a']],
            ],
            'body' => '',
        ]);
        self::assertNotNull($entry);

        $replayed = $entry->toResponse(new ResponseFactory()->createResponse(), new StreamFactory());

        self::assertSame(['oui'], $replayed->getHeader('X-Kept'));
        self::assertFalse($replayed->hasHeader('X-Scalar'));
        self::assertFalse($replayed->hasHeader('X-Numbers'));
        self::assertFalse($replayed->hasHeader('X-Nested'));
    }
}
