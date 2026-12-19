<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use Brick\Money\Money;

/**
 * One line of a fact's tax breakdown: a code and the amount under it, which may be
 * negative when a credit relieves tax at one rate and raises it at another.
 */
final readonly class TaxLine
{
    /**
     * @param non-empty-string $code
     */
    public function __construct(
        public string $code,
        public Money $amount,
    ) {}
}
