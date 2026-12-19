<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

enum JournalSourceType: string
{
    case Transaction = 'transaction';
    case Event = 'event';
}
