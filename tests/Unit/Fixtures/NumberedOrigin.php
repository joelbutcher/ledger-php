<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit\Fixtures;

/** An int-backed enum, whose values are never valid provenance kinds. */
enum NumberedOrigin: int
{
    case First = 1;
}
