<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\TableNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonRoundTripMessageRepository;
use Psl\Str;

/**
 * The storage round trip: a ledger written through a store that keeps JSON,
 * under stored names with a prefix, then loaded again from what was stored.
 */
final class FeatureContext implements Context
{
    private ?InMemoryMessageRepository $messages = null;

    /** @var EventSourcedAggregateRootRepository<Ledger>|null */
    private ?EventSourcedAggregateRootRepository $repository = null;

    private ?ConstructingMessageSerializer $serializer = null;

    #[Given('an empty ledger stored as JSON under the prefix :prefix')]
    public function anEmptyLedgerStoredAsJson(string $prefix): void
    {
        Books::register();

        $inflector = LedgerClassNames::inflector($prefix);
        $this->messages = new InMemoryMessageRepository();
        $this->serializer = new ConstructingMessageSerializer($inflector);
        $this->repository = new EventSourcedAggregateRootRepository(
            Ledger::class,
            new JsonRoundTripMessageRepository($this->messages, $inflector),
            null,
            new DefaultHeadersDecorator($inflector),
            $inflector,
        );
    }

    #[When('a sale :reference is posted for :amount GBP and the ledger is saved')]
    public function aSaleIsPostedAndSaved(string $reference, string $amount): void
    {
        $repository = $this->repository ?? throw new RuntimeException('The scenario has no ledger.');
        $ledger = $repository->retrieve(self::id());
        $reference = $reference !== '' ? $reference : throw new RuntimeException('A reference cannot be empty.');
        $entry = Books::sale($reference, $amount, Books::AT);

        $ledger->recordEntry($entry->source, $entry)->expect('an empty ledger accepts a sale');
        $repository->persist($ledger);
    }

    #[Then('the stored events are named:')]
    public function theStoredEventsAreNamed(TableNode $names): void
    {
        $messages = $this->messages ?? throw new RuntimeException('The scenario has no ledger.');
        $serializer = $this->serializer ?? throw new RuntimeException('The scenario has no serializer.');
        $stored = [];

        foreach ($messages->retrieveAll(self::id()) as $message) {
            $stored[] = $serializer->serializeMessage($message)['headers'][Header::EVENT_TYPE] ?? null;
        }

        $expected = array_column($names->getRows(), 0);

        if ($stored !== $expected) {
            throw new RuntimeException('The stream stores ' . json_encode($stored) . '.');
        }
    }

    #[Then('loading the ledger again refuses to post sale :reference a second time')]
    public function loadingTheLedgerAgainRefuses(string $reference): void
    {
        $repository = $this->repository ?? throw new RuntimeException('The scenario has no ledger.');
        $reference = $reference !== '' ? $reference : throw new RuntimeException('A reference cannot be empty.');
        $entry = Books::sale($reference);

        try {
            $repository
                ->retrieve(self::id())
                ->recordEntry(JournalSource::fromEvent($reference), $entry)
                ->expect('open');
        } catch (LogicException $refusal) {
            if (Str\contains($refusal->getMessage(), 'has already been recorded')) {
                return;
            }

            throw $refusal;
        }

        throw new RuntimeException('The reloaded ledger posted the same sale twice.');
    }

    private static function id(): LedgerId
    {
        return LedgerId::fromString('books-1');
    }
}
