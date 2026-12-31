<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use InvalidArgumentException;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Testing\Scenario\AggregateScenario;
use JoelButcher\Ledger\Tests\Contract\Fixtures\AssertingRoot;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

/**
 * Applications test their own aggregates with {@see AggregateScenario}, so a check
 * it stopped making would let their tests pass wrongly. Most tests here therefore
 * prove that a scenario *fails*: a wrong expectation as a PHPUnit failure, and a
 * malformed scenario as an `InvariantViolationException`.
 *
 * @see https://github.com/joelbutcher/ledger-php/issues/16
 */
#[CoversClass(AggregateScenario::class)]
final class AggregateScenarioChecksTest extends TestCase
{
    // --- given() and when() ------------------------------------------------

    #[Test]
    public function givenEventsAreReplayedInOrderAcrossCallsAndNeverReportedAsRecorded(): void
    {
        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->given(new AccountingPeriodClosed(self::february()))
            ->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::march()))
            ->then(new AccountingPeriodClosed(self::march()))
            ->andState(static fn(Ledger $ledger) => self::assertSame(3, $ledger->aggregateRootVersion()));

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->given(new AccountingPeriodClosed(self::february()))
            ->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()))
            ->thenFailsWith(InvariantViolationException::class, 'a close must move forward');
    }

    #[Test]
    public function aSecondInteractionStartsAgainFromTheGivenEvents(): void
    {
        self::scenario()
            ->when(static function (Ledger $ledger): void {
                $ledger->closePeriod(self::january());

                throw new LogicException('Refused too late.');
            })
            ->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()))
            ->then(new AccountingPeriodClosed(self::january()))
            ->andState(static fn(Ledger $ledger) => self::assertSame(1, $ledger->aggregateRootVersion()));
    }

    #[Test]
    public function anAssertionThatFailsInsideWhenIsNotTakenForARefusal(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Checked inside when().');

        self::scenario()->when(static fn() => self::fail('Checked inside when().'));
    }

    // --- whenCreating() ----------------------------------------------------

    #[Test]
    public function whenCreatingReportsWhatTheNewRootRecorded(): void
    {
        self::scenario()
            ->whenCreating(self::openWithJanuaryClosed(...))
            ->then(new AccountingPeriodClosed(self::january()))
            ->andState(static fn(Ledger $ledger) => self::assertSame(1, $ledger->aggregateRootVersion()))
            ->andReleased(static fn(array $events) => self::assertCount(1, $events));
    }

    #[Test]
    public function whenCreatingReplacesAnEarlierRefusal(): void
    {
        self::scenario()
            ->when(static fn() => throw new LogicException('Refused.'))
            ->whenCreating(self::openWithJanuaryClosed(...))
            ->then(new AccountingPeriodClosed(self::january()));
    }

    #[Test]
    public function whenCreatingRejectsGivenEvents(): void
    {
        $scenario = self::scenario()->given(new AccountingPeriodClosed(self::january()));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'A creating command has no prior stream, so given() cannot precede whenCreating(). '
            . 'Use when() to run a command against a root rebuilt from prior events.',
        );

        $scenario->whenCreating(self::openWithJanuaryClosed(...));
    }

    #[Test]
    public function anAssertionThatFailsInsideWhenCreatingIsNotTakenForARefusal(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Checked inside whenCreating().');

        self::scenario()->whenCreating(static fn() => self::fail('Checked inside whenCreating().'));
    }

    #[Test]
    public function aCreatingRefusalIsStillCheckedByClassAndMessage(): void
    {
        $scenario = self::scenario()
            ->whenCreating(static fn() => throw new LogicException('Cannot open.'))
            ->thenFailsWith(LogicException::class, 'Cannot open.');

        self::assertCheckFails('instance of class InvalidArgumentException', static fn() => $scenario->thenFailsWith(
            InvalidArgumentException::class,
        ));
        self::assertCheckFails('contains "Another guard."', static fn() => $scenario->thenFailsWith(
            LogicException::class,
            'Another guard.',
        ));
    }

    /**
     * The factory never returned the object, so nobody can say what it recorded. That
     * exemption must not outlive the creating command it is for, nor may the events of
     * an earlier interaction be blamed on it.
     */
    #[Test]
    public function onlyACreatingRefusalIsExemptFromTheRecordedNothingCheck(): void
    {
        $scenario = self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()))
            ->whenCreating(static fn() => throw new LogicException('Cannot open.'))
            ->thenFailsWith(LogicException::class, 'Cannot open.')
            ->when(static function (Ledger $ledger): void {
                $ledger->closePeriod(self::january());

                throw new LogicException('Refused too late.');
            });

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Expected the refusal to record nothing');

        $scenario->thenFailsWith(LogicException::class, 'Refused too late.');
    }

    // --- then() ------------------------------------------------------------

    #[Test]
    public function thenFailsUnlessExactlyTheExpectedEventsWereRecordedInOrder(): void
    {
        $january = new AccountingPeriodClosed(self::january());
        $february = new AccountingPeriodClosed(self::february());
        $scenario = self::scenario()
            ->when(static function (Ledger $ledger): void {
                $ledger->closePeriod(self::january());
                $ledger->closePeriod(self::february());
            })
            ->then($january, $february);

        $difference = 'Failed asserting that two arrays are equal.';

        self::assertCheckFails($difference, static fn() => $scenario->then());
        self::assertCheckFails($difference, static fn() => $scenario->then($january));
        self::assertCheckFails($difference, static fn() => $scenario->then($february, $january));
        self::assertCheckFails($difference, static fn() => $scenario->then($january, $january));
        self::assertCheckFails($difference, static fn() => $scenario->then($january, $february, $february));
    }

    #[Test]
    public function thenReportsARefusalInsteadOfADifferenceInEvents(): void
    {
        $scenario = self::scenario()->when(static fn() => throw new LogicException('Another guard.'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage(
            'Expected the interaction to record events, but it failed with LogicException: Another guard.',
        );

        $scenario->then();
    }

    #[Test]
    public function thenNeedsAnInteraction(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(self::noInteraction('then()'));

        self::scenario()->then();
    }

    // --- thenNothingHappened() ---------------------------------------------

    #[Test]
    public function thenNothingHappenedPassesWhenNothingWasRecorded(): void
    {
        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static fn(Ledger $ledger) => $ledger->aggregateRootVersion())
            ->thenNothingHappened()
            ->andState(static fn(Ledger $ledger) => self::assertSame(1, $ledger->aggregateRootVersion()));
    }

    #[Test]
    public function thenNothingHappenedFailsWhenAnEventWasRecorded(): void
    {
        $scenario = self::scenario()->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Expected the interaction to record no events.');

        $scenario->thenNothingHappened();
    }

    #[Test]
    public function thenNothingHappenedFailsWhenTheInteractionRefused(): void
    {
        $scenario = self::scenario()->when(static fn() => throw new LogicException('Another guard.'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('but it failed with LogicException: Another guard.');

        $scenario->thenNothingHappened();
    }

    #[Test]
    public function thenNothingHappenedNeedsAnInteraction(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(self::noInteraction('thenNothingHappened()'));

        self::scenario()->thenNothingHappened();
    }

    // --- thenFailsWith() ---------------------------------------------------

    #[Test]
    public function thenFailsWithMatchesASubclassAndPartOfTheMessage(): void
    {
        self::scenario()
            ->when(static fn() => throw new InvalidArgumentException('The period must be named.'))
            ->thenFailsWith(LogicException::class)
            ->thenFailsWith(InvalidArgumentException::class, 'must be named')
            ->andState(static fn(Ledger $ledger) => self::assertSame(0, $ledger->aggregateRootVersion()));
    }

    #[Test]
    public function thenFailsWithFailsWhenTheInteractionCompleted(): void
    {
        $scenario = self::scenario()->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Expected the interaction to fail with LogicException, but it completed.');

        $scenario->thenFailsWith(LogicException::class);
    }

    #[Test]
    public function thenFailsWithFailsOnADifferentExceptionClass(): void
    {
        $scenario = self::scenario()->when(static fn() => throw new LogicException('Another guard.'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('instance of class InvalidArgumentException');

        $scenario->thenFailsWith(InvalidArgumentException::class, 'Another guard.');
    }

    #[Test]
    public function thenFailsWithFailsOnADifferentMessage(): void
    {
        $scenario = self::scenario()->when(static fn() => throw new LogicException('Another guard.'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('contains "a close must move forward"');

        $scenario->thenFailsWith(LogicException::class, 'a close must move forward');
    }

    #[Test]
    public function thenFailsWithFailsWhenEventsWereRecordedBeforeTheRefusal(): void
    {
        $scenario = self::scenario()
            ->when(static function (Ledger $ledger): void {
                $ledger->closePeriod(self::january());

                throw new LogicException('Refused too late.');
            });

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage(
            'Expected the refusal to record nothing, but the root recorded before refusing. '
            . 'Guard first, record last — an event released alongside a refusal is a half-committed command.',
        );

        $scenario->thenFailsWith(LogicException::class, 'Refused too late.');
    }

    #[Test]
    public function thenFailsWithRejectsAnEmptyMessage(): void
    {
        $scenario = self::scenario()->when(static fn() => throw new LogicException('Another guard.'));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(self::emptyMessage());

        $scenario->thenFailsWith(LogicException::class, '');
    }

    #[Test]
    public function thenFailsWithNeedsAnInteraction(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(self::noInteraction('thenFailsWith()'));

        self::scenario()->thenFailsWith(LogicException::class);
    }

    // --- andState() and andReleased() --------------------------------------

    #[Test]
    public function andStateRunsItsAssertions(): void
    {
        $scenario = self::scenario()->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('State checked at version 1.');

        $scenario->andState(static fn(Ledger $ledger) => self::fail(
            "State checked at version {$ledger->aggregateRootVersion()}.",
        ));
    }

    #[Test]
    public function andStateNeedsAnInteraction(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('An interaction must run before its state can be asserted — call when() first.');

        self::scenario()->andState(self::neverCalled(...));
    }

    /**
     * The root of an earlier interaction must not stand in for the one never returned.
     */
    #[Test]
    public function andStateHasNoRootAfterACreatingRefusal(): void
    {
        $scenario = self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()))
            ->whenCreating(static fn() => throw new LogicException('Cannot open.'));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'The creating command refused, so it returned no root to assert state on. A static factory '
            . 'that throws never hands back its instance.',
        );

        $scenario->andState(self::neverCalled(...));
    }

    #[Test]
    public function andReleasedRunsItsAssertionsOnTheRecordedEvents(): void
    {
        $scenario = self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()))
            ->andReleased(static fn(array $events) => self::assertEquals(
                [new AccountingPeriodClosed(self::january())],
                $events,
            ));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Released events checked.');

        $scenario->andReleased(static fn() => self::fail('Released events checked.'));
    }

    #[Test]
    public function andReleasedNeedsAnInteraction(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'An interaction must run before its released events can be asserted — call when() first.',
        );

        self::scenario()->andReleased(self::neverCalled(...));
    }

    #[Test]
    public function andReleasedHasNoEventsToReachAfterACreatingRefusal(): void
    {
        $scenario = self::scenario()->whenCreating(static fn() => throw new LogicException('Cannot open.'));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'The creating command refused, so its released events are unreachable — the instance died '
            . 'inside the factory. Assert the refusal with thenFailsWith() instead.',
        );

        $scenario->andReleased(self::neverCalled(...));
    }

    // --- thenState() -------------------------------------------------------

    #[Test]
    public function thenStateRunsItsAssertionsOnTheReplayedRoot(): void
    {
        $scenario = self::scenario()
            ->given(new AccountingPeriodClosed(self::january()), new AccountingPeriodClosed(self::february()));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('State checked at version 2 of books-1.');

        $scenario->thenState(static fn(Ledger $ledger) => self::fail(
            "State checked at version {$ledger->aggregateRootVersion()} of {$ledger->aggregateRootId()->toString()}.",
        ));
    }

    #[Test]
    public function thenStateLeavesNoTraceOnALaterInteraction(): void
    {
        self::scenario()
            ->thenState(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()))
            ->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()))
            ->then(new AccountingPeriodClosed(self::january()));
    }

    #[Test]
    public function thenStateCannotFollowAnInteraction(): void
    {
        $scenario = self::scenario()->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'thenState() asserts the state given() rebuilds, before any interaction. '
            . 'Use andState() to assert the state an interaction left behind.',
        );

        $scenario->thenState(self::neverCalled(...));
    }

    // --- thenReplayFailsWith() ---------------------------------------------

    #[Test]
    public function thenReplayFailsWithChecksTheClassAndTheMessage(): void
    {
        $scenario = self::scenario()
            ->given(
                new AccountOpened(new AccountReference(AccountType::Asset, 'cash')),
                new AccountOpened(new AccountReference(AccountType::Income, 'cash')),
            )
            ->thenReplayFailsWith(InvariantViolationException::class)
            ->thenReplayFailsWith(InvariantViolationException::class, 'opened with conflicting types');

        self::assertCheckFails('instance of class InvalidArgumentException', static fn() => $scenario->thenReplayFailsWith(
            InvalidArgumentException::class,
        ));
        self::assertCheckFails('contains "Another guard."', static fn() => $scenario->thenReplayFailsWith(
            InvariantViolationException::class,
            'Another guard.',
        ));
    }

    #[Test]
    public function thenReplayFailsWithFailsWhenTheEventsReplayCleanly(): void
    {
        $scenario = self::scenario()->given(new AccountingPeriodClosed(self::january()));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage(
            'Expected replaying the given events to fail with LogicException, but the stream replayed cleanly.',
        );

        $scenario->thenReplayFailsWith(LogicException::class);
    }

    #[Test]
    public function anAssertionThatFailsDuringReplayIsNotTakenForARefusal(): void
    {
        $scenario = AggregateScenario::for(AssertingRoot::class, LedgerId::fromString('books-1'))->given(
            new AccountOpened(Books::cash()),
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Replayed cash.');

        $scenario->thenReplayFailsWith(AssertionFailedError::class);
    }

    #[Test]
    public function thenReplayFailsWithRejectsAnEmptyMessage(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(self::emptyMessage());

        self::scenario()->thenReplayFailsWith(LogicException::class, '');
    }

    #[Test]
    public function thenReplayFailsWithCannotFollowAnInteraction(): void
    {
        $scenario = self::scenario()->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'thenReplayFailsWith() asserts that given() cannot be replayed, so no interaction can have run. '
            . 'A stream that refuses replay never produces a root to run one against.',
        );

        $scenario->thenReplayFailsWith(LogicException::class);
    }

    // --- Helpers -----------------------------------------------------------

    /**
     * For a test that checks several failures of one scenario. `expectException()`
     * ends the test at the first.
     *
     * @param callable(): mixed $check
     */
    private static function assertCheckFails(string $message, callable $check): void
    {
        $failure = null;

        try {
            $check();
        } catch (AssertionFailedError $caught) {
            $failure = $caught;
        }

        self::assertNotNull($failure, 'The check passed.');
        self::assertStringContainsString($message, $failure->getMessage());
    }

    /**
     * @return AggregateScenario<Ledger>
     */
    private static function scenario(): AggregateScenario
    {
        return AggregateScenario::for(Ledger::class, LedgerId::fromString('books-1'));
    }

    private static function openWithJanuaryClosed(): Ledger
    {
        $ledger = Ledger::open(LedgerId::fromString('books-1'));
        $ledger->closePeriod(self::january());

        return $ledger;
    }

    private static function neverCalled(): void
    {
        self::fail('There is nothing to assert on, so the callback must not run.');
    }

    private static function noInteraction(string $assertion): string
    {
        return (
            $assertion
            . ' asserts what an interaction left behind, but no interaction ran — call when() or '
            . 'whenCreating() first. Use thenState() to assert how given() folds with no interaction at all.'
        );
    }

    private static function emptyMessage(): string
    {
        return (
            'An expected refusal message must not be empty: every message contains the empty string, '
            . 'so the assertion would pass vacuously. Pass null to assert the type alone.'
        );
    }

    private static function january(): AccountingPeriod
    {
        return new AccountingPeriod('2026-01', Instant::of(Books::AT));
    }

    private static function february(): AccountingPeriod
    {
        return new AccountingPeriod('2026-02', Instant::of(Books::AT + 1));
    }

    private static function march(): AccountingPeriod
    {
        return new AccountingPeriod('2026-03', Instant::of(Books::AT + 2));
    }
}
