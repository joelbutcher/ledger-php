<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Snapshotting\Snapshot;
use EventSauce\EventSourcing\Snapshotting\SnapshotRepository;

/** Keeps the last snapshot of each ledger as JSON, as a table would. */
final class JsonSnapshotRepository implements SnapshotRepository
{
    /** @var array<string, array{int<0, max>, string}> ledger id => version and state */
    public array $rows = [];

    /** @param Snapshot<mixed> $snapshot */
    public function persist(Snapshot $snapshot): void
    {
        $this->rows[$snapshot->aggregateRootId()->toString()] = [
            $snapshot->aggregateRootVersion(),
            json_encode($snapshot->state(), JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return Snapshot<mixed>|null
     */
    public function retrieve(AggregateRootId $id): ?Snapshot
    {
        $row = $this->rows[$id->toString()] ?? null;

        return $row === null ? null : new Snapshot($id, $row[0], json_decode($row[1], true, 512, JSON_THROW_ON_ERROR));
    }
}
