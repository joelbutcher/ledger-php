<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDispatcher;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Iter;
use RuntimeException;

#[CoversNothing]
final class FailedDispatchTest extends TestCase
{
    /** Passes today: it shows the gap that the guide has to warn about. */
    #[Test]
    public function aRedeliveryCannotRepairAProjectionThatMissedThePosting(): void
    {
        $dispatcher = new class implements MessageDispatcher {
            public int $delivered = 0;
            private bool $failed = false;

            public function dispatch(Message ...$messages): void
            {
                if (!$this->failed) {
                    $this->failed = true;

                    throw new RuntimeException('The projection is down.');
                }

                $this->delivered += Iter\count($messages);
            }
        };
        $ledgers = new EventSourcedLedgerRepository(
            new InMemoryMessageRepository(),
            LedgerClassNames::inflector('acme'),
            $dispatcher,
        );
        $id = LedgerId::fromString('books-1');
        $sale = Books::sale('sale:1');

        $ledger = $ledgers->retrieve($id);
        $ledger->recordEntry($sale->source, $sale)->expect('open');

        try {
            $ledgers->persist($ledger);
            self::fail('Expected the dispatcher to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The projection is down.', $exception->getMessage());
        }

        // The queue delivers the message again. The posting is already stored...
        $refused = false;

        try {
            $ledgers->retrieve($id)->recordEntry($sale->source, $sale)->expect('open');
        } catch (SourceAlreadyPosted) {
            $refused = true;
        }

        self::assertTrue($refused);
        // ...so the consumer acknowledges it, and the projection never sees the posting.
        self::assertSame(0, $dispatcher->delivered);
    }
}
