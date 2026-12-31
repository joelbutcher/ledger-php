<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use Psl\Hash;
use Psl\Json;

/**
 * Tells one stored event from another that has the same version. A snapshot keeps the
 * identity of the event it was taken at: if that event's save is rolled back, the next
 * posting gets the same version, and the version alone would say that the snapshot fits.
 *
 * @internal
 */
final class EventIdentity
{
    public static function of(Message $message): string
    {
        $event = $message->payload();

        return Hash\hash(
            Json\encode([
                $message->header(Header::EVENT_ID),
                $message->header(Header::TIME_OF_RECORDING),
                // A transaction's payload depends on a registry. An entry always follows it, so it is never the
                // last event of a save.
                $event instanceof SerializablePayload && !$event instanceof TransactionRecorded
                    ? $event->toPayload()
                    : null,
            ]),
            Hash\Algorithm::Xxh128,
        );
    }
}
