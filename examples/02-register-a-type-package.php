<?php

declare(strict_types=1);

/*
 * Example 2: register a transaction-type package, and an application type.
 *
 * Every recorded transaction is stored under its type's wire name, and replay
 * reads the name back into the type. So every name must mean one thing, forever.
 * The registry enforces that: a library registers its types as a package, an
 * application registers its own types under the `x_` prefix, and a name a
 * package has retired can never be registered again.
 *
 * Each registrant also names the codec that stores its transactions. The
 * `type` key of the stored payload is always the wire name; every other key
 * belongs to the codec.
 *
 *     php examples/02-register-a-type-package.php
 */

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\PostedTransactionCodec;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Examples\Support\AdjustmentsPackage;
use JoelButcher\Ledger\Examples\Support\DepositHeld;
use JoelButcher\Ledger\Examples\Support\DepositReleased;
use JoelButcher\Ledger\Examples\Support\RentAdjusted;
use JoelButcher\Ledger\Examples\Support\RentCharged;
use JoelButcher\Ledger\Examples\Support\RentPackage;
use JoelButcher\Ledger\Examples\Support\RentReturned;
use Psl\Exception\InvariantViolationException;

use function JoelButcher\Ledger\Examples\Support\print_when_run_directly;

require_once __DIR__ . '/support/bootstrap.php';

// At boot. Both calls are idempotent, so a boot that runs twice is harmless.
TransactionTypeRegistry::registerPackage(new RentPackage());
TransactionTypeRegistry::registerApplication(new PostedTransactionCodec(), new DepositHeld());

$registry = TransactionTypeRegistry::global();

// What the stream stores for a transaction, and what replay reads back.
$returned = new PostedTransaction(
    TransactionId::fromString('txn-9'),
    new RentReturned(),
    Money::of('50.00', 'GBP'),
    new Provenance('lease', 'lease-7'),
    Instant::of(1_770_000_000),
);
$stored = $registry->encode($returned);
$replayed = $registry->decode($stored);

/**
 * Tries a registration on a copy of the registry, and returns why it was refused.
 *
 * @param Closure(TransactionTypeRegistry): TransactionTypeRegistry $registration
 */
$refusal = static function (Closure $registration) use ($registry): string {
    try {
        $registration($registry);

        return 'accepted';
    } catch (InvariantViolationException $exception) {
        return $exception->getMessage();
    }
};

// A fact stored before its type was retired still reads back, but no new one is recorded.
$adjustment = $registry->decode([
    'id' => 'txn-3',
    'type' => 'rent_adjusted',
    'money' => ['amount' => '10.00', 'currency' => 'GBP'],
    'provenance' => ['type' => 'lease', 'reference' => 'lease-7'],
    'occurred_at' => ['second' => 1_767_571_200, 'nano' => 0],
]);

try {
    $registry->assertRecordable($adjustment);
    $retiredRecorded = 'accepted';
} catch (UnsupportedTransactionType $exception) {
    $retiredRecorded = $exception->getMessage();
}

$summary = [
    'owners' => [
        'rent_charged' => $registry->ownerOf(new RentCharged()->wireName()),
        'x_deposit_held' => $registry->ownerOf('x_deposit_held'),
        'rent_adjusted' => $registry->ownerOf('rent_adjusted'),
    ],
    'stored_payload' => $stored,
    'replayed_as_itself' => $replayed instanceof PostedTransaction && $replayed->type instanceof RentReturned,
    'refused' => [
        'application_name_without_prefix' => $refusal(static fn(
            TransactionTypeRegistry $r,
        ): TransactionTypeRegistry => $r->withApplication(new PostedTransactionCodec(), new DepositReleased())),
        'retired_name_reused' => $refusal(static fn(
            TransactionTypeRegistry $r,
        ): TransactionTypeRegistry => $r->withPackage(new AdjustmentsPackage())),
    ],
    'retired_fact_read_back' => $adjustment->type() instanceof RentAdjusted,
    'recording_a_retired_type' => $retiredRecorded,
];

print_when_run_directly(__FILE__, $summary);

return $summary;
