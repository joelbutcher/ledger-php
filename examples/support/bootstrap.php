<?php

declare(strict_types=1);

/*
 * Shared wiring for the runnable examples.
 *
 * Everything here is in memory: an EventSauce InMemoryMessageRepository behind a
 * repository that stores names under the prefix `acme`. It is the smallest honest
 * stand-in for the event store a real application supplies, and it is not a
 * production adapter: nothing survives the process.
 *
 * The examples require this file directly; nothing under examples/ is autoloaded
 * by Composer.
 */

namespace JoelButcher\Ledger\Examples\Support;

use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use Psl\IO;
use Psl\Json;
use Psl\Type;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/RentCharged.php';
require_once __DIR__ . '/RentReturned.php';
require_once __DIR__ . '/RentPackage.php';
require_once __DIR__ . '/DepositHeld.php';
require_once __DIR__ . '/DepositReleased.php';
require_once __DIR__ . '/RentAdjusted.php';
require_once __DIR__ . '/RentCorrected.php';
require_once __DIR__ . '/AdjustmentsPackage.php';

/** The stored-name prefix the examples use. Yours is chosen once and then frozen. */
const PREFIX = 'acme';

/**
 * An in-memory event store and a ledger repository over it.
 *
 * @return array{InMemoryMessageRepository, EventSourcedAggregateRootRepository<Ledger>}
 */
function in_memory_ledgers(): array
{
    $inflector = LedgerClassNames::inflector(PREFIX);
    $messages = new InMemoryMessageRepository();

    return [
        $messages,
        new EventSourcedAggregateRootRepository(
            Ledger::class,
            $messages,
            null,
            new DefaultHeadersDecorator($inflector),
            $inflector,
        ),
    ];
}

/**
 * The stored event names of a ledger's stream, in order.
 *
 * @return list<string>
 */
function stored_event_names(InMemoryMessageRepository $messages, LedgerId $id): array
{
    $serializer = new ConstructingMessageSerializer(LedgerClassNames::inflector(PREFIX));
    $names = [];

    foreach ($messages->retrieveAll($id) as $message) {
        $names[] = Type\shape(['headers' => Type\shape([
            Header::EVENT_TYPE => Type\string(),
        ], true)], true)->coerce($serializer->serializeMessage($message))['headers'][Header::EVENT_TYPE];
    }

    return $names;
}

/**
 * A journal entry as plain rows, for printing and asserting.
 *
 * @return list<array{side: string, account: string, amount: string}>
 */
function journal_rows(JournalEntry $entry): array
{
    $rows = [];

    foreach ($entry->lines as $line) {
        $rows[] = [
            'side' => $line->side->value,
            'account' => $line->account->code,
            'amount' => (string) $line->amount,
        ];
    }

    return $rows;
}

/**
 * Print an example's summary when the example is the script PHP was asked to
 * run, and stay silent when it is being required (by the test suite, for
 * instance).
 *
 * @param array<string, mixed> $summary
 */
function print_when_run_directly(string $script, array $summary): void
{
    $entry = $_SERVER['SCRIPT_FILENAME'] ?? null;

    if (PHP_SAPI !== 'cli' || !is_string($entry) || realpath($entry) !== realpath($script)) {
        return;
    }

    IO\write_line(Json\encode($summary, pretty: true));
}
