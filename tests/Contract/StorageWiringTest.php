<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use DateTimeImmutable;
use EventSauce\Clock\TestClock;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\ConstructingPayloadSerializer;
use EventSauce\EventSourcing\Serialization\DefaultPayloadSerializer;
use EventSauce\EventSourcing\Serialization\PayloadSerializer;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What the guide says about storing a ledger, where it depends on EventSauce. */
#[CoversNothing]
final class StorageWiringTest extends TestCase
{
    protected function tearDown(): void
    {
        DefaultPayloadSerializer::dangerouslyUnsetDefaultPayloadSerializer();
    }

    /**
     * An application can change EventSauce's default, by an environment variable or in
     * code, and its object mapper can't store a posting.
     */
    #[Test]
    public function thePayloadSerializerInTheGuideIgnoresTheApplicationsDefault(): void
    {
        DefaultPayloadSerializer::dangerouslyUnsetDefaultPayloadSerializer();
        DefaultPayloadSerializer::usePayloadSerializer(new class implements PayloadSerializer {
            /** @return array<string, mixed> */
            public function serializePayload(object $event): array
            {
                return ['written by' => 'the default'];
            }

            /** @param array<string, mixed> $payload */
            public function unserializePayload(string $className, array $payload): object
            {
                throw new LogicException('The default must not read a ledger.');
            }
        });
        $inflector = LedgerClassNames::inflector('acme');
        $event = new JournalEntryPosted(Books::sale('sale:1'));

        self::assertSame(
            ['written by' => 'the default'],
            new ConstructingMessageSerializer($inflector)->serializeMessage(new Message($event))['payload'] ?? null,
        );
        self::assertSame(
            $event->toPayload(),
            new ConstructingMessageSerializer($inflector, new ConstructingPayloadSerializer())->serializeMessage(
                new Message($event),
            )['payload'] ?? null,
        );
    }

    #[Test]
    public function aPostingCarriesWhenItTookEffectAndWhenItWasRecorded(): void
    {
        $messages = new InMemoryMessageRepository();
        $inflector = LedgerClassNames::inflector('acme');
        $clock = new TestClock();
        $clock->fixate('2026-03-01 09:00:00');
        $ledgers = new EventSourcedLedgerRepository(
            $messages,
            $inflector,
            decorator: new DefaultHeadersDecorator($inflector, $clock),
        );
        $id = LedgerId::fromString('books-1');
        $ledger = $ledgers->retrieve($id);
        $backdated = Books::sale('sale:1');
        $ledger->recordEntry($backdated->source, $backdated)->expect('open');
        $ledgers->persist($ledger);

        $dates = [];

        foreach ($messages->retrieveAll($id) as $message) {
            $event = $message->payload();

            if (!$event instanceof JournalEntryPosted) {
                continue;
            }

            $dates[] = [$event->entry->occurredAt, $message->timeOfRecording()];
        }

        self::assertEquals([[Instant::of(Books::AT), new DateTimeImmutable('2026-03-01 09:00:00 UTC')]], $dates);
    }
}
