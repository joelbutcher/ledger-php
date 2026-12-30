<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use JoelButcher\Ledger\Core\Shared\PayloadValues;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\File;
use Psl\Json;
use Psl\Str;
use Psl\Type;

/**
 * Money is stored as a decimal and an ISO code, and read back through Brick's table
 * of currencies. If a supported version lacks a currency that another one has, books
 * written with the second can't be loaded with the first.
 */
#[CoversNothing]
final class StoredCurrencyTest extends TestCase
{
    /** Croatia adopted the euro in 2023. Books that hold older entries must stay readable. */
    #[Test]
    public function aWithdrawnCurrencyReadsBackOnEverySupportedBrickVersion(): void
    {
        $money = PayloadValues::moneyFrom(['amount' => '1.00', 'currency' => 'HRK']);

        self::assertSame(['amount' => '1.00', 'currency' => 'HRK'], PayloadValues::money($money));
    }

    /**
     * Every currency that a supported version has been able to store, withdrawn ones
     * included. Never remove one or change its decimals to make this pass: a Brick
     * version that fails here can't read books that already exist, so don't allow it
     * in `composer.json`.
     */
    #[Test]
    public function everyCurrencyThatCouldHaveBeenStoredReadsBackAsItWasWritten(): void
    {
        $decimals = Json\typed(
            File\read(__DIR__ . '/Fixtures/currency-decimals.json'),
            Type\dict(Type\non_empty_string(), Type\uint()),
        );

        self::assertCount(214, $decimals);

        foreach ($decimals as $currency => $places) {
            $stored = ['amount' => $places === 0 ? '1' : '1.' . Str\repeat('0', $places), 'currency' => $currency];

            self::assertSame($stored, PayloadValues::money(PayloadValues::moneyFrom($stored)));
        }
    }
}
