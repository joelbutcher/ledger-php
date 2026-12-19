<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Examples;

use JoelButcher\Ledger\Core\LedgerIdentifierNames;
use JoelButcher\Ledger\Infra\LedgerAggregateRootNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\Str;

/**
 * Pins `docs/reference/class-names.md` to the id-type and aggregate-root names the ledger ships.
 *
 * Those names are permanent storage identifiers, and that page is where a consumer looks them up.
 */
#[CoversNothing]
final class ClassNameCatalogueTest extends TestCase
{
    private const string PAGE = 'docs/reference/class-names.md';

    /** A stored class name template: `{prefix}.{name}`. */
    private const string IDENTIFIER = '\{prefix\}\.[a-z_]+';

    #[Test]
    public function thePageListsExactlyTheShippedNamesEachWithItsClassAndKind(): void
    {
        self::assertSame(self::shipped(), self::documented());
    }

    #[Test]
    public function noNameIsDocumentedTwice(): void
    {
        $rows = CatalogueTable::rows(self::PAGE, self::IDENTIFIER);

        self::assertCount(2, $rows, 'Expected one row per id type and aggregate root in ' . self::PAGE . '.');
        self::assertCount(2, self::documented(), 'A name appears twice in ' . self::PAGE . '.');
    }

    /**
     * @return array<string, array{string, string}> name template => [short class name, kind]
     */
    private static function shipped(): array
    {
        $byName = [];

        foreach (LedgerIdentifierNames::under('prefix') as $class => $name) {
            $byName[self::template($name)] = [CatalogueTable::shortName($class), 'id type'];
        }

        foreach (LedgerAggregateRootNames::under('prefix') as $class => $name) {
            $byName[self::template($name)] = [CatalogueTable::shortName($class), 'aggregate root'];
        }

        return Dict\sort_by_key($byName);
    }

    /**
     * @return array<string, array{string, string}> name template => [short class name, kind]
     */
    private static function documented(): array
    {
        $byName = [];

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            $byName[$row['identifier']] = [$row['class'], CatalogueTable::remainingCells($row)[0] ?? ''];
        }

        return Dict\sort_by_key($byName);
    }

    private static function template(string $name): string
    {
        return '{prefix}' . Str\strip_prefix($name, 'prefix');
    }
}
