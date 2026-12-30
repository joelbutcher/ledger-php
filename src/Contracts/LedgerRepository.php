<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\AggregateRootRepository;

/**
 * The domain repository for the Ledger aggregate. Intentionally thin: it adds no
 * `find`, query, list or reporting methods — an aggregate repository addresses a
 * stream by id and persists newly recorded events; reads belong to projections.
 * `Infra\EventSourcedLedgerRepository` implements it.
 *
 * @extends AggregateRootRepository<LedgerAggregateRoot>
 */
interface LedgerRepository extends AggregateRootRepository
{
    public function retrieve(AggregateRootId $aggregateRootId): LedgerAggregateRoot;
}
