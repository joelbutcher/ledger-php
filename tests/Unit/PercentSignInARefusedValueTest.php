<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use Closure;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Core\AccountCode;
use JoelButcher\Ledger\Core\Corrections;
use JoelButcher\Ledger\Core\LedgerPolicy;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

/**
 * The message given to `Psl\invariant()` is a format string. A value written into it,
 * and not passed as an argument, would have its own percent signs read as placeholders:
 * the refusal would name the wrong value, or fail with an `ArgumentCountError`.
 */
#[CoversNothing]
final class PercentSignInARefusedValueTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(): mixed, non-empty-string}>
     */
    public static function refusals(): iterable
    {
        yield 'an account code' => [
            static fn(): array => LedgerPolicy::accountsToOpen(self::entry('vat:20%d'), [
                'vat:20%d' => AccountType::Income,
            ]),
            'Account vat:20%d is already open as income and cannot be reclassified as asset.',
        ];
        yield 'a source reference' => [
            static fn() => LedgerPolicy::assertCanReverse(self::entry('cash'), 'another', new Corrections(), []),
            'The entry to reverse is not the one that event:sale:5%s posted: it moves other money, or reverses another '
                . 'entry. Pass the entry as it was posted.',
        ];
        yield 'an account role' => [
            static fn(): string => AccountCode::dimensioned('fee:2%s', 'acme'),
            'The account role "fee:2%s" cannot contain a colon: the first one in a code ends the role.',
        ];
        yield 'a provenance type' => [
            static fn(): Provenance => new Provenance('half_50%s', 'invoice-1'),
            'Provenance type "half_50%s" must be a lower_snake_case name.',
        ];
        yield 'a stored name prefix' => [
            static fn(): array => LedgerClassNames::map('acme%s'),
            'Stored name prefix "acme%s" must be lowercase letters and underscores, starting with a letter.',
        ];
    }

    /**
     * @param Closure(): mixed $refused
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('refusals')]
    public function theRefusalNamesTheValueAsItWasGiven(Closure $refused, string $message): void
    {
        $refusal = null;

        try {
            $refused();
        } catch (InvariantViolationException $exception) {
            $refusal = $exception->getMessage();
        }

        self::assertSame($message, $refusal);
    }

    /**
     * @param non-empty-string $code
     */
    private static function entry(string $code): JournalEntry
    {
        $amount = Money::of('10.00', 'GBP');

        return JournalEntry::of(JournalSource::fromEvent('sale:5%s'), Instant::of(1_767_571_200), new Vector([
            JournalLine::debit(new AccountReference(AccountType::Asset, $code), $amount),
            JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), $amount),
        ]));
    }
}
