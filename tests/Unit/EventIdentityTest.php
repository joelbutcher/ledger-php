<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Ledger\Core\EventIdentity;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(EventIdentity::class)]
final class EventIdentityTest extends TestCase
{
    private const HEADERS = [Header::EVENT_ID => 'a', Header::TIME_OF_RECORDING => '2026-01-01 00:00:00.000000+0000'];

    #[Test]
    public function theSameEventHasTheSameIdentityEachTimeItIsRead(): void
    {
        self::assertSame(
            EventIdentity::of(new Message(new JournalEntryPosted(Books::sale('sale:1')), self::HEADERS)),
            EventIdentity::of(new Message(new JournalEntryPosted(Books::sale('sale:1')), self::HEADERS)),
        );
    }

    /**
     * @param non-empty-string $source
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('otherEvents')]
    public function anyDifferenceMakesItAnotherEvent(string $source, array $headers): void
    {
        self::assertNotSame(
            EventIdentity::of(new Message(new JournalEntryPosted(Books::sale('sale:1')), self::HEADERS)),
            EventIdentity::of(new Message(new JournalEntryPosted(Books::sale($source)), $headers)),
        );
    }

    /**
     * @return iterable<string, array{non-empty-string, array<string, string>}>
     */
    public static function otherEvents(): iterable
    {
        yield 'another payload' => ['sale:2', self::HEADERS];
        yield 'another id' => ['sale:1', [Header::EVENT_ID => 'b'] + self::HEADERS];
        yield 'another time' => ['sale:1', [Header::TIME_OF_RECORDING => '2026-01-02'] + self::HEADERS];
    }

    /** Encoding it would need the ledger's own registry, which may not be the global one. */
    #[Test]
    public function aTransactionIsToldApartByItsHeadersAlone(): void
    {
        self::assertSame(
            EventIdentity::of(new Message(new TransactionRecorded(Books::transfer('txn-1')), self::HEADERS)),
            EventIdentity::of(new Message(new TransactionRecorded(Books::transfer('txn-2')), self::HEADERS)),
        );
    }

    #[Test]
    public function anEventWithNoPayloadOfItsOwnIsToldApartByItsHeadersAlone(): void
    {
        self::assertNotSame(
            EventIdentity::of(new Message(new stdClass(), self::HEADERS)),
            EventIdentity::of(new Message(new stdClass(), [Header::EVENT_ID => 'b'] + self::HEADERS)),
        );
    }
}
