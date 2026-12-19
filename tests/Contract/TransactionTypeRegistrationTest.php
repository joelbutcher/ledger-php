<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Tests\Contract\Fixtures\FixturePackage;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransfer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What registering a package promises, checked through the global registry
 * replay reads: every type a package declares is readable under its own name,
 * none of its retired names is, and registering at boot more than once is
 * harmless.
 */
#[CoversNothing]
final class TransactionTypeRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        FixturePackage::register();
    }

    /**
     * @return iterable<string, array{TransactionType}>
     */
    public static function packagedTypes(): iterable
    {
        foreach (new FixturePackage()->types() as $type) {
            yield $type->wireName() => [$type];
        }
    }

    #[Test]
    #[DataProvider('packagedTypes')]
    public function everyPackagedTypeReplaysAsItself(TransactionType $type): void
    {
        $registry = TransactionTypeRegistry::global();

        self::assertSame($type->wireName(), $registry->wireNameOf($type));
        self::assertInstanceOf($type::class, $registry->named($type->wireName()));
        self::assertSame(FixturePackage::NAME, $registry->ownerOf($type->wireName()));
    }

    #[Test]
    public function noPackagedTypeUsesTheApplicationPrefix(): void
    {
        foreach (new FixturePackage()->types() as $type) {
            self::assertStringStartsNotWith(TransactionTypeRegistry::APPLICATION_PREFIX, $type->wireName());
        }
    }

    #[Test]
    public function everyRetiredNameStaysUnreadable(): void
    {
        foreach (new FixturePackage()->retired() as $name) {
            self::assertSame(FixturePackage::NAME, TransactionTypeRegistry::global()->ownerOf($name));

            try {
                TransactionTypeRegistry::global()->named($name);
                self::fail("The retired name {$name} must not resolve.");
            } catch (UnsupportedTransactionType $refusal) {
                self::assertStringContainsString('is retired', $refusal->getMessage());
            }
        }
    }

    #[Test]
    public function aBootThatRunsTwiceIsHarmless(): void
    {
        FixturePackage::register();
        TransactionTypeRegistry::registerApplication(new MemoCodec(), new MemoTransfer());
        $once = TransactionTypeRegistry::global();

        FixturePackage::register();
        TransactionTypeRegistry::registerApplication(new MemoCodec(), new MemoTransfer());

        self::assertEquals($once, TransactionTypeRegistry::global());
    }
}
