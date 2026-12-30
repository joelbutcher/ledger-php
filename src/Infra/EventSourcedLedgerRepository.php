<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Infra;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDecoratorChain;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use InvalidArgumentException;
use JoelButcher\Ledger\Contracts\LedgerRepository;

/**
 * Loads and saves ledgers through your message repository, and makes sure that
 * what it stores is named by {@see LedgerClassNames}.
 *
 * EventSauce's own repository works with a ledger too, but it takes the names in two
 * optional arguments. Leave either out and it stores names made from PHP classes,
 * without an error, in history that can't be edited. Here the names are required, and
 * they are checked before anything is saved.
 *
 * Your message serializer is the one place this can't reach: it is inside your
 * message repository, and must be given the same inflector.
 *
 * ```php
 * $ledgers = new EventSourcedLedgerRepository($messageRepository, LedgerClassNames::inflector('acme'));
 * ```
 */
final readonly class EventSourcedLedgerRepository implements LedgerRepository
{
    /** @var EventSourcedAggregateRootRepository<Ledger> */
    private EventSourcedAggregateRootRepository $ledgers;

    /**
     * @param ClassNameInflector $inflector from {@see LedgerClassNames::inflector()}, or your own if it includes
     *                                      {@see LedgerClassNames::map()}
     * @param ?MessageDispatcher $dispatcher told about each message once it is stored, to feed projections
     * @param ?MessageDecorator $decorator adds headers of your own, such as an actor or a correlation id. It runs
     *                                     after the default headers, so it can also replace the time of recording,
     *                                     but not the event's name
     *
     * @throws InvalidArgumentException when the inflector does not give every ledger class its ledger name
     */
    public function __construct(
        MessageRepository $messages,
        ClassNameInflector $inflector,
        ?MessageDispatcher $dispatcher = null,
        ?MessageDecorator $decorator = null,
    ) {
        LedgerClassNames::assertNamedBy($inflector);

        $this->ledgers = new EventSourcedAggregateRootRepository(
            Ledger::class,
            $messages,
            $dispatcher,
            self::headers($inflector, $decorator),
            $inflector,
        );
    }

    public function retrieve(AggregateRootId $aggregateRootId): Ledger
    {
        return $this->ledgers->retrieve($aggregateRootId);
    }

    public function persist(object $aggregateRoot): void
    {
        $this->persistEvents(
            $aggregateRoot->aggregateRootId(),
            $aggregateRoot->aggregateRootVersion(),
            ...$aggregateRoot->releaseEvents(),
        );
    }

    public function persistEvents(AggregateRootId $aggregateRootId, int $aggregateRootVersion, object ...$events): void
    {
        $this->ledgers->persistEvents($aggregateRootId, $aggregateRootVersion, ...$events);
    }

    /**
     * The event's name is set again last, because a `DefaultHeadersDecorator` of your
     * own, built without an inflector, would replace it with a class name.
     */
    private static function headers(ClassNameInflector $inflector, ?MessageDecorator $decorator): MessageDecorator
    {
        $defaults = new DefaultHeadersDecorator($inflector);

        if ($decorator === null) {
            return $defaults;
        }

        return new MessageDecoratorChain($defaults, $decorator, new readonly class($inflector) implements
            MessageDecorator {
            public function __construct(
                private ClassNameInflector $inflector,
            ) {}

            public function decorate(Message $message): Message
            {
                return $message->withHeader(Header::EVENT_TYPE, $this->inflector->instanceToType($message->payload()));
            }
        });
    }
}
