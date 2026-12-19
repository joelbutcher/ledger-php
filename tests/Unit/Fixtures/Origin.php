<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit\Fixtures;

/** An application's own provenance kinds. */
enum Origin: string
{
    case Invoice = 'invoice';
    case BankStatement = 'bank_statement';
}
