<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Examples;

use JoelButcher\Ledger\Core\LedgerEventNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\Str;

/**
 * Pins `docs/reference/event-names.md` to the event names the ledger actually registers.
 *
 * Stored event names are permanent storage identifiers, and that page is where a consumer
 * looks them up. A page that lists a name the ledger does not register, misses one it does,
 * or pairs a name with the wrong class is worse than no page at all.
 *
 * The page documents the templates, with the literal placeholder `{prefix}`, so the test
 * builds the names under that placeholder's stand-in and writes the placeholder back.
 */
#[CoversNothing]
final class EventNameCatalogueTest extends TestCase
{
    private const string PAGE = 'docs/reference/event-names.md';

    /** A stored event name template: `{prefix}.ledger.{event}`. */
    private const string IDENTIFIER = '\{prefix\}\.ledger\.[a-z_]+';

    #[Test]
    public function thePageListsExactlyTheRegisteredEventNamesEachWithItsClass(): void
    {
        self::assertSame(self::registered(), self::documented());
    }

    #[Test]
    public function noNameIsDocumentedTwice(): void
    {
        $rows = CatalogueTable::rows(self::PAGE, self::IDENTIFIER);

        self::assertCount(4, $rows, 'Expected one row per ledger event in ' . self::PAGE . '.');
        self::assertCount(4, self::documented(), 'A name appears twice in ' . self::PAGE . '.');
    }

    /**
     * @return array<string, string> name template => short class name
     */
    private static function registered(): array
    {
        $byName = [];

        foreach (LedgerEventNames::under('prefix') as $class => $name) {
            $byName['{prefix}' . Str\strip_prefix($name, 'prefix')] = CatalogueTable::shortName($class);
        }

        return Dict\sort_by_key($byName);
    }

    /**
     * @return array<string, string> name template => short class name
     */
    private static function documented(): array
    {
        $byName = [];

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            $byName[$row['identifier']] = $row['class'];
        }

        return Dict\sort_by_key($byName);
    }
}
