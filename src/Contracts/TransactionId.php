<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use JoelButcher\Ledger\Contracts\Shared\Identifier;

/**
 * Identifies a {@see Transaction} fact. A transaction is a record, not an
 * aggregate root, so this extends {@see Identifier} (not `AggregateRootIdentifier`).
 *
 * It has no stored type name: it is written into payloads only as its string
 * value.
 */
final readonly class TransactionId extends Identifier {}
