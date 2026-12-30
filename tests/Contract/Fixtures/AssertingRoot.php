<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use PHPUnit\Framework\Assert;

/**
 * An aggregate root with a PHPUnit assertion inside its replay, which always fails.
 *
 * @implements AggregateRoot<LedgerId>
 */
final class AssertingRoot implements AggregateRoot
{
    /** @use AggregateRootBehaviour<LedgerId> */
    use AggregateRootBehaviour;

    protected function applyAccountOpened(AccountOpened $event): void
    {
        Assert::fail("Replayed {$event->account->code}.");
    }
}
