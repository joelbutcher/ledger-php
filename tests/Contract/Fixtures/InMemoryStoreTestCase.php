<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Testing\Storage\MessageRepositoryTestCase;

/**
 * The shipped test case, pointed at a {@see StoreWithAFault} as an application would
 * point it at its own store.
 *
 * Name it after one of its tests, whichever check it then runs: older versions of
 * PHPUnit look the name up as a method when an assertion fails.
 */
final class InMemoryStoreTestCase extends MessageRepositoryTestCase
{
    public StoreFault $fault = StoreFault::None;

    /** The store the last check ran on. */
    public ?StoreWithAFault $store = null;

    protected function emptyRepository(): MessageRepository
    {
        return $this->store = new StoreWithAFault($this->fault);
    }

    protected function ledgerId(): LedgerId
    {
        return LedgerId::fromString('books');
    }

    protected function otherLedgerId(): LedgerId
    {
        return LedgerId::fromString('other');
    }

    protected function inflector(): ClassNameInflector
    {
        return LedgerClassNames::inflector('acme');
    }
}
