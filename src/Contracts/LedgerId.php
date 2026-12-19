<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use JoelButcher\Ledger\Contracts\Shared\AggregateRootIdentifier;

/**
 * Identifies a {@see LedgerAggregateRoot} stream. Typically one ledger per set
 * of books you keep.
 */
final readonly class LedgerId extends AggregateRootIdentifier {}
