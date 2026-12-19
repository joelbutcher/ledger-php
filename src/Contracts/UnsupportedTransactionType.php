<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;

/**
 * Thrown when a stored wire name resolves to no registered type, when a type is
 * recorded under a wire name that would not replay to it, or when the codec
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
     * A stored transaction fact names a type its package has retired. The fact
     * was recorded by an earlier version, and this one can no longer read it:
     * rewrite the stored fact as its upgrade note describes.
     */
    public static function retiredWireName(string $wireName): self
    {
        return new self(
            "The transaction type wire name \"{$wireName}\" is retired. Rewrite the stored fact as the upgrade note "
            . 'for its removal describes.',
        );
    }

    /**
     * A type is about to be recorded under a wire name the registry does not
     * hold. Recording it would succeed and replaying it would not, so the fact
     * would be written into history unreadable.
     *
     * @param class-string<TransactionType> $type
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
     * @param class-string<TransactionType> $type
     * @param class-string<TransactionType> $claimant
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
     * name. Recording the fact would leave an event that cannot be serialized, or
     * one that replays as another type.
     *
     * @param class-string<TransactionCodec> $codec
     */
    public static function codecRefuses(string $codec, string $wireName, string $reason): self
    {
        return new self(
            "The codec {$codec} registered for the transaction type wire name \"{$wireName}\" cannot store the "
            . "fact: {$reason}.",
        );
    }
}
