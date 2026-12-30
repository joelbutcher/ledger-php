<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use JoelButcher\Ledger\Core\LedgerEventNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

/**
 * An event with no stored name can be recorded but not saved. PHPStan refuses to
 * record one ({@see LedgerEventNames::EVENTS}), and this fails for one that exists.
 *
 * @see https://github.com/joelbutcher/ledger-php/issues/4
 */
#[CoversNothing]
final class EveryEventHasAStoredNameTest extends TestCase
{
    #[Test]
    public function everyEventClassHasAStoredName(): void
    {
        $files = glob(__DIR__ . '/../../src/Core/Events/*.php');
        $classes = Vec\map(
            $files === false ? [] : $files,
            static fn(string $file): string => 'JoelButcher\\Ledger\\Core\\Events\\' . basename($file, '.php'),
        );

        self::assertEqualsCanonicalizing($classes, Vec\values(LedgerEventNames::EVENTS));
    }
}
