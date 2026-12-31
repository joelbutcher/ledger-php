<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\PaginationCursor;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\ConstructingPayloadSerializer;
use EventSauce\EventSourcing\Serialization\PayloadSerializer;
use Generator;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use Psl\Type;

/**
 * A message repository that stores each message as a JSON event store would:
 * serialized under the stored class names, encoded to JSON and decoded back, then
 * kept in the repository it wraps. Stored names come from the inflector it is
 * given, or the ledger's own under the prefix `acme`.
 */
final readonly class JsonRoundTripMessageRepository implements MessageRepository
{
    private ConstructingMessageSerializer $serializer;

    public function __construct(
        private MessageRepository $inner,
        ?ClassNameInflector $inflector = null,
        PayloadSerializer $payloads = new ConstructingPayloadSerializer(),
    ) {
        $this->serializer = new ConstructingMessageSerializer(
            $inflector ?? LedgerClassNames::inflector('acme'),
            $payloads,
        );
    }

    public function persist(Message ...$messages): void
    {
        $stored = [];

        foreach ($messages as $message) {
            $row = Type\shape([
                'headers' => Type\dict(Type\string(), Type\mixed()),
                'payload' => Type\dict(Type\string(), Type\mixed()),
            ])->coerce(json_decode(
                json_encode($this->serializer->serializeMessage($message), JSON_THROW_ON_ERROR),
                true,
                512,
                JSON_THROW_ON_ERROR,
            ));

            $stored[] = $this->serializer->unserializePayload($row);
        }

        $this->inner->persist(...$stored);
    }

    public function retrieveAll(AggregateRootId $id): Generator
    {
        return $this->inner->retrieveAll($id);
    }

    public function retrieveAllAfterVersion(AggregateRootId $id, int $aggregateRootVersion): Generator
    {
        return $this->inner->retrieveAllAfterVersion($id, $aggregateRootVersion);
    }

    public function paginate(PaginationCursor $cursor): Generator
    {
        return $this->inner->paginate($cursor);
    }
}
