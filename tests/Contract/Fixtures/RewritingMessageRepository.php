<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use Closure;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\PaginationCursor;
use Generator;

/** Reads each stored message as none, one or several, as an application's upcasting may. */
final readonly class RewritingMessageRepository implements MessageRepository
{
    /**
     * @param Closure(Message): list<Message> $read
     */
    public function __construct(
        private MessageRepository $messages,
        private Closure $read,
    ) {}

    public function persist(Message ...$messages): void
    {
        $this->messages->persist(...$messages);
    }

    public function retrieveAll(AggregateRootId $id): Generator
    {
        return $this->rewritten($this->messages->retrieveAll($id));
    }

    public function retrieveAllAfterVersion(AggregateRootId $id, int $aggregateRootVersion): Generator
    {
        return $this->rewritten($this->messages->retrieveAllAfterVersion($id, $aggregateRootVersion));
    }

    public function paginate(PaginationCursor $cursor): Generator
    {
        return $this->messages->paginate($cursor);
    }

    /**
     * @param Generator<mixed, Message> $messages
     *
     * @return Generator<int, Message>
     */
    private function rewritten(Generator $messages): Generator
    {
        foreach ($messages as $message) {
            foreach (($this->read)($message) as $read) {
                yield $read;
            }
        }

        return $messages->getReturn();
    }
}
