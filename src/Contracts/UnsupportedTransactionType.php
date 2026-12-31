<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;
use Throwable;

/**
 * Thrown when a stored wire name resolves to no registered type, when a type is
 * recorded after it was retired or under a wire name that would not replay to it, or when the codec
 * registered for a wire name cannot store the fact. All are programmer errors
 * (invariant violations), not expected runtime outcomes, so this is an exception
 * rather than a `Result` error.
 *
 * Not final: a package that refuses types for reasons of its own (a chart with
 * no account for one, say) may extend it, so one `catch` on this class covers
 * every refusal.
 */
class UnsupportedTransactionType extends LogicException
{
    /**
     * A stored transaction fact names a type this build does not register. The
     * data is not wrong (wire names are permanent), so the build is: a type was
     * removed, its wire name changed, or its package was never registered.
     */
    public static function unknownWireName(string $wireName): self
    {
        return new self("No transaction type is registered under the wire name \"{$wireName}\".");
    }

    /**
     * A type is about to be recorded after its package retired it. Facts already
     * stored under it still replay; new ones are refused.
     *
     * @param string $type the type's class, with the case when it is an enum
     */
    public static function retiredType(string $type, string $wireName, string $retiredBy): self
    {
        return new self(
            "Transaction type {$type} cannot be recorded: its wire name \"{$wireName}\" is retired by {$retiredBy}. "
            . 'Facts already stored under it can still be read.',
        );
    }

    /**
     * A type is about to be recorded under a wire name the registry does not
     * hold. Recording it would succeed and replaying it would not, so the fact
     * would be written into history unreadable.
     *
     * @param string $type the type's class, with the case when it is an enum
     */
    public static function unregisteredType(string $type, string $wireName): self
    {
        return new self(
            "Transaction type {$type} cannot be recorded: its wire name \"{$wireName}\" is not registered, so the "
            . 'fact could not be replayed.',
        );
    }

    /**
     * A type is about to be recorded under a wire name the registry gives to a
     * different type. Replay would hand back that other type, which may move money
     * the other way, so the stored fact would silently mean something else.
     *
     * @param string $type     the type's class, with the case when it is an enum
     * @param string $claimant the same, for the type that holds the name
     */
    public static function wireNameClaimedByAnotherType(string $type, string $wireName, string $claimant): self
    {
        return new self(
            "Transaction type {$type} cannot be recorded: its wire name \"{$wireName}\" is registered to "
            . "{$claimant}, so the fact would replay as that type.",
        );
    }

    /**
     * The codec registered for a wire name cannot store this fact: it does not
     * support the fact's class, or it wrote a payload whose `type` is not the wire
     * name or that JSON cannot hold, or it cannot read back what it wrote.
     * Recording the fact would leave an event that cannot be stored, one that
     * replays as another type, or one that stops the ledger from loading.
     *
     * @param class-string<TransactionCodec> $codec
     */
    public static function codecRefuses(
        string $codec,
        string $wireName,
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            "The codec {$codec} registered for the transaction type wire name \"{$wireName}\" cannot store the "
            . "fact: {$reason}.",
            previous: $previous,
        );
    }
}
