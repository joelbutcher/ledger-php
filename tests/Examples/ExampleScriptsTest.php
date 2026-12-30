<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Examples;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Filesystem;
use Psl\Regex;
use Psl\Str;
use Psl\Vec;

/**
 * Runs every script in examples/ and pins what it demonstrates, so an example cannot quietly
 * stop working, or start showing something other than what its documentation says.
 *
 * Each script returns a summary array and prints it only when run directly, so requiring it
 * here produces no output. These tests cover nothing: the examples are documentation, and the
 * coverage and mutation gates measure the package's own suites.
 */
#[CoversNothing]
final class ExampleScriptsTest extends TestCase
{
    /**
     * Every example script must appear here. A new script without a test fails
     * {@see self::everyExampleScriptHasATest()}.
     */
    private const array TESTED = [
        '01-post-a-transaction.php',
        '02-register-a-type-package.php',
    ];

    #[Test]
    public function everyExampleScriptHasATest(): void
    {
        $scripts = Vec\sort(Vec\filter(
            Vec\map(Filesystem\read_directory(self::examplesDirectory()), Filesystem\get_basename(...)),
            static fn(string $file): bool => Regex\matches($file, '/^\d{2}-[a-z0-9-]+\.php$/'),
        ));

        self::assertSame(
            self::TESTED,
            $scripts,
            'Every examples/NN-name.php needs a test in ExampleScriptsTest and an entry in examples/README.md.',
        );
    }

    #[Test]
    public function aTransactionIsPostedAndALateOrUnbalancedEntryIsRefused(): void
    {
        self::assertSame(
            [
                'entry' => [
                    ['side' => 'debit', 'account' => 'receivable:tenant_7', 'amount' => 'GBP 950.00'],
                    ['side' => 'credit', 'account' => 'rent', 'amount' => 'GBP 950.00'],
                ],
                'events' => [
                    'acme.ledger.account_opened',
                    'acme.ledger.account_opened',
                    'acme.ledger.transaction_recorded',
                    'acme.ledger.journal_entry_posted',
                    'acme.ledger.accounting_period_closed',
                ],
                'late_entry' => 'The ledger is closed through 2026-02-01T00:00:00Z and cannot accept an entry dated 2026-01-15T00:00:00Z.',
                'unbalanced_entry' => 'Journal entry does not balance to zero for currency GBP: debits minus credits is GBP 45.00.',
            ],
            self::runExample('01-post-a-transaction.php'),
        );
    }

    #[Test]
    public function aPackageAndAnApplicationRegisterTheirTypesAndTheRegistryKeepsEveryNameToOneMeaning(): void
    {
        self::assertSame(
            [
                'owners' => [
                    'rent_charged' => 'acme/rent',
                    'x_deposit_held' => 'application',
                    'rent_adjusted' => 'acme/rent',
                ],
                'stored_payload' => [
                    'id' => 'txn-9',
                    'type' => 'rent_returned',
                    'money' => ['amount' => '50.00', 'currency' => 'GBP'],
                    'provenance' => ['type' => 'lease', 'reference' => 'lease-7'],
                    'occurred_at' => ['second' => 1_770_000_000, 'nano' => 0],
                ],
                'replayed_as_itself' => true,
                'refused' => [
                    'application_name_without_prefix' =>
                        'Transaction type wire name "deposit_released" for '
                            . 'JoelButcher\Ledger\Examples\Support\DepositReleased must start with "x_": that prefix is '
                            . 'what keeps application names apart from package names.',
                    'retired_name_reused' =>
                        'Transaction type wire name "rent_adjusted" for '
                            . 'JoelButcher\Ledger\Examples\Support\RentCorrected is retired by acme/rent and can never be '
                            . 'registered again.',
                ],
                'retired_fact_read_back' => true,
                'recording_a_retired_type' =>
                    'Transaction type JoelButcher\Ledger\Examples\Support\RentAdjusted cannot be recorded: its '
                        . 'wire name "rent_adjusted" is retired by acme/rent. Facts already stored under it can still '
                        . 'be read.',
            ],
            self::runExample('02-register-a-type-package.php'),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function runExample(string $script): array
    {
        $summary = require Str\format('%s/%s', self::examplesDirectory(), $script);

        self::assertIsArray($summary, "{$script} must return its summary array.");

        return $summary;
    }

    /** @return non-empty-string */
    private static function examplesDirectory(): string
    {
        return Filesystem\canonicalize(__DIR__ . '/../../examples') ?? __DIR__ . '/../../examples';
    }
}
