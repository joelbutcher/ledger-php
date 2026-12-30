<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Testing\Storage;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\UnableToPersistMessages;
use Generator;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Infra\Ledger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the ledger needs from an event store, as tests to run against yours.
 *
 * Extend it, and build your message repository the way your application does, on the
 * database it uses:
 *
 * ```php
 * final class LedgerStoreTest extends MessageRepositoryTestCase
 * {
 *     protected function inflector(): ClassNameInflector
 *     {
 *         return LedgerClassNames::inflector('acme');
 *     }
 *
 *     protected function emptyRepository(): MessageRepository
 *     {
 *         // Empty the table, then return the repository your application uses.
 *     }
 * }
 * ```
 *
 * It can't see a store that encodes a payload badly, or a transaction your
 * application wraps around the save. The guide covers both.
 */
abstract class MessageRepositoryTestCase extends TestCase
{
    /** The message repository under test, holding no messages. Called once by each test. */
    abstract protected function emptyRepository(): MessageRepository;

    /** The inflector your message serializer was given. */
    abstract protected function inflector(): ClassNameInflector;

    /** The stream each test writes to. A UUID, for the stores that accept nothing else. */
    protected function ledgerId(): LedgerId
    {
        return LedgerId::fromString('0197a5b2-1c00-7000-8000-000000000001');
    }

    /** A stream next to {@see ledgerId()}, which must never be mixed up with it. */
    protected function otherLedgerId(): LedgerId
    {
        return LedgerId::fromString('0197a5b2-1c00-7000-8000-000000000002');
    }

    #[Test]
    final public function aStreamReadsBackOldestFirst(): void
    {
        $repository = $this->emptyRepository();
        $repository->persist($this->message(1), $this->message(2));
        $repository->persist($this->message(3));

        self::assertSame(
            [1, 2, 3],
            self::versionsIn($repository->retrieveAll($this->ledgerId())),
            'A ledger must be read back in version order, or it replays into different books.',
        );
        self::assertSame(
            [2, 3],
            self::versionsIn($repository->retrieveAllAfterVersion($this->ledgerId(), 1)),
            'Reading after a version must give every later message, in version order.',
        );
    }

    #[Test]
    final public function whatIsReadBackIsWhatWasWritten(): void
    {
        $repository = $this->emptyRepository();
        $repository->persist($this->message(1), $this->message(2));

        $events = [];

        foreach ($repository->retrieveAll($this->ledgerId()) as $message) {
            $events[] = $message->payload();
        }

        self::assertEquals(
            [self::event(1), self::event(2)],
            $events,
            'An event must read back as it was written. Check the serializer and its inflector.',
        );
    }

    #[Test]
    final public function readingAStreamReturnsItsLastVersion(): void
    {
        $repository = $this->emptyRepository();
        $repository->persist($this->message(1), $this->message(2));

        $messages = $repository->retrieveAll($this->ledgerId());
        self::versionsIn($messages);

        self::assertSame(
            2,
            $messages->getReturn(),
            'The version a stream returns is where the next posting is written.',
        );
    }

    #[Test]
    final public function streamsAreKeptApart(): void
    {
        $repository = $this->emptyRepository();
        $repository->persist($this->message(1));
        $repository->persist($this->message(1, $this->otherLedgerId()), $this->message(2, $this->otherLedgerId()));
        $repository->persist($this->message(2), $this->message(3));

        self::assertSame(
            [[1, 2, 3], [1, 2]],
            [
                self::versionsIn($repository->retrieveAll($this->ledgerId())),
                self::versionsIn($repository->retrieveAll($this->otherLedgerId())),
            ],
            'A ledger must read back its own messages and no others.',
        );
    }

    /**
     * Two processes loaded the ledger at the same version, and both save. If the store
     * accepts both, the same source can be posted twice.
     */
    #[Test]
    final public function aVersionCannotBeWrittenTwice(): void
    {
        $repository = $this->emptyRepository();
        $repository->persist($this->message(1), $this->message(2));

        self::assertNotNull(
            self::refusalOf($repository, $this->message(2), $this->message(3)),
            'The store accepted a version twice. Put a unique index on the stream id and version.',
        );
        self::assertSame(
            [1, 2],
            self::versionsIn($repository->retrieveAll($this->ledgerId())),
            'A refused save must leave the stream as it was.',
        );
    }

    /**
     * The first message is free and the second is not, so a store that writes them one
     * by one, outside a transaction, keeps the first.
     */
    #[Test]
    final public function aRefusedSaveWritesNothingAtAll(): void
    {
        $repository = $this->emptyRepository();
        $repository->persist($this->message(1), $this->message(2));

        self::refusalOf($repository, $this->message(3), $this->message(2));

        self::assertSame(
            [1, 2],
            self::versionsIn($repository->retrieveAll($this->ledgerId())),
            'The store kept part of a refused save. One posting is several messages: write all of them or none.',
        );
    }

    /**
     * @param positive-int $version
     */
    private function message(int $version, ?LedgerId $id = null): Message
    {
        return new DefaultHeadersDecorator($this->inflector())->decorate(new Message(self::event($version), [
            Header::AGGREGATE_ROOT_ID => $id ?? $this->ledgerId(),
            Header::AGGREGATE_ROOT_TYPE => $this->inflector()->classNameToType(Ledger::class),
            Header::AGGREGATE_ROOT_VERSION => $version,
        ]));
    }

    /**
     * @param positive-int $version
     */
    private static function event(int $version): AccountOpened|AccountingPeriodClosed
    {
        return $version === 1
            ? new AccountOpened(new AccountReference(AccountType::Asset, 'cash'))
            : new AccountingPeriodClosed(new AccountingPeriod("period {$version}", Instant::of($version, $version)));
    }

    /**
     * @param Generator<Message> $messages
     *
     * @return list<int>
     */
    private static function versionsIn(Generator $messages): array
    {
        $versions = [];

        foreach ($messages as $message) {
            $versions[] = $message->aggregateVersion();
        }

        return $versions;
    }

    /**
     * Any other exception is left to fail the test with its own message: the guide's
     * retry loop only recognises this one.
     */
    private static function refusalOf(MessageRepository $repository, Message ...$messages): ?UnableToPersistMessages
    {
        try {
            $repository->persist(...$messages);
        } catch (UnableToPersistMessages $refusal) {
            return $refusal;
        }

        return null;
    }
}
