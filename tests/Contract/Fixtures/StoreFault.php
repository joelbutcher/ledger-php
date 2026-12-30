<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

/**
 * One way a {@see StoreWithAFault} breaks what the ledger relies on.
 */
enum StoreFault
{
    case None;
    case AcceptsAVersionTwice;
    case KeepsPartOfARefusedSave;
    case WritesWhatItRefuses;
    case ReadsBackNewestFirst;
    case IgnoresTheVersionToReadAfter;
    case MixesStreams;
    case ForgetsTheLastVersion;
    case LosesEvents;
    case RefusesWithItsOwnException;
}
