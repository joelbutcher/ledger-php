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
use EventSauce\EventSourcing\Snapshotting\Snapshot;
use EventSauce\EventSourcing\Snapshotting\SnapshotRepository;
use EventSauce\EventSourcing\UnableToReconstituteAggregateRoot;
use Generator;
use InvalidArgumentException;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\LedgerRepository;
use JoelButcher\Ledger\Contracts\UnreadableLedgerSnapshot;
use JoelButcher\Ledger\Core\EventIdentity;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use LogicException;
use Psl\Type;
use Throwable;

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
 * Loading replays the whole stream. Pass a snapshot repository, and call
 * {@see storeSnapshot()} now and then, to replay only what came after the snapshot.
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
     * @param ?TransactionTypeRegistry $types the registry to check transactions against, or null for the global one.
     *                                        Give the same one to your message serializer, in a
     *                                        {@see LedgerPayloadSerializer}
     * @param ?SnapshotRepository $snapshots where {@see storeSnapshot()} keeps snapshots, so that a long ledger
     *                                       loads without replaying all of it
     *
     * @throws InvalidArgumentException when the inflector does not give every ledger class its ledger name
     */
    public function __construct(
        private MessageRepository $messages,
        ClassNameInflector $inflector,
        ?MessageDispatcher $dispatcher = null,
        ?MessageDecorator $decorator = null,
        private ?TransactionTypeRegistry $types = null,
        private ?SnapshotRepository $snapshots = null,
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

    /**
     * Loads a ledger from its snapshot and the events after it, or from all its events when
     * there is no snapshot that can be used. Either way the ledger is the same.
     */
    public function retrieve(AggregateRootId $aggregateRootId): Ledger
    {
        $ledger = $this->fromSnapshot($aggregateRootId) ?? $this->ledgers->retrieve($aggregateRootId);

        return $ledger->usingTypes($this->types);
    }

    /**
     * Stores a snapshot of a ledger as its events leave it now. It replays every event,
     * so that nothing wrong with an earlier snapshot is carried over, and it never uses an
     * object you posted to, which may hold a posting that was never saved.
     *
     * It stores nothing for a ledger without events.
     *
     * @throws LogicException when this repository was built without a snapshot repository
     */
    public function storeSnapshot(LedgerId $id): void
    {
        if ($this->snapshots === null) {
            throw new LogicException('Pass a snapshot repository to EventSourcedLedgerRepository to store snapshots.');
        }

        $snapshot = $this->ledgers->retrieve($id)->createSnapshot();
        $version = $snapshot->aggregateRootVersion();
        $messages = $this->messages->retrieveAllAfterVersion($id, $version - 1);

        if ($messages->valid()) {
            $this->snapshots->persist(new Snapshot($id, $version, [
                'taken_at' => EventIdentity::of($messages->current()),
                'ledger' => $snapshot->state(),
            ]));
        }
    }

    /**
     * Null when there is no snapshot, or when it can't be trusted: this version of the
     * package can't read it, or the stream does not hold the event it was taken at, as
     * after a rollback or after restoring an older copy of the event store.
     */
    private function fromSnapshot(AggregateRootId $id): ?Ledger
    {
        $snapshot = $this->snapshots?->retrieve($id);

        if ($snapshot === null || $snapshot->aggregateRootId()->toString() !== $id->toString()) {
            return null;
        }

        $version = $snapshot->aggregateRootVersion();
        $state = $snapshot->state();

        try {
            // Starts at the event the snapshot was taken at, to see that it is there.
            $messages = $this->messages->retrieveAllAfterVersion($id, $version - 1);

            if (
                !$messages->valid()
                || !Type\dict(Type\string(), Type\mixed())->matches($state)
                || ($state['taken_at'] ?? null) !== EventIdentity::of($messages->current())
            ) {
                return null;
            }

            return Ledger::reconstituteFromSnapshotAndEvents(
                new Snapshot($id, $version, $state['ledger'] ?? null),
                self::eventsAfter($version, $messages),
            );
        } catch (UnreadableLedgerSnapshot) {
            return null;
        } catch (Throwable $exception) {
            throw UnableToReconstituteAggregateRoot::becauseOf($exception->getMessage(), $exception);
        }
    }

    /**
     * Skips every message at the snapshot's version, because an upcaster can split one event
     * into several. The version comes from the message repository, as it does in a full
     * replay, because the repository may leave out the last event.
     *
     * @param Generator<mixed, Message> $messages
     *
     * @return Generator<int, object, void, 0|positive-int> the events, and then the version of the last one
     */
    private static function eventsAfter(int $version, Generator $messages): Generator
    {
        for (; $messages->valid(); $messages->next()) {
            if ($messages->current()->aggregateVersion() !== $version) {
                yield $messages->current()->payload();
            }
        }

        return Type\uint()->assert($messages->getReturn());
    }

    /**
     * @throws LogicException when the ledger was opened with another registry of transaction types than this
     *     repository has, because its transactions were not checked against the one that stores them
     */
    public function persist(object $aggregateRoot): void
    {
        // Asked before the events are released, so a refused ledger still holds them.
        if ($aggregateRoot instanceof Ledger && !$aggregateRoot->checksAgainst($this->types)) {
            throw new LogicException(
                "Ledger {$aggregateRoot->aggregateRootId()->toString()} was opened with another registry of "
                . 'transaction types than this repository. Load it from this repository, or pass the same registry '
                . 'to Ledger::open().',
            );
        }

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
