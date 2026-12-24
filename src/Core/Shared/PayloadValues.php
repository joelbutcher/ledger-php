<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core\Shared;

use Brick\DateTime\Instant;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use Psl\Type;

/**
 * The one wire shape for Brick value types inside event payloads.
 *
 * Encode every `Money` and `Instant` in an event's `toPayload()` / `fromPayload()`
 * through these helpers, including in events you add yourself:
 *
 * - Money   => ['amount' => '42.00', 'currency' => 'GBP']   (exact decimal string)
 * - Instant => ['second' => 1750000000, 'nano' => 0]         (epoch second + nano)
 *
 * These shapes are written into stored events, so they are permanent. An event
 * that encoded money its own way would leave history with two shapes for one
 * type, forever. Amounts are expected at the currency's default scale; `Money`
 * with a custom context is not supported in this version.
 */
final class PayloadValues
{
    /**
     * @return array{amount: non-empty-string, currency: non-empty-string}
     */
    public static function money(Money $money): array
    {
        /** @var non-empty-string $amount */
        $amount = $money->getAmount()->__toString();

        /** @var non-empty-string $currency */
        $currency = $money->getCurrency()->getCurrencyCode();

        return ['amount' => $amount, 'currency' => $currency];
    }

    public static function moneyFrom(mixed $payload): Money
    {
        $shape = Type\shape([
            'amount' => Type\non_empty_string(),
            'currency' => Type\non_empty_string(),
        ])->coerce($payload);

        return Money::of($shape['amount'], $shape['currency']);
    }

    /**
     * Whether an amount reads back from its stored shape exactly as it was
     * written.
     *
     * The shape holds an ISO code and no scale, so an amount whose currency is a
     * custom `Currency` (GBP with four decimals, or a code of your own) either
     * reads back differently or cannot be read at all. Ask before recording one:
     * by the time replay finds out, the event is permanent.
     */
    public static function readsBack(Money $money): bool
    {
        $stored = self::money($money);

        try {
            return self::money(self::moneyFrom($stored)) === $stored;
        } catch (MathException|MoneyException) {
            return false;
        }
    }

    /**
     * @return array{second: int, nano: int}
     */
    public static function instant(Instant $instant): array
    {
        return ['second' => $instant->getEpochSecond(), 'nano' => $instant->getNano()];
    }

    public static function instantFrom(mixed $payload): Instant
    {
        $shape = Type\shape([
            'second' => Type\int(),
            'nano' => Type\int(),
        ])->coerce($payload);

        return Instant::of($shape['second'], $shape['nano']);
    }
}
