<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit\Shared;

use Brick\DateTime\Instant;
use JoelButcher\Ledger\Contracts\Shared\InstantText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/joelbutcher/ledger-php/issues/5
 */
#[CoversClass(InstantText::class)]
final class InstantTextTest extends TestCase
{
    #[Test]
    #[DataProvider('instants')]
    public function anInstantReadsTheSameOnEveryBrickVersion(Instant $instant, string $expected): void
    {
        self::assertSame($expected, InstantText::of($instant));
    }

    /**
     * @return iterable<string, array{Instant, string}>
     */
    public static function instants(): iterable
    {
        yield 'midnight' => [Instant::of(1_769_904_000), '2026-02-01T00:00:00Z'];
        yield 'a whole minute' => [Instant::of(1_769_904_060), '2026-02-01T00:01:00Z'];
        yield 'with seconds' => [Instant::of(1_769_904_001), '2026-02-01T00:00:01Z'];
        yield 'with a fraction' => [Instant::of(1_769_904_000, 500_000_000), '2026-02-01T00:00:00.5Z'];
    }
}
