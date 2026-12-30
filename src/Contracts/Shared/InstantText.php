<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts\Shared;

use Brick\DateTime\Instant;
use Psl\Regex;

/**
 * How the ledger writes an instant in a message for a person, always with seconds:
 * `2026-02-01T00:00:00Z`.
 *
 * Brick leaves out zero seconds before version 0.10 and prints them from then on, so
 * its own text would make a message depend on the installed version. This is never
 * stored: a payload holds seconds and nanoseconds.
 *
 * @internal
 */
final class InstantText
{
    public static function of(Instant $instant): string
    {
        return Regex\replace($instant->toISOString(), '/(T\d{2}:\d{2})Z\z/', '$1:00Z');
    }
}
