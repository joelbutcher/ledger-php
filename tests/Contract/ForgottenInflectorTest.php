<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\DotSeparatedSnakeCaseInflector;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\SynchronousMessageDispatcher;
use EventSauce\EventSourcing\UnableToInflectClassName;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonRoundTripMessageRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

/**
 * EventSauce names a class after itself wherever it is given no inflector. What is
 * stored can't be renamed, so the ledger's repository must never let that happen.
 *
 * @see https://github.com/joelbutcher/ledger-php/issues/3
 */
#[CoversClass(EventSourcedLedgerRepository::class)]
#[CoversClass(LedgerClassNames::class)]
final class ForgottenInflectorTest extends TestCase
{
    /**
     * The mistake from the issue, made in the one argument still open to it: a
     * decorator that would name each event after its class.
     */
    #[Test]
    public function aForgottenInflectorNeverStoresAClassName(): void
    {
        $messages = new InMemoryMessageRepository();
        $ledgers = new EventSourcedLedgerRepository(
            new JsonRoundTripMessageRepository($messages),
            LedgerClassNames::inflector('acme'),
            decorator: new DefaultHeadersDecorator(),
        );

        self::postASale($ledgers);

        self::assertSame(
            ['acme.ledger.account_opened', 'acme.ledger.account_opened', 'acme.ledger.journal_entry_posted'],
            self::header($messages, Header::EVENT_TYPE),
        );
        self::assertSame(
            ['acme.ledger', 'acme.ledger', 'acme.ledger'],
            self::header($messages, Header::AGGREGATE_ROOT_TYPE),
        );
        self::assertSame(3, $ledgers->retrieve(self::id())->aggregateRootVersion());
    }

    #[Test]
    public function headersAndADispatcherOfYourOwnAreUsed(): void
    {
        $messages = new InMemoryMessageRepository();
        $consumer = new class implements MessageConsumer {
            /** @var list<string> */
            public array $actors = [];

            public function handle(Message $message): void
            {
                $actor = $message->header('actor');
                $this->actors[] = \is_string($actor) ? $actor : 'nobody';
            }
        };
        $decorator = new class implements MessageDecorator {
            public function decorate(Message $message): Message
            {
                return $message->withHeader('actor', 'user_7');
            }
        };

        self::postASale(
            new EventSourcedLedgerRepository(
                $messages,
                LedgerClassNames::inflector('acme'),
                new SynchronousMessageDispatcher($consumer),
                $decorator,
            ),
        );

        self::assertSame(['user_7', 'user_7', 'user_7'], self::header($messages, 'actor'));
        self::assertSame(['user_7', 'user_7', 'user_7'], $consumer->actors);
        self::assertNotContains(null, self::header($messages, Header::TIME_OF_RECORDING));
    }

    #[Test]
    public function anInflectorThatAlsoNamesYourOwnClassesIsAccepted(): void
    {
        $messages = new InMemoryMessageRepository();
        $map = [...LedgerClassNames::map('acme'), self::class => 'acme.something_else'];

        self::postASale(new EventSourcedLedgerRepository($messages, new ExplicitlyMappedClassNameInflector($map)));

        self::assertSame(
            ['acme.ledger', 'acme.ledger', 'acme.ledger'],
            self::header($messages, Header::AGGREGATE_ROOT_TYPE),
        );
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[Test]
    #[DataProvider('inflectorsThatMisnameTheLedger')]
    public function anInflectorThatMisnamesTheLedgerIsRefusedBeforeAnythingIsSaved(
        ClassNameInflector $inflector,
        string $exception,
        string $message,
    ): void {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        new EventSourcedLedgerRepository(new InMemoryMessageRepository(), $inflector);
    }

    /**
     * @return iterable<string, array{ClassNameInflector, class-string<\Throwable>, string}>
     */
    public static function inflectorsThatMisnameTheLedger(): iterable
    {
        $names = LedgerClassNames::map('acme');

        yield 'names made from classes' => [
            new DotSeparatedSnakeCaseInflector(),
            InvariantViolationException::class,
            'The inflector names '
                . Ledger::class
                . ' "joel_butcher.ledger.infra.ledger", which is not its ledger name. Use '
                . 'LedgerClassNames::inflector(), and pass it the names of your own classes.',
        ];

        $incomplete = $names;
        unset($incomplete[AccountOpened::class]);

        yield 'an event left out of a copied map' => [
            new ExplicitlyMappedClassNameInflector($incomplete),
            UnableToInflectClassName::class,
            AccountOpened::class,
        ];

        yield 'two prefixes' => [
            new ExplicitlyMappedClassNameInflector([
                ...$names,
                JournalEntryPosted::class => 'other.ledger.journal_entry_posted',
            ]),
            InvariantViolationException::class,
            'names ' . JournalEntryPosted::class . ' "other.ledger.journal_entry_posted"',
        ];

        yield 'a ledger name that another class takes over' => [
            new ExplicitlyMappedClassNameInflector([...$names, self::class => 'acme.ledger.journal_entry_posted']),
            InvariantViolationException::class,
            'reads "acme.ledger.journal_entry_posted" back as ' . self::class,
        ];
    }

    private static function postASale(EventSourcedLedgerRepository $ledgers): void
    {
        $sale = Books::sale('sale:1');
        $ledger = $ledgers->retrieve(self::id());
        $ledger->recordEntry($sale->source, $sale)->expect('open');
        $ledgers->persist($ledger);
    }

    /**
     * @return list<mixed>
     */
    private static function header(InMemoryMessageRepository $messages, string $header): array
    {
        $values = [];

        foreach ($messages->retrieveAll(self::id()) as $message) {
            $values[] = $message->header($header);
        }

        return $values;
    }

    private static function id(): LedgerId
    {
        return LedgerId::fromString('books-1');
    }
}
