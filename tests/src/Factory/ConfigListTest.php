<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\ConfigList;
use AppTests\Helper\StubConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Une liste de la configuration ne rend que des chaînes utilisables, quelle que soit sa forme.
 */
#[CoversClass(ConfigList::class)]
final class ConfigListTest extends TestCase
{
    #[Test]
    public function a_yaml_list_keeps_its_strings_only(): void
    {
        $config = new StubConfig([], ['liste' => ['gateway', 42, 'localhost']]);

        self::assertSame(['gateway', 'localhost'], ConfigList::strings($config, 'liste'));
        self::assertSame([], ConfigList::strings($config, 'absente'));
    }

    #[Test]
    public function an_environment_variable_is_split_on_its_commas(): void
    {
        $config = new StubConfig(['liste' => ' cache, db.pool ,,', 'vide' => '']);

        self::assertSame(['cache', 'db.pool'], ConfigList::commaSeparated($config, 'liste'));
        self::assertSame([], ConfigList::commaSeparated($config, 'vide'));
        self::assertSame([], ConfigList::commaSeparated($config, 'absente'));
    }
}
