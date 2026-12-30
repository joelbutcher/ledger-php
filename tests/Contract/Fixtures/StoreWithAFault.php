<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\PaginationCursor;
use EventSauce\EventSourcing\UnableToPersistMessages;
use Generator;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use LogicException;
use Psl\Iter;
use Psl\Vec;
use RuntimeException;

/**
 * An in-memory event store that does what the ledger needs, except for one fault.
 */
final class StoreWithAFault implements MessageRepository
{
    /** @var list<Message> */
    private array $messages = [];

    /** @var list<list<string>> each save attempted, as `stream@version` */
    public private(set) array $saves = [];

    public function __construct(
        private readonly StoreFault $fault,
    ) {}

    public function persist(Message ...$messages): void
    {
        $before = $this->messages;
        $this->saves[] = Vec\map(
            $messages,
            static fn(Message $message): string => self::stream($message) . '@' . $message->aggregateVersion(),
        );

        foreach ($messages as $message) {
            if ($this->fault !== StoreFault::AcceptsAVersionTwice && $this->holds($message)) {
                if ($this->fault !== StoreFault::KeepsPartOfARefusedSave) {
                    $this->messages = $this->fault === StoreFault::WritesWhatItRefuses
                        ? [...$before, ...Vec\values($messages)]
                        : $before;
                }

                throw $this->fault === StoreFault::RefusesWithItsOwnException
                    ? new RuntimeException('Duplicate key.')
                    : UnableToPersistMessages::dueTo('Duplicate key.');
            }

            $this->messages[] = $message;
        }
    }

    public function retrieveAll(AggregateRootId $id): Generator
    {
        return $this->read($id, 0);
    }

    public function retrieveAllAfterVersion(AggregateRootId $id, int $aggregateRootVersion): Generator
    {
        return $this->read($id, $this->fault === StoreFault::IgnoresTheVersionToReadAfter ? 0 : $aggregateRootVersion);
    }

    public function paginate(PaginationCursor $cursor): Generator
    {
        throw new LogicException('The ledger never pages through a store.');
    }

    private function holds(Message $message): bool
    {
        return Iter\any(
            $this->messages,
            static fn(Message $held): bool => (
                self::stream($held) === self::stream($message)
                && $held->aggregateVersion() === $message->aggregateVersion()
            ),
        );
    }

    /**
     * @return Generator<Message>
     */
    private function read(AggregateRootId $id, int $after): Generator
    {
        $messages = Vec\filter(
            $this->messages,
            fn(Message $message): bool => (
                $message->aggregateVersion() > $after
                && ($this->fault === StoreFault::MixesStreams || self::stream($message) === $id->toString())
            ),
        );
        $last = 0;

        foreach ($this->fault === StoreFault::ReadsBackNewestFirst ? Vec\reverse($messages) : $messages as $message) {
            $last = $message->aggregateVersion();

            yield $this->fault === StoreFault::LosesEvents ? self::emptied($message) : $message;
        }

        return $this->fault === StoreFault::ForgetsTheLastVersion ? 0 : $last;
    }

    /** The message with another event in it, as a store that mangles payloads would return. */
    private static function emptied(Message $message): Message
    {
        return new Message(new AccountOpened(Books::fees()), $message->headers());
    }

    private static function stream(Message $message): ?string
    {
        return $message->aggregateRootId()?->toString();
    }
}
