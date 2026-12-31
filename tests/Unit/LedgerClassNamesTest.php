<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Core\LedgerEventNames;
use JoelButcher\Ledger\Core\LedgerIdentifierNames;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerAggregateRootNames;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(LedgerEventNames::class)]
#[CoversClass(LedgerIdentifierNames::class)]
#[CoversClass(LedgerAggregateRootNames::class)]
#[CoversClass(LedgerClassNames::class)]
final class LedgerClassNamesTest extends TestCase
{
    #[Test]
    public function eventNamesFollowTheTemplateUnderThePrefix(): void
    {
        self::assertSame(
            [
                TransactionRecorded::class => 'acme.ledger.transaction_recorded',
                AccountOpened::class => 'acme.ledger.account_opened',
                JournalEntryPosted::class => 'acme.ledger.journal_entry_posted',
                AccountingPeriodClosed::class => 'acme.ledger.accounting_period_closed',
            ],
            LedgerEventNames::under('acme'),
        );
    }

    #[Test]
    public function theIdNameFollowsTheTemplateUnderThePrefix(): void
    {
        self::assertSame([LedgerId::class => 'my_books.ledger_id'], LedgerIdentifierNames::under('my_books'));
    }

    #[Test]
    public function theAggregateRootNameFollowsTheTemplateUnderThePrefix(): void
    {
        self::assertSame([Ledger::class => 'acme.ledger'], LedgerAggregateRootNames::under('acme'));
    }

    #[Test]
    public function theClassNameMapMergesAllThreeInOrder(): void
    {
        self::assertSame(
            [
                TransactionRecorded::class => 'acme.ledger.transaction_recorded',
                AccountOpened::class => 'acme.ledger.account_opened',
                JournalEntryPosted::class => 'acme.ledger.journal_entry_posted',
                AccountingPeriodClosed::class => 'acme.ledger.accounting_period_closed',
                LedgerId::class => 'acme.ledger_id',
                Ledger::class => 'acme.ledger',
            ],
            LedgerClassNames::map('acme'),
        );
    }

    #[Test]
    public function theInflectorNamesEveryClassBothWays(): void
    {
        $inflector = LedgerClassNames::inflector('acme');

        self::assertInstanceOf(ExplicitlyMappedClassNameInflector::class, $inflector);
        self::assertSame('acme.ledger', $inflector->classNameToType(Ledger::class));
        self::assertSame(LedgerId::class, $inflector->typeToClassName('acme.ledger_id'));
        self::assertSame(AccountOpened::class, $inflector->typeToClassName('acme.ledger.account_opened'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedPrefixes(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Acme'];
        yield 'a leading underscore' => ['_acme'];
        yield 'a leading digit' => ['1acme'];
        yield 'a digit' => ['acme1'];
        yield 'a dot' => ['acme.books'];
        yield 'a hyphen' => ['acme-books'];
        yield 'a trailing newline' => ["acme\n"];
        yield 'a leading newline' => ["\nacme"];
    }

    #[Test]
    #[DataProvider('malformedPrefixes')]
    public function eventNamesRefuseAMalformedPrefix(string $prefix): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            "Stored name prefix \"{$prefix}\" must be lowercase letters and underscores, starting with a letter.",
        );

        LedgerEventNames::under($prefix);
    }

    #[Test]
    #[DataProvider('malformedPrefixes')]
    public function theIdNameRefusesAMalformedPrefix(string $prefix): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            "Stored name prefix \"{$prefix}\" must be lowercase letters and underscores, starting with a letter.",
        );

        LedgerIdentifierNames::under($prefix);
    }

    #[Test]
    #[DataProvider('malformedPrefixes')]
    public function theAggregateRootNameRefusesAMalformedPrefix(string $prefix): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            "Stored name prefix \"{$prefix}\" must be lowercase letters and underscores, starting with a letter.",
        );

        LedgerAggregateRootNames::under($prefix);
    }

    #[Test]
    public function aPrefixMayContainUnderscores(): void
    {
        self::assertSame(
            'my_books_.ledger.account_opened',
            LedgerEventNames::under('my_books_')[AccountOpened::class] ?? null,
        );
        self::assertSame([Ledger::class => 'my_books_.ledger'], LedgerAggregateRootNames::under('my_books_'));
    }

    #[Test]
    public function classesOfYourOwnAreNamedAlongside(): void
    {
        $inflector = LedgerClassNames::inflector('acme', [
            self::class => ['acme.order_shipped', 'acme.order_sent'],
            TestCase::class => 'acme.order_placed',
        ]);

        self::assertSame('acme.order_shipped', $inflector->classNameToType(self::class));
        self::assertSame(self::class, $inflector->typeToClassName('acme.order_sent'));
        self::assertSame(TestCase::class, $inflector->typeToClassName('acme.order_placed'));
        self::assertSame(AccountOpened::class, $inflector->typeToClassName('acme.ledger.account_opened'));
    }

    /**
     * EventSauce keeps the last class given to a name, so stored ledger events would
     * be read back as something else.
     */
    #[Test]
    public function aStoredNameCannotBeGivenToTwoClasses(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'The stored name "acme.ledger.account_opened" is given to both '
            . AccountOpened::class
            . ' and '
            . self::class
            . '.',
        );

        LedgerClassNames::inflector('acme', [self::class => ['acme.fine', 'acme.ledger.account_opened']]);
    }

    #[Test]
    public function twoClassesOfYourOwnCannotShareAName(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            '"acme.order_placed" is given to both ' . self::class . ' and ' . TestCase::class,
        );

        LedgerClassNames::inflector('acme', [
            self::class => 'acme.order_placed',
            TestCase::class => 'acme.order_placed',
        ]);
    }

    #[Test]
    public function aLedgerClassCannotBeRenamed(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(AccountOpened::class . ' already has a stored name, given by the ledger.');

        LedgerClassNames::inflector('acme', [AccountOpened::class => 'acme.account_opened']);
    }
}
