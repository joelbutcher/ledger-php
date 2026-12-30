<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Testing\Storage\MessageRepositoryTestCase;
use JoelButcher\Ledger\Tests\Contract\Fixtures\InMemoryStoreTestCase;
use JoelButcher\Ledger\Tests\Contract\Fixtures\StoreFault;
use JoelButcher\Ledger\Tests\Contract\Fixtures\StoreWithAFault;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Applications trust {@see MessageRepositoryTestCase} to find a store that would damage
 * their books, so each check in it is proved to fail on a store with that fault.
 *
 * @see https://github.com/joelbutcher/ledger-php/issues/15
 */
#[CoversClass(MessageRepositoryTestCase::class)]
final class MessageRepositoryTestCaseTest extends TestCase
{
    #[Test]
    public function aStoreThatKeepsEveryPromisePasses(): void
    {
        $case = new InMemoryStoreTestCase('aStreamReadsBackOldestFirst');

        $case->aStreamReadsBackOldestFirst();
        $case->whatIsReadBackIsWhatWasWritten();
        $case->readingAStreamReturnsItsLastVersion();
        $case->streamsAreKeptApart();
        $case->aVersionCannotBeWrittenTwice();
        $case->aRefusedSaveWritesNothingAtAll();
    }

    /**
     * A check only finds a fault if it writes the messages that provoke it, on streams
     * that an application can choose.
     *
     * @param callable(InMemoryStoreTestCase): void $check
     * @param list<list<string>> $saves
     */
    #[Test]
    #[DataProvider('saves')]
    public function aCheckWritesWhatItNeedsToFindTheFault(callable $check, array $saves): void
    {
        $case = new InMemoryStoreTestCase('aStreamReadsBackOldestFirst');
        $check($case);

        self::assertSame($saves, $case->store?->saves);
    }

    /**
     * @return iterable<string, array{callable(InMemoryStoreTestCase): void, list<list<string>>}>
     */
    public static function saves(): iterable
    {
        yield 'order' => [
            static fn(InMemoryStoreTestCase $case) => $case->aStreamReadsBackOldestFirst(),
            [['books@1', 'books@2'], ['books@3']],
        ];
        yield 'content' => [
            static fn(InMemoryStoreTestCase $case) => $case->whatIsReadBackIsWhatWasWritten(),
            [['books@1', 'books@2']],
        ];
        yield 'last version' => [
            static fn(InMemoryStoreTestCase $case) => $case->readingAStreamReturnsItsLastVersion(),
            [['books@1', 'books@2']],
        ];
        yield 'two streams' => [
            static fn(InMemoryStoreTestCase $case) => $case->streamsAreKeptApart(),
            [
                ['books@1'],
                ['other@1', 'other@2'],
                ['books@2', 'books@3'],
            ],
        ];
        yield 'a taken version' => [
            static fn(InMemoryStoreTestCase $case) => $case->aVersionCannotBeWrittenTwice(),
            [
                ['books@1', 'books@2'],
                ['books@2', 'books@3'],
            ],
        ];
        yield 'a taken version after a free one' => [
            static fn(InMemoryStoreTestCase $case) => $case->aRefusedSaveWritesNothingAtAll(),
            [
                ['books@1', 'books@2'],
                ['books@3', 'books@2'],
            ],
        ];
    }

    /** Two kinds of event, so that a store which can only name one is found out. */
    #[Test]
    public function theMessagesAreNamedAsALedgersAre(): void
    {
        $case = new InMemoryStoreTestCase('aStreamReadsBackOldestFirst');
        $case->whatIsReadBackIsWhatWasWritten();
        $names = [];

        foreach ($case->store?->retrieveAll(LedgerId::fromString('books')) ?? [] as $message) {
            $names[] = [$message->aggregateRootType(), $message->header(Header::EVENT_TYPE)];
        }

        self::assertSame(
            [
                ['acme.ledger', 'acme.ledger.account_opened'],
                ['acme.ledger', 'acme.ledger.accounting_period_closed'],
            ],
            $names,
        );
    }

    /** Without the overrides an application may make, the streams are two UUIDs. */
    #[Test]
    public function theStreamsAreUuidsUnlessAnApplicationChoosesOthers(): void
    {
        $ids = new class('aStreamReadsBackOldestFirst') extends MessageRepositoryTestCase {
            /** @return list<string> */
            public function ids(): array
            {
                return [$this->ledgerId()->toString(), $this->otherLedgerId()->toString()];
            }

            protected function emptyRepository(): MessageRepository
            {
                return new StoreWithAFault(StoreFault::None);
            }

            protected function inflector(): ClassNameInflector
            {
                return LedgerClassNames::inflector('acme');
            }
        };

        self::assertSame(['0197a5b2-1c00-7000-8000-000000000001', '0197a5b2-1c00-7000-8000-000000000002'], $ids->ids());
    }

    /**
     * @param callable(InMemoryStoreTestCase): void $check
     */
    #[Test]
    #[DataProvider('faults')]
    public function aStoreThatBreaksAPromiseFails(StoreFault $fault, callable $check, string $message): void
    {
        $case = new InMemoryStoreTestCase('aStreamReadsBackOldestFirst');
        $case->fault = $fault;

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($message);

        $check($case);
    }

    /**
     * @return iterable<string, array{StoreFault, callable(InMemoryStoreTestCase): void, string}>
     */
    public static function faults(): iterable
    {
        yield 'reads back newest first' => [
            StoreFault::ReadsBackNewestFirst,
            static fn(InMemoryStoreTestCase $case) => $case->aStreamReadsBackOldestFirst(),
            'A ledger must be read back in version order, or it replays into different books.',
        ];
        yield 'ignores the version to read after' => [
            StoreFault::IgnoresTheVersionToReadAfter,
            static fn(InMemoryStoreTestCase $case) => $case->aStreamReadsBackOldestFirst(),
            'Reading after a version must give every later message, in version order.',
        ];
        yield 'loses what was in an event' => [
            StoreFault::LosesEvents,
            static fn(InMemoryStoreTestCase $case) => $case->whatIsReadBackIsWhatWasWritten(),
            'An event must read back as it was written. Check the serializer and its inflector.',
        ];
        yield 'does not say where a stream ends' => [
            StoreFault::ForgetsTheLastVersion,
            static fn(InMemoryStoreTestCase $case) => $case->readingAStreamReturnsItsLastVersion(),
            'The version a stream returns is where the next posting is written.',
        ];
        yield 'mixes streams' => [
            StoreFault::MixesStreams,
            static fn(InMemoryStoreTestCase $case) => $case->streamsAreKeptApart(),
            'A ledger must read back its own messages and no others.',
        ];
        yield 'accepts a version twice' => [
            StoreFault::AcceptsAVersionTwice,
            static fn(InMemoryStoreTestCase $case) => $case->aVersionCannotBeWrittenTwice(),
            'The store accepted a version twice. Put a unique index on the stream id and version.',
        ];
        yield 'writes what it refuses' => [
            StoreFault::WritesWhatItRefuses,
            static fn(InMemoryStoreTestCase $case) => $case->aVersionCannotBeWrittenTwice(),
            'A refused save must leave the stream as it was.',
        ];
        yield 'keeps part of a refused save' => [
            StoreFault::KeepsPartOfARefusedSave,
            static fn(InMemoryStoreTestCase $case) => $case->aRefusedSaveWritesNothingAtAll(),
            'The store kept part of a refused save. One posting is several messages: write all of them or none.',
        ];
    }

    /** The guide's retry loop would not recognise it, so it is not swallowed as a refusal. */
    #[Test]
    public function aStoreThatRefusesWithAnotherExceptionFailsWithThatException(): void
    {
        $case = new InMemoryStoreTestCase('aStreamReadsBackOldestFirst');
        $case->fault = StoreFault::RefusesWithItsOwnException;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Duplicate key.');

        $case->aVersionCannotBeWrittenTwice();
    }
}
